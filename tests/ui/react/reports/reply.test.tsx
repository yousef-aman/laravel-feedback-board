import { act, cleanup, fireEvent, screen } from '@testing-library/react'
import type { UserEvent } from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { ReporterReport } from '../../../../ui/core/contract'
import { FakeUpload } from '../../core/fakes'
import { errorTexts, file } from '../helpers'
import { data, drawReports, fakeScrolling, FakeServer, loseFocus, refusal, REPLY, REPORTS, row, rowNames, ROWS, settle } from './helpers'

let server: FakeServer

beforeEach(() => {
    window.history.replaceState(null, '', '/reports')
    server = new FakeServer()
    FakeUpload.install()
    fakeScrolling()
    URL.createObjectURL = () => 'blob:picture'
    URL.revokeObjectURL = () => undefined
})

afterEach(() => {
    cleanup()
    vi.unstubAllGlobals()
})

const CHECKOUT = 'Checkout adds the delivery fee twice'
const ADDRESS = 'How do I add a second address?'
const TEXT = 'I found it: under "Addresses".'
const REPLIES = 'POST reports/10/replies'

const box = () => screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Your reply' })
const send = () => screen.getByRole<HTMLButtonElement>('button', { name: 'Send' })
const close = () => screen.getByRole('button', { name: 'Close' })
const bodies = () => Array.from(document.querySelectorAll('.fb-msg'), (message) => message.querySelector('.fb-prose')?.textContent)
const pictures = () => document.querySelectorAll('.fb-pending__item')

async function openRow(user: UserEvent, title = ADDRESS): Promise<void> {
    await user.click(row(title))
    await settle()
}

function attach(...files: File[]): void {
    fireEvent.change(document.querySelector('.fb-reply input[type="file"]') as Element, { target: { files } })
}

/** The rows after a reply to the second report. */
const REPLIED = [{ ...ROWS[1], replies: 1, activity_at: '2026-06-15T12:00:00+00:00' }, ROWS[0], ...ROWS.slice(2)]

describe('a reply', () => {
    it('is sent, comes into view and brings the row up to date', async () => {
        server.on(REPLIES, data(REPLY, 201))
        const user = await drawReports()
        await openRow(user)
        server.on('GET reports', data(REPLIED))
        await user.type(box(), TEXT)
        await user.click(send())
        await settle()

        expect(server.asked.filter(({ route }) => route === REPLIES).map(({ body }) => body)).toEqual([{ body: TEXT }])
        expect(bodies()).toEqual([TEXT])
        expect(vi.mocked(Element.prototype.scrollIntoView).mock.contexts).toEqual([document.querySelector('.fb-msg')])
        expect(box().value).toBe('')
        expect(rowNames().slice(0, 2)).toEqual([ADDRESS, CHECKOUT])
        expect(row(ADDRESS).querySelector('.fb-row__count')?.textContent).toBe('1')
        expect(row(ADDRESS).querySelector('time')?.dateTime).toBe('2026-06-15T12:00:00+00:00')
        expect(server.count('GET reports/10')).toBe(1)
    })

    it('has the words of the Livewire screen', async () => {
        const user = await drawReports()
        await openRow(user)

        expect(box().placeholder).toBe('Write your reply to the support team, or paste an image…')
        expect(box().closest('form')?.className).toBe('fb-sheet__foot fb-reply')
        expect(box().closest('form')?.previousElementSibling?.className).toBe('fb-sheet__body')
    })

    it('is sent once by a double click', async () => {
        const release = server.hold(REPLIES)
        const user = await drawReports()
        await openRow(user)
        await user.type(box(), TEXT)
        await user.dblClick(send())

        expect(send().disabled).toBe(true)

        await release(data(REPLY, 201))

        expect(server.count(REPLIES)).toBe(1)
    })

    it.each([
        ['it was sent', data(REPLY, 201)],
        ['it was not saved', refusal(500)],
    ])('leaves the focus on the button when %s', async (_name, answer) => {
        const release = server.hold(REPLIES)
        const user = await drawReports()
        await openRow(user)
        await user.type(box(), TEXT)
        await user.click(send())
        loseFocus()
        await release(answer)

        expect(document.activeElement).toBe(send())
    })

    it('leaves the marks on what was new when the report was opened', async () => {
        const report = REPORTS.conversation
        const answered: ReporterReport = {
            ...report,
            read_before: '2026-06-15T12:00:00+00:00',
            comments: [...report.comments, { id: 16, role: 'reporter', mine: true, body: 'Thank you', format: 'plain', edited_at: null, editable: true, created_at: '2026-06-15T12:00:00+00:00', attachments: [] }],
        }
        server.on('POST reports/5/replies', data({ comment_id: 16, report: answered }, 201))
        const user = await drawReports()
        await openRow(user, CHECKOUT)
        await user.type(box(), 'Thank you')
        await user.click(send())
        await settle()

        expect(bodies()).toHaveLength(5)
        expect(Array.from(document.querySelectorAll('.fb-msg'), (message) => message.querySelector('.fb-new') !== null)).toEqual([false, false, false, true, false])
    })

    it.each([
        ['lost' as const, 'This was not saved. Try again.'],
        [refusal(500), 'This was not saved. Try again.'],
        [refusal(409, { message: 'Busy.', code: 'busy' }), 'This was not saved. Try again.'],
        [refusal(419), 'Your session has expired. Reload the page and try again.'],
        [refusal(422, { message: 'Too long.', errors: { body: ['The text is too long.'] } }), 'The text is too long.'],
    ])('keeps the text when it was not saved, and says why', async (answer, text) => {
        server.on(REPLIES, answer)
        const user = await drawReports()
        await openRow(user)
        await user.type(box(), TEXT)
        await user.click(send())
        await settle()

        expect(screen.getByRole('alert').textContent).toBe(text)
        expect(box().value).toBe(TEXT)
        expect(bodies()).toEqual([])
        expect(server.count('GET reports')).toBe(1)
    })
})

