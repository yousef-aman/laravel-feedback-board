// @vitest-environment-options {"url": "https://app.test/feedback-board/kanban"}
import { cleanup, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { MockInstance } from 'vitest'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { DeveloperReport, PreparedReply, Status } from '../../../../ui/core/contract'
import type { Answer } from './helpers'
import { alerts, boardConfig, button, card, draw, ok, open, recorded, reportWith, Server, settle, visit } from './helpers'

const REPORT = 'POST board/reports/7'
const draft = recorded.suggestion.data.prepared as unknown as PreparedReply
const withReply = (reply: Partial<PreparedReply> | null, change: Partial<DeveloperReport> = {}) =>
    reportWith(recorded.suggestion, { prepared: reply && { ...draft, body: 'Not now, thank you.', ...reply }, ...change })
const refusal = (code: string, { body }: Answer): Answer => ({ status: 409, body: { message: code === 'gone' ? 'This reply is no longer waiting.' : '', code, data: (body as { data: unknown }).data } })

let server: Server
let confirm: MockInstance<(text?: string) => boolean>

beforeEach(() => {
    visit('/feedback-board/kanban')
    localStorage.clear()
    server = new Server()
        .on(`${REPORT}/prepared/send`, ok(recorded.sent))
        .on(`${REPORT}/prepared/approve`, ok(recorded.approved))
        .on(`${REPORT}/prepared/edit`, ok(recorded.edited))
        .on(`${REPORT}/prepared/discard`, ok(recorded.discarded))
    confirm = vi.fn(() => true)
    vi.stubGlobal('confirm', confirm)
})

afterEach(() => {
    cleanup()
    vi.unstubAllGlobals()
})

const texts = (selector: string, within_: ParentNode = document) => Array.from(within_.querySelectorAll(selector)).map((element) => element.textContent)
const panel = () => document.querySelector<HTMLElement>('.fb-dialog__side > .fb-panel') as HTMLElement
const buttons = () => within(panel()).getAllByRole('button').map((one) => [one.textContent, one.className])
const field = () => screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Edit' })
const line = () => panel().querySelector('p')?.textContent
/** What was asked after the board and the report. */
const since = () => server.asked.slice(2)
const PRIMARY = 'fb-btn fb-btn--primary fb-btn--sm'
const PLAIN = 'fb-btn fb-btn--sm'

async function press(name: string): Promise<void> {
    await userEvent.click(button(name, panel()))
    await settle()
}

async function choose(status: Status): Promise<void> {
    await userEvent.selectOptions(screen.getByLabelText('Status'), status)
    await settle()
}

describe('a prepared reply', () => {
    it('that nobody has reviewed', async () => {
        await draw()
        const dialog = await open(7)

        expect(Array.from(dialog.querySelector('.fb-dialog__side')?.children ?? []).map((element) => element.className)).toEqual([
            'fb-side-head',
            'fb-dev-composer',
            'fb-panel fb-section',
            'fb-feed',
        ])
        expect(line()).toBe('Reply ready · not reviewed yet Declined')
        expect(panel().querySelector('.fb-badge')?.className).toBe('fb-badge fb-badge--danger')
        expect(texts('.fb-hint', panel())).toEqual(["Written by \u2068Dana Reed\u2069's agent (\u2068desk\u2069)"])
        expect(panel().querySelector('.fb-prose')?.textContent).toBe('شكرًا على الاقتراح. الفواتير تبقى بالتاريخ الميلادي في الوقت الحالي.')
        expect(panel().querySelector('.fb-prose')?.getAttribute('dir')).toBe('auto')
        expect(panel().querySelector('img')).toBeNull()
        expect(buttons()).toEqual([
            ['Send now', PRIMARY],
            ['Edit', PLAIN],
            ['Discard', PLAIN],
        ])
    })

    it('can be approved when it ends in a fix', async () => {
        server.on('GET board/reports/7', withReply({ outcome: 'resolved' }))
        await draw()
        await open(7)

        expect(buttons().map(([name]) => name)).toEqual(['Send now', 'Approve, send when live', 'Edit', 'Discard'])
    })

    it('that waits for the fix', async () => {
        await draw()
        await open(5)

        expect(line()).toBe('Reply ready · waiting for the fix Resolved')
        expect(texts('.fb-hint', panel())).toEqual(["Written by \u2068عمر الزهراني\u2069's agent (\u2068laptop\u2069) · approved by \u2068Dana Reed\u2069"])
        const image = within(panel()).getByRole<HTMLImageElement>('img', { name: 'Screenshot attached to the reply' })
        expect(image.src).toBe('https://app.test/feedback-board/prepared-replies/3/image?v=9e2ebaed92f1')
        expect([image.getAttribute('loading'), image.style.maxWidth, image.style.maxHeight, image.style.borderRadius]).toEqual(['lazy', '12rem', '9rem', '0.375rem'])
        expect(buttons()).toEqual([
            ['Fix is live, send', PRIMARY],
            ['Edit', PLAIN],
            ['Discard', PLAIN],
        ])
    })

    it('is not there when none was written', async () => {
        await draw()
        await open(10)
        expect(panel()).toBeNull()
    })

    it('names someone when its writer or approver is not known', async () => {
        server.on('GET board/reports/7', withReply({ state: 'approved', written_by: { name: null, key: 'desk' }, approved_by: null }))
        await draw()
        await open(7)

        expect(texts('.fb-hint', panel())).toEqual(["Written by Someone's agent (\u2068desk\u2069)"])
    })
})

describe('sending it', () => {
    it('asks first, and ends the report', async () => {
        await draw()
        const dialog = await open(7)
        await press('Send now')

        expect(confirm.mock.calls).toEqual([['Send this reply to the reporter and mark the report Declined? The reporter is notified.']])
        expect(since()).toEqual([`${REPORT}/prepared/send {"fingerprint":"HASH"}`])
        expect(panel()).toBeNull()
        expect(texts('article .fb-prose', dialog)[0]).toBe('شكرًا على الاقتراح. الفواتير تبقى بالتاريخ الميلادي في الوقت الحالي.')
        expect(card(7).closest('.fb-col')?.getAttribute('data-status')).toBe('declined')
        expect(within(card(7)).queryByText('Reply ready')).toBeNull()
    })

    it('reads the numbers again when it says that a report is resolved', async () => {
        server.on(`POST board/reports/5/prepared/send`, reportWith(recorded.conversation, { status: 'resolved', prepared: null }))
        await draw()
        await open(5)
        await press('Fix is live, send')

        expect(confirm.mock.calls).toEqual([['Send this reply to the reporter and mark the report Resolved? The reporter is notified.']])
        expect(since()).toEqual(['POST board/reports/5/prepared/send {"fingerprint":"HASH"}', 'GET board'])
    })

    it('does nothing when it is not confirmed', async () => {
        confirm.mockReturnValue(false)
        await draw()
        await open(7)
        await press('Send now')
        await press('Discard')

        expect(confirm.mock.calls[1]).toEqual(['Discard this prepared reply?'])
        expect(since()).toEqual([])
    })

    it('happens once for two clicks', async () => {
        server.hold(`${REPORT}/prepared/send`)
        await draw()
        await open(7)
        await userEvent.dblClick(button('Send now'))
        await userEvent.click(button('Discard'))
        await server.give(`${REPORT}/prepared/send`)

        expect(confirm).toHaveBeenCalledTimes(1)
        expect(since()).toEqual([`${REPORT}/prepared/send {"fingerprint":"HASH"}`])
        expect(alerts()).toEqual([])
    })

    it('is about the reply that was on the screen', async () => {
        server
            .on('GET board/reports/7', withReply({ fingerprint: 'READ' }))
            .hold(`${REPORT}/status`)
            .on(`${REPORT}/status`, withReply({ fingerprint: 'NEWER', body: 'Something else.' }, { status: 'in_progress' }))
            .on(`${REPORT}/prepared/send`, refusal('changed', withReply({ fingerprint: 'NEWER', body: 'Something else.' })))
        await draw()
        await open(7)
        await choose('in_progress')
        await userEvent.click(button('Send now'))
        await server.give(`${REPORT}/status`)

        expect(since()[1]).toBe(`${REPORT}/prepared/send {"fingerprint":"READ"}`)
        expect(alerts()).toEqual(['This reply changed since it was shown. Review it again.'])
        expect(panel().querySelector('.fb-prose')?.textContent).toBe('Something else.')

        await userEvent.click(button('Send now'))
        await settle()
        expect(since()[2]).toBe(`${REPORT}/prepared/send {"fingerprint":"NEWER"}`)
    })
})

describe('approving and discarding it', () => {
    it('approves without a question, and says who did', async () => {
        server.on('GET board/reports/7', withReply({ outcome: 'resolved' })).on(`${REPORT}/prepared/approve`, withReply({ outcome: 'resolved', state: 'approved', approved_by: 'Omar' }))
        await draw()
        await open(7)
        await press('Approve, send when live')

        expect(confirm).not.toHaveBeenCalled()
        expect(since()).toEqual([`${REPORT}/prepared/approve {"fingerprint":"HASH"}`])
        expect(line()).toBe('Reply ready · waiting for the fix Resolved')
        expect(panel().querySelector('.fb-hint')?.textContent).toContain('approved by \u2068Omar\u2069')
        expect(within(card(7)).getByText('Reply ready')).toBeTruthy()
    })

    it('discards after a question', async () => {
        await draw()
        await open(7)
        await press('Discard')

        expect(since()).toEqual([`${REPORT}/prepared/discard {"fingerprint":"HASH"}`])
        expect(panel()).toBeNull()
        expect(within(card(7)).queryByText('Reply ready')).toBeNull()
    })
})

describe('editing it', () => {
    it.each([false, true])('changes the text, with the focus where the work is (Strict Mode: %s)', async (strict) => {
        server.on('GET board/reports/7', withReply({ image_url: 'https://app.test/image' }))
        await draw(boardConfig(), { strict })
        await open(7)
        await press('Edit')
        expect(field().value).toBe('Not now, thank you.')
        expect([field().rows, field().dir, field().className]).toEqual([5, 'auto', 'fb-textarea'])
        expect(document.activeElement).toBe(field())
        expect([field().selectionStart, field().selectionEnd]).toEqual([19, 19])
        expect(panel().querySelector('.fb-prose')).toBeNull()
        expect(panel().querySelector('img')).toBeNull()
        expect(buttons()).toEqual([
            ['Save', PRIMARY],
            ['Cancel', PLAIN],
        ])
        expect(since()).toEqual([])

        await userEvent.clear(field())
        await userEvent.type(field(), 'Later.')
        await press('Save')
        expect(since()).toEqual([`${REPORT}/prepared/edit {"fingerprint":"HASH","body":"Later."}`])
        expect(panel().querySelector('.fb-prose')?.textContent).toBe('شكرًا على الاقتراح. سنعود إليه لاحقًا.')
        expect(document.activeElement).toBe(button('Edit', panel()))
    })

    it('can be cancelled, which forgets the text', async () => {
        await draw()
        await open(7)
        await press('Edit')
        await userEvent.type(field(), ' And more.')
        await press('Cancel')
        expect(document.activeElement).toBe(button('Edit', panel()))

        await press('Edit')
        expect(field().value).toBe('شكرًا على الاقتراح. الفواتير تبقى بالتاريخ الميلادي في الوقت الحالي.')
        expect(since()).toEqual([])
    })

    it.each<[string, Answer | 'lost', string]>([
        ['the server does not take the text', { status: 422, body: { message: 'x', errors: { body: ['Write the reply.'] } } }, 'Write the reply.'],
        ['the connection is lost', 'lost', 'This was not saved. Try again.'],
    ])('keeps the text when %s', async (_, answer, text) => {
        server.on(`${REPORT}/prepared/edit`, answer, ok(recorded.edited))
        await draw()
        await open(7)
        await press('Edit')
        await userEvent.type(field(), '!')
        const typed = field().value
        await press('Save')

        expect(field().value).toBe(typed)
        expect(alerts()).toEqual([text])
        expect(field().nextElementSibling?.className).toBe('fb-error')
        expect(field().nextElementSibling?.textContent).toBe(text)

        await press('Save')
        expect(alerts()).toEqual([])
        expect(panel().querySelector('textarea')).toBeNull()
    })

    it('is about the reply it began with, whatever came since', async () => {
        const newer = withReply({ fingerprint: 'NEWER', body: 'By another agent.' }, { status: 'in_progress' })
        server
            .on('GET board/reports/7', withReply({ fingerprint: 'READ' }))
            .on(`${REPORT}/status`, newer)
            .on(`${REPORT}/prepared/edit`, refusal('changed', newer))
        await draw()
        await open(7)
        await press('Edit')
        await userEvent.type(field(), ' Bye.')
        await choose('in_progress')
        expect(field().value).toBe('Not now, thank you. Bye.')

        await press('Save')
        expect(since()[1]).toBe(`${REPORT}/prepared/edit {"fingerprint":"READ","body":"Not now, thank you. Bye."}`)
        expect(panel().querySelector('textarea')).toBeNull()
        expect(panel().querySelector('.fb-prose')?.textContent).toBe('By another agent.')
        expect(alerts()).toEqual(['This reply changed since it was shown. Review it again.'])

        await press('Edit')
        expect(field().value).toBe('By another agent.')
        expect(alerts()).toEqual([])
        await press('Save')
        expect(since()[2]).toBe(`${REPORT}/prepared/edit {"fingerprint":"NEWER","body":"By another agent."}`)
    })

    it('goes on when the reply was away for a while', async () => {
        server.on(`${REPORT}/status`, withReply(null, { status: 'declined' }), withReply({}, { status: 'in_review' }))
        await draw()
        await open(7)
        await press('Edit')
        await userEvent.type(field(), '!')
        const typed = field().value
        await choose('declined')
        expect(panel()).toBeNull()

        await choose('in_review')
        expect(field().value).toBe(typed)
        expect(document.activeElement).toBe(screen.getByLabelText('Status'))
    })

    it('does not take the focus from what is being written meanwhile', async () => {
        server.hold(`${REPORT}/prepared/edit`)
        await draw()
        await open(7)
        await press('Edit')
        await userEvent.click(button('Save'))
        const comment = screen.getByLabelText('Comment')
        await userEvent.type(comment, 'Hello')
        await server.give(`${REPORT}/prepared/edit`)

        expect(screen.queryByRole('button', { name: 'Save' })).toBeNull()
        expect(document.activeElement).toBe(comment)
    })

    it('waits for an action that is on its way, which gives the reply another fingerprint', async () => {
        server
            .on('GET board/reports/7', withReply({ outcome: 'resolved', fingerprint: 'READ' }))
            .hold(`${REPORT}/prepared/approve`)
            .on(`${REPORT}/prepared/approve`, withReply({ outcome: 'resolved', state: 'approved', fingerprint: 'APPROVED' }))
        await draw()
        await open(7)
        await userEvent.click(button('Approve, send when live'))
        await press('Edit')
        expect(panel().querySelector('textarea')).toBeNull()

        await server.give(`${REPORT}/prepared/approve`)
        await press('Edit')
        await press('Save')
        expect(since()[1]).toBe(`${REPORT}/prepared/edit {"fingerprint":"APPROVED","body":"Not now, thank you."}`)
    })
})

describe('a prepared reply that the server does not touch', () => {
    const notice = () => screen.getByRole('alert')

    it.each([
        ['gone', withReply(null), 'This reply is no longer waiting.'],
        ['approver_gone', withReply({ state: 'draft' }), 'The person who approved this reply is no longer a developer. Review it again.'],
        ['changed', withReply({ body: 'Another text.' }), 'This reply changed since it was shown. Review it again.'],
        ['busy', withReply({}), 'Another change to this reply is in progress. Try again in a moment.'],
    ])('says why (%s) and shows how it stands', async (code, now, text) => {
        server.on(`${REPORT}/prepared/send`, refusal(code, now)).on(`${REPORT}/priority`, ok(recorded.suggestion))
        await draw()
        await open(7)
        await press('Send now')

        expect(notice().textContent).toBe(text)
        expect(notice().className).toBe('fb-notice fb-notice--warning')
        expect(notice().nextElementSibling?.className).toBe('fb-feed')
        const { prepared } = (now.body as { data: DeveloperReport }).data
        expect(panel()?.querySelector('.fb-prose')?.textContent).toBe(prepared?.body)

        await userEvent.selectOptions(screen.getByLabelText('Priority'), 'low')
        await settle()
        expect(alerts()).toEqual([])
    })

    it('says so until the next action, a comment too', async () => {
        server.on(`${REPORT}/prepared/send`, refusal('changed', withReply({}))).on(`${REPORT}/comments`, ok({ data: { comment_id: 16, report: recorded.suggestion.data } }))
        await draw()
        await open(7)
        await press('Send now')
        await userEvent.type(screen.getByLabelText('Comment'), 'Hello')
        expect(alerts()).toHaveLength(1)

        await userEvent.click(button('Send'))
        await settle()
        expect(alerts()).toEqual([])
    })

    it('is told on the board when the dialog was closed meanwhile', async () => {
        server.hold(`${REPORT}/prepared/send`)
        await draw()
        await open(7)
        await userEvent.click(button('Send now'))
        await userEvent.keyboard('{Escape}')
        server.hold('GET board')
        await server.give(`${REPORT}/prepared/send`, refusal('gone', withReply(null)))

        expect(alerts()).toEqual(['This reply is no longer waiting.'])
        expect(within(card(7)).queryByText('Reply ready')).toBeNull()
    })

    it('keeps an edit that has to wait', async () => {
        server.on(`${REPORT}/prepared/edit`, refusal('busy', ok(recorded.suggestion)))
        await draw()
        await open(7)
        await press('Edit')
        await userEvent.type(field(), '!')
        const typed = field().value
        await press('Save')

        expect(field().value).toBe(typed)
        expect(notice().textContent).toBe('Another change to this reply is in progress. Try again in a moment.')
        expect(notice().className).toBe('fb-notice fb-notice--warning')
    })

    it('says that nothing was done when the connection is lost', async () => {
        server.on(`${REPORT}/prepared/discard`, 'lost')
        await draw()
        await open(7)
        await press('Discard')

        expect(notice().textContent).toBe('This was not saved. Try again.')
        expect(panel()).not.toBeNull()
    })
})
