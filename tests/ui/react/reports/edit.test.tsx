import { cleanup, fireEvent, screen, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { ReporterReport } from '../../../../ui/core/contract'
import { data, drawReports, fakeScrolling, FakeServer, loseFocus, refusal, REPORTS, row, settle } from './helpers'

const { conversation, closed } = REPORTS
const EDITED = '2026-06-15T11:59:00+00:00'
const SAVED = { id: 4, body: 'Also with pick-up.', format: 'plain', edited_at: EDITED, attachments: [] }
let server: FakeServer

beforeEach(() => {
    server = new FakeServer()
    server.on('POST comments/4/edit', data(SAVED))
    fakeScrolling()
})

afterEach(() => {
    cleanup()
    window.history.replaceState(null, '', '/')
    vi.unstubAllGlobals()
})

const withReply = (change: object): ReporterReport => ({ ...conversation, comments: conversation.comments.map((comment) => (comment.id === 4 ? { ...comment, ...change } : comment)) })
const reply = () => screen.getByText('You', { selector: '.fb-msg__author' }).closest('article') as HTMLElement
const description = () => screen.getByRole('heading', { name: 'Description' }).closest('section') as HTMLElement
const editButton = (of: HTMLElement) => within(of).getByRole('button', { name: 'Edit' })
const field = (of: HTMLElement) => within(of).getByRole<HTMLTextAreaElement>('textbox', { name: /^(Edit|Description)$/ })
const type = (of: HTMLElement, text: string) => fireEvent.change(field(of), { target: { value: text } })
const alertTexts = () => screen.queryAllByRole('alert').map((alert) => alert.textContent)
const closeDrawer = () => fireEvent.keyDown(document, { key: 'Escape' })
const edits = () => server.asked.filter(({ route }) => route.endsWith('/edit'))

async function press(of: HTMLElement, name: string): Promise<void> {
    fireEvent.click(within(of).getByRole('button', { name }))
    await settle()
}

async function openConversation(): Promise<void> {
    const user = await drawReports()
    await user.click(row(/Checkout/))
    await settle()
}

describe('who may edit what', () => {
    it('gives the button beside what the reader wrote, and to nothing of a closed report', async () => {
        await openConversation()
        expect(screen.getAllByRole('button', { name: 'Edit' })).toEqual([editButton(description()), editButton(reply())])

        closeDrawer()
        window.history.replaceState(null, '', `/reports?report=${closed.id}`)
        cleanup()
        await drawReports()
        expect(screen.queryByRole('button', { name: 'Edit' })).toBeNull()
    })

    it('says that a text was edited, and when', async () => {
        server.on('GET reports/5', data(withReply({ edited_at: '2026-06-15T10:00:00+00:00' })))
        await openConversation()

        const mark = within(reply()).getByText('edited')
        expect(mark.title).toBe('2 hours ago')
        expect(screen.getAllByText('edited')).toEqual([mark])
    })
})

describe('editing a reply', () => {
    it('saves it with the mark of the text it began on, then reads the report again', async () => {
        await openConversation()
        await press(reply(), 'Edit')
        expect(field(reply()).value).toBe('It also happens with pick-up.')
        expect(document.activeElement).toBe(field(reply()))
        expect(within(reply()).queryByRole('button', { name: 'Edit' })).toBeNull()

        type(reply(), 'Also with pick-up.')
        server.on('GET reports/5', data(withReply({ body: 'Also with pick-up.', edited_at: EDITED })))
        const lists = server.count('GET reports')
        await press(reply(), 'Save')

        expect(edits().map(({ route, body }) => [route, body])).toEqual([['POST comments/4/edit', { body: 'Also with pick-up.', format: 'plain', edited_at: null }]])
        expect(reply().querySelector('.fb-prose')?.textContent).toBe('Also with pick-up.')
        expect(within(reply()).getByText('edited')).toBeTruthy()
        expect(screen.queryByRole('button', { name: 'Save' })).toBeNull()
        expect(server.count('GET reports')).toBe(lists + 1)
    })

    it('gives the focus back to the button', async () => {
        await openConversation()
        await press(reply(), 'Edit')
        await press(reply(), 'Cancel')

        expect(edits()).toEqual([])
        expect(reply().querySelector('.fb-prose')?.textContent).toBe('It also happens with pick-up.')
        expect(document.activeElement).toBe(editButton(reply()))
    })

    it('saves once, and cannot be changed meanwhile', async () => {
        const release = server.hold('POST comments/4/edit')
        await openConversation()
        await press(reply(), 'Edit')
        const form = field(reply()).form as HTMLFormElement
        fireEvent.submit(form)
        fireEvent.submit(form)
        await settle()

        expect(edits()).toHaveLength(1)
        expect(field(reply()).readOnly).toBe(true)
        expect(within(reply()).getByRole<HTMLButtonElement>('button', { name: 'Save' }).disabled).toBe(true)
        expect(within(reply()).getByRole<HTMLButtonElement>('button', { name: 'Cancel' }).disabled).toBe(true)
        loseFocus()
        await release()
        expect(document.activeElement).toBe(editButton(reply()))
    })

    it('keeps the text when another window changed it, and replaces that one the second time', async () => {
        server.on('POST comments/4/edit', refusal(409, { message: '…', code: 'changed', data: { ...SAVED, body: 'From my phone' } }))
        await openConversation()
        await press(reply(), 'Edit')
        type(reply(), 'From my laptop')
        await press(reply(), 'Save')

        expect(alertTexts()).toEqual(['This text was changed in another window. Save again to put yours in its place.'])
        expect(field(reply()).value).toBe('From my laptop')
        server.on('POST comments/4/edit', data(SAVED))
        await press(reply(), 'Save')
        expect(edits().map(({ body }) => body)).toEqual([
            { body: 'From my laptop', format: 'plain', edited_at: null },
            { body: 'From my laptop', format: 'plain', edited_at: EDITED },
        ])
        expect(alertTexts()).toEqual([])
    })

    it.each([
        ['a closed report', refusal(409, { message: '…', code: 'closed', data: SAVED }), 'This report is closed, so its texts can no longer be changed.'],
        ['an empty text', refusal(422, { message: '…', errors: { body: ['Write a reply or attach an image.'] } }), 'Write a reply or attach an image.'],
        ['a lost connection', 'lost' as const, 'This was not saved. Try again.'],
    ])('says why it was not saved, and keeps the text: %s', async (_, answer, text) => {
        server.on('POST comments/4/edit', answer)
        await openConversation()
        await press(reply(), 'Edit')
        type(reply(), 'My words')
        await press(reply(), 'Save')

        expect(alertTexts()).toEqual([text])
        expect(field(reply()).value).toBe('My words')
        expect(field(reply()).readOnly).toBe(false)
    })
})

describe('editing a report', () => {
    it('takes the title too', async () => {
        server.on('POST reports/5/edit', data({ id: 5, title: 'Fee twice', description: 'Pays double.', format: 'plain', edited_at: EDITED, attachments: [] }))
        await openConversation()
        await press(description(), 'Edit')
        const title = within(description()).getByRole<HTMLInputElement>('textbox', { name: 'Title' })
        expect([title.value, title.maxLength]).toEqual(['Checkout adds the delivery fee twice', 255])
        fireEvent.change(title, { target: { value: 'Fee twice' } })
        type(description(), 'Pays double.')

        server.on('GET reports/5', data({ ...conversation, title: 'Fee twice', description: 'Pays double.', edited_at: EDITED }))
        await press(description(), 'Save')
        expect(edits().map(({ body }) => body)).toEqual([{ title: 'Fee twice', description: 'Pays double.', format: 'plain', edited_at: null }])
        expect(screen.getByRole('dialog', { name: 'Fee twice' })).toBeTruthy()
        expect(description().querySelector('.fb-prose')?.textContent).toBe('Pays double.')
    })

    it('starts empty where there was no description', async () => {
        const user = await drawReports()
        await user.click(row(/second address/))
        await settle()
        await press(description(), 'Edit')

        expect(field(description()).value).toBe('')
    })
})

describe('a drawer that is closed meanwhile', () => {
    it('has the text again when it is opened', async () => {
        await openConversation()
        await press(reply(), 'Edit')
        type(reply(), 'Not finished')
        closeDrawer()
        await settle()
        fireEvent.click(row(/Checkout/))
        await settle()

        expect(field(reply()).value).toBe('Not finished')
        await press(reply(), 'Cancel')
        expect(document.activeElement).toBe(editButton(reply()))
    })

    it('leaves it to the page to say that a text was not saved', async () => {
        const release = server.hold('POST comments/4/edit')
        await openConversation()
        await press(reply(), 'Edit')
        type(reply(), 'My words')
        await press(reply(), 'Save')
        closeDrawer()
        await settle()
        await release('lost')

        expect(alertTexts()).toEqual(['This was not saved. Try again.'])
        fireEvent.click(row(/Checkout/))
        await settle()
        expect(field(reply()).value).toBe('My words')
    })

    it('reads only the list again after a text was saved', async () => {
        const release = server.hold('POST comments/4/edit')
        await openConversation()
        await press(reply(), 'Edit')
        await press(reply(), 'Save')
        closeDrawer()
        await settle()
        const [lists, reads] = [server.count('GET reports'), server.count('GET reports/5')]
        await release()

        expect([server.count('GET reports'), server.count('GET reports/5')]).toEqual([lists + 1, reads])
    })
})