describe('a reply with images', () => {
    it('sends the text with the first one, the others after it, and shows them all', async () => {
        const all = { ...REPLY.report, comments: REPLY.report.comments.map((comment) => ({ ...comment, attachments: [...comment.attachments, { ...comment.attachments[0], id: 10, name: 'second.png' }] })) }
        const user = await drawReports()
        await openRow(user)
        await user.type(box(), TEXT)
        attach(file('addresses.png'), file('second.png'))
        await user.click(send())
        server.on('GET reports/10', data(all))

        expect(Object.fromEntries(FakeUpload.last.body)).toMatchObject({ body: TEXT, file: expect.any(File) })
        act(() => FakeUpload.last.progress(1, 2))
        expect(document.querySelector('.fb-reply .fb-hint')?.textContent).toBe('Uploading… 25%')

        await act(async () => FakeUpload.last.respond(201, { data: REPLY }))
        await settle()

        expect(new URL(FakeUpload.last.url).pathname).toBe('/feedback-board/api/v1/comments/16/attachments')

        await act(async () => FakeUpload.last.respond(201, { data: {} }))
        await settle()

        expect(FakeUpload.all).toHaveLength(2)
        expect(Array.from(document.querySelectorAll('.fb-msg .fb-thumb'), (thumb) => thumb.textContent)).toEqual(['Enlarge addresses.png', 'Enlarge second.png'])
        expect(pictures()).toHaveLength(0)
        expect(box().value).toBe('')
        expect(errorTexts()).toEqual([])
    })

    it('says which part did not arrive, and shows the rest', async () => {
        const user = await drawReports()
        await openRow(user)
        server.on('GET reports/10', refusal(500))
        attach(file('addresses.png'), file('second.png'))
        await user.click(send())
        await act(async () => FakeUpload.last.respond(201, { data: REPLY }))
        await settle()
        await act(async () => FakeUpload.last.respond(500, {}))
        await settle()

        expect(errorTexts()).toEqual(['Some images could not be saved.'])
        expect(document.querySelector('.fb-notice--warning')).toBeNull()
        expect(bodies()).toEqual([TEXT])
        expect(pictures()).toHaveLength(0)

        server.on(REPLIES, data(REPLY, 201))
        await user.type(box(), 'Again')
        await user.click(send())
        await settle()

        expect(errorTexts()).toEqual([])
    })

    it('keeps the text and the images when it was not saved', async () => {
        const user = await drawReports()
        await openRow(user)
        await user.type(box(), TEXT)
        attach(file('addresses.png'))
        await user.click(send())
        await act(async () => FakeUpload.last.respond(500, {}))
        await settle()

        expect(errorTexts()).toEqual(['This was not saved. Try again.'])
        expect(box().value).toBe(TEXT)
        expect(pictures()).toHaveLength(1)
    })
})

describe('a drawer closed while a reply is sent', () => {
    async function sendAndClose(user: UserEvent): Promise<void> {
        await openRow(user)
        await user.type(box(), TEXT)
        await user.click(send())
        await user.click(close())
        await settle()
    }

    it('brings the row up to date and forgets the text', async () => {
        const release = server.hold(REPLIES)
        const user = await drawReports()
        await sendAndClose(user)

        expect(screen.queryByRole('dialog')).toBeNull()

        server.on('GET reports', data(REPLIED))
        await release(data(REPLY, 201))

        expect(rowNames().slice(0, 2)).toEqual([ADDRESS, CHECKOUT])
        expect(row(ADDRESS).querySelector('.fb-row__count')?.textContent).toBe('1')
        expect(screen.queryByRole('alert')).toBeNull()

        await openRow(user)

        expect(box().value).toBe('')
    })

    it('says on the page that it was not saved, and keeps the text for the next opening', async () => {
        const release = server.hold(REPLIES)
        const user = await drawReports()
        await sendAndClose(user)
        await release(refusal(500))

        expect(screen.getByRole('alert').textContent).toBe('This was not saved. Try again.')

        await openRow(user)

        expect(box().value).toBe(TEXT)
        expect(screen.queryByRole('alert')).toBeNull()
    })

    it('leaves a report opened meanwhile as it is', async () => {
        const release = server.hold(REPLIES)
        const user = await drawReports()
        await sendAndClose(user)
        await openRow(user, CHECKOUT)
        await user.type(box(), 'Another matter')
        await release(data(REPLY, 201))

        expect(screen.getByRole('dialog').querySelector('h2')?.textContent).toBe(CHECKOUT)
        expect(bodies()).toHaveLength(4)
        expect(box().value).toBe('Another matter')
        expect(server.count('GET reports/5')).toBe(1)
    })

    it('shows the reply when the same report is open again', async () => {
        const release = server.hold(REPLIES)
        const user = await drawReports()
        await sendAndClose(user)
        await openRow(user)

        expect(bodies()).toEqual([])

        server.on('GET reports/10', data(REPLY.report))
        await release(data(REPLY, 201))

        expect(bodies()).toEqual([TEXT])
        expect(box().value).toBe('')
        expect(server.count('GET reports/10')).toBe(3)
    })

    it('keeps what was typed since', async () => {
        const release = server.hold(REPLIES)
        const user = await drawReports()
        await sendAndClose(user)
        await openRow(user)
        await user.type(box(), ' Thanks!')
        await release(data(REPLY, 201))

        expect(box().value).toBe(`${TEXT} Thanks!`)
    })

    it('offers to try again when the open report cannot be brought up to date', async () => {
        const release = server.hold(REPLIES)
        const user = await drawReports()
        await sendAndClose(user)
        await openRow(user)
        server.on('GET reports/10', refusal(500))
        await release(data(REPLY, 201))

        expect(screen.getByRole('alert').textContent).toContain('This could not be loaded.')
        expect(screen.getByRole('dialog').textContent).toContain('No description.')

        server.on('GET reports/10', data(REPLY.report))
        await user.click(screen.getByRole('button', { name: 'Try again' }))
        await settle()

        expect(bodies()).toEqual([TEXT])
        expect(screen.queryByRole('alert')).toBeNull()
    })

    it('says so when some images were lost', async () => {
        const user = await drawReports()
        await openRow(user)
        attach(file('addresses.png'), file('second.png'))
        await user.click(send())
        await user.click(close())
        await act(async () => FakeUpload.last.respond(201, { data: REPLY }))
        await settle()
        await act(async () => FakeUpload.last.respond(500, {}))
        await settle()

        expect(screen.getByRole('alert').textContent).toBe('Some images could not be saved.')
    })
})

describe('a reply sent while the report loads again', () => {
    it('waits for its turn, and ends with the newest document', async () => {
        const first = server.hold(REPLIES)
        const user = await drawReports()
        await openRow(user)
        await user.type(box(), TEXT)
        await user.click(send())
        await user.click(close())
        await openRow(user)
        const again = server.hold('GET reports/10')
        await first(data(REPLY, 201))
        await user.type(box(), 'One more thing')
        await user.click(send())
        await settle()

        expect(server.count(REPLIES)).toBe(1)

        const more = { ...REPLY.report, comments: [...REPLY.report.comments, { ...REPLY.report.comments[0], id: 17, body: 'One more thing' }] }
        server.on(REPLIES, data({ comment_id: 17, report: more }, 201))
        await again(data(REPLY.report))

        expect(server.count(REPLIES)).toBe(2)
        expect(bodies()).toEqual([TEXT, 'One more thing'])
        expect(box().value).toBe('')
    })
})

describe('what was typed', () => {
    it('waits with its report', async () => {
        const user = await drawReports()
        await openRow(user)
        await user.type(box(), 'Half a sentence')
        await user.click(close())
        await openRow(user, CHECKOUT)

        expect(box().value).toBe('')

        await user.click(close())
        await openRow(user)

        expect(box().value).toBe('Half a sentence')
    })
})
