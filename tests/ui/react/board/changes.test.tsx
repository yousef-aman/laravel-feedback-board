// @vitest-environment-options {"url": "https://app.test/feedback-board/kanban"}
import { cleanup, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { Answer } from './helpers'
import { alerts, boardConfig, boardWith, button, card, columns, draw, ok, open, recorded, reportWith, Server, settle, visit } from './helpers'

const LOST = 'This was not saved. Try again.'
const EXPIRED: Answer = { status: 401, body: { message: 'Unauthenticated.' } }

let server: Server

beforeEach(() => {
    visit('/feedback-board/kanban')
    localStorage.clear()
    server = new Server()
        .on('POST board/reports/10/status', ok(recorded.status))
        .on('POST board/reports/10/priority', ok(recorded.priority))
        .on('POST board/reports/10/assignee', ok(recorded.assignee))
})

afterEach(() => {
    cleanup()
    vi.unstubAllGlobals()
})

const texts = (selector: string, within_: ParentNode = document) => Array.from(within_.querySelectorAll(selector)).map((element) => element.textContent)
const status = () => screen.getByLabelText<HTMLSelectElement>('Status')
const priority = () => screen.getByLabelText<HTMLSelectElement>('Priority')
const comment = () => screen.getByLabelText<HTMLTextAreaElement>('Comment')
const columnOf = (id: number) => card(id).closest('.fb-col')?.getAttribute('data-status')
/** What was asked after the board and the report. */
const since = (requests = 2) => server.asked.slice(requests)

async function choose(list: HTMLSelectElement, value: string): Promise<void> {
    await userEvent.selectOptions(list, value)
    await settle()
}

describe('the status', () => {
    it('is changed at once, with what the list showed, and moves the card', async () => {
        server.hold('POST board/reports/10/status')
        await draw()
        await open(10)
        await choose(status(), 'in_progress')

        expect(status().value).toBe('in_progress')
        expect(since()).toEqual(['POST board/reports/10/status {"status":"in_progress","shown":"new"}'])

        await server.give('POST board/reports/10/status')
        expect(status().value).toBe('in_progress')
        expect(columnOf(10)).toBe('in_progress')
        expect(texts('.fb-entry__sentence')[0]).toContain('moved the report from “New” to “In progress”')
        expect(alerts()).toEqual([])
        expect(since()).toHaveLength(1)
    })

    it('leaves what is being written alone', async () => {
        await draw()
        await open(10)
        await userEvent.click(button('Internal note'))
        await userEvent.type(comment(), 'Ask Dana')
        await choose(status(), 'in_progress')

        expect(comment().value).toBe('Ask Dana')
        expect(button('Internal note').getAttribute('aria-pressed')).toBe('true')
    })

    it.each<[string, Answer]>([
        ['closed', reportWith(recorded.waiting, { status: 'closed' })],
        ['resolved', reportWith(recorded.waiting, { status: 'resolved' })],
    ])('reads the numbers again when the report becomes %s, since they count it', async (to, answer) => {
        server.on('POST board/reports/10/status', answer)
        await draw()
        await open(10)
        server.on('GET board', boardWith(({ id, status: now }) => ({ status: id === 10 ? (to as 'closed') : now, news: null }), { resolved: 3 }))
        await choose(status(), to)

        expect(since()).toEqual([`POST board/reports/10/status {"status":"${to}","shown":"new"}`, 'GET board'])
        expect(screen.getByText(/^Resolved: 3/)).toBeTruthy()
        expect(columnOf(10)).toBe(to)
    })

    it('goes back when the reporter reopened the report meanwhile, and shows what they wrote', async () => {
        server
            .on('GET board', boardWith(({ id }) => (id === 4 ? { status: 'resolved', answer: null } : {})))
            .on('GET board/reports/4', reportWith(recorded.reopened, { status: 'resolved', answer: null, feed: [] }))
            .on('POST board/reports/4/status', { status: 409, body: recorded.refusedStatus }, reportWith(recorded.reopened, { status: 'closed' }))
        await draw()
        const dialog = await open(4)
        server.on('GET board', ok(recorded.board))
        await choose(status(), 'closed')

        expect(since()[0]).toBe('POST board/reports/4/status {"status":"closed","shown":"resolved"}')
        expect(status().value).toBe('in_review')
        expect(document.activeElement).toBe(status())
        expect(columnOf(4)).toBe('in_review')
        expect(within(dialog).getByText('Not fixed yet')).toBeTruthy()
        expect(within(dialog).getByText('Still nothing, not even in spam.')).toBeTruthy()

        const notice = within(dialog).getByRole('alert')
        expect(notice.textContent).toBe('The reporter reopened report #4 because the problem is not fixed yet. Your change was not saved.')
        expect(notice.className).toBe('fb-notice fb-notice--warning fb-cover__error')
        expect(notice.previousElementSibling?.className).toBe('fb-cover fb-cover--empty')

        await choose(status(), 'closed')
        expect(server.asked).toContain('POST board/reports/4/status {"status":"closed","shown":"in_review"}')
        expect(within(dialog).queryByRole('alert')).toBeNull()
        expect(status().value).toBe('closed')
    })

    it.each<[string, Answer | 'lost', string]>([
        ['the connection is lost', 'lost', LOST],
        ['the session has ended', EXPIRED, 'Your session has expired. Reload the page and try again.'],
        ['another change is running', { status: 409, body: { message: '', code: 'busy', data: recorded.waiting.data } }, 'Another change to this reply is in progress. Try again in a moment.'],
    ])('goes back when %s', async (_, answer, text) => {
        server.on('POST board/reports/10/status', answer, ok(recorded.status))
        await draw()
        await open(10)
        await choose(status(), 'in_progress')

        expect(status().value).toBe('new')
        expect(columnOf(10)).toBe('new')
        expect(alerts()).toEqual([text])

        await choose(status(), 'in_progress')
        expect(status().value).toBe('in_progress')
        expect(alerts()).toEqual([])
    })

    it('says where the prepared reply is that another change is running', async () => {
        server.on('POST board/reports/7/status', { status: 409, body: { message: '', code: 'busy', data: recorded.suggestion.data } })
        await draw()
        await open(7)
        await choose(status(), 'in_progress')

        const notice = screen.getByRole('alert')
        expect(notice.className).toBe('fb-notice fb-notice--warning')
        expect([notice.previousElementSibling?.className, notice.nextElementSibling?.className]).toEqual(['fb-panel fb-section', 'fb-feed'])
    })

    it('can be changed again before the answer', async () => {
        server.hold('POST board/reports/10/status').on('POST board/reports/10/status', ok(recorded.status), reportWith(recorded.waiting, { status: 'in_review' }))
        await draw()
        await open(10)
        await choose(status(), 'in_progress')
        await choose(status(), 'in_review')
        expect(since()).toHaveLength(1)

        await server.give('POST board/reports/10/status')
        expect(status().value).toBe('in_review')
        await server.give('POST board/reports/10/status')
        expect(since()).toEqual([
            'POST board/reports/10/status {"status":"in_progress","shown":"new"}',
            'POST board/reports/10/status {"status":"in_review","shown":"in_progress"}',
        ])
        expect(status().value).toBe('in_review')
        expect(columnOf(10)).toBe('in_review')
    })

    it('is sent once in Strict Mode', async () => {
        await draw(boardConfig(), { strict: true })
        await open(10)
        await choose(status(), 'in_progress')

        expect(server.asked).toEqual(['GET board', 'GET board/reports/10', 'POST board/reports/10/status {"status":"in_progress","shown":"new"}'])
    })
})

describe('the priority', () => {
    it('can be chosen and cleared, and the card shows it', async () => {
        server.hold('POST board/reports/10/priority').on('POST board/reports/10/priority', ok(recorded.priority), ok(recorded.waiting))
        await draw()
        await open(10)
        await choose(priority(), 'high')
        expect(priority().value).toBe('high')

        await server.give('POST board/reports/10/priority')
        expect(texts('.fb-card__prio', card(10))).toEqual(['High'])
        await choose(priority(), '')
        await server.give('POST board/reports/10/priority')
        expect(card(10).querySelector('.fb-card__prio')).toBeNull()
        expect(since()).toEqual(['POST board/reports/10/priority {"priority":"high"}', 'POST board/reports/10/priority {"priority":null}'])
    })

    it('goes back when it could not be saved', async () => {
        server.on('POST board/reports/10/priority', 'lost')
        await draw()
        await open(10)
        await choose(priority(), 'high')

        expect(priority().value).toBe('')
        expect(alerts()).toEqual([LOST])
    })
})

describe('the assignee', () => {
    it('is me, once, or nobody, with the focus where it was', async () => {
        server.hold('POST board/reports/10/assignee').on('POST board/reports/10/assignee', ok(recorded.assignee), ok(recorded.waiting))
        await draw()
        await open(10)
        await userEvent.dblClick(button('Assign to me'))
        expect(since()).toEqual(['POST board/reports/10/assignee {"assignee":"me"}'])

        await server.give('POST board/reports/10/assignee')
        expect(texts('.fb-prop__who > *').slice(0, 3)).toEqual(['ع', 'عمر الزهراني', 'Unassign'])
        expect(texts('.fb-card__people .fb-sr-only', card(10))).toEqual(['Reporter: Lena Hart', 'Assignee: عمر الزهراني'])
        expect(document.activeElement).toBe(button('Unassign'))

        await userEvent.click(button('Unassign'))
        await server.give('POST board/reports/10/assignee')
        expect(since()).toEqual(['POST board/reports/10/assignee {"assignee":"me"}', 'POST board/reports/10/assignee {"assignee":null}'])
        expect(document.activeElement).toBe(button('Assign to me'))
    })

    it('stays when it could not be saved', async () => {
        server.on('POST board/reports/10/assignee', 'lost', ok(recorded.assignee))
        await draw()
        await open(10)
        await userEvent.click(button('Assign to me'))
        await settle()
        expect(alerts()).toEqual([LOST])

        await userEvent.click(button('Assign to me'))
        await settle()
        expect(alerts()).toEqual([])
        expect(button('Unassign')).toBeTruthy()
    })
})

describe('changes of the dialog and of the board', () => {
    it('are asked for one after another, so that no older answer wins', async () => {
        server
            .on('POST board/reports/10/status', reportWith(recorded.waiting, { status: 'closed' }))
            .on('POST board/reports/10/priority', reportWith(recorded.waiting, { status: 'closed', priority: 'high' }))
        await draw()
        await open(10)
        server.hold('GET board').on('GET board', boardWith(({ id, status: now }) => (id === 10 ? { status: 'closed' } : { status: now })))
        await choose(status(), 'closed')
        await choose(priority(), 'high')
        expect(since()).toEqual(['POST board/reports/10/status {"status":"closed","shown":"new"}', 'GET board'])

        await server.give('GET board')
        expect(since()).toHaveLength(3)
        expect(columnOf(10)).toBe('closed')
        expect(texts('.fb-card__prio', card(10))).toEqual(['High'])
        expect(priority().value).toBe('high')
    })

    it('reach the card also when the dialog was closed before the answer', async () => {
        server.hold('POST board/reports/10/priority')
        await draw()
        await open(10)
        await choose(priority(), 'high')
        await userEvent.keyboard('{Escape}')
        server.hold('GET board')
        await server.give('POST board/reports/10/priority')

        expect(texts('.fb-card__prio', card(10))).toEqual(['High'])
        expect(screen.queryByRole('dialog')).toBeNull()
        expect(alerts()).toEqual([])
    })

    it('that fail after the same report was opened again are told in its dialog', async () => {
        server.hold('POST board/reports/10/status')
        await draw()
        await open(10)
        await choose(status(), 'in_progress')
        await userEvent.keyboard('{Escape}')
        await userEvent.click(card(10))
        await server.give('POST board/reports/10/status', 'lost')
        await settle()

        expect(alerts()).toEqual([LOST])
        expect(screen.getByRole('dialog').contains(screen.getByRole('alert'))).toBe(true)
        expect(status().value).toBe('new')

        await userEvent.keyboard('{Escape}')
        expect(alerts()).toEqual([])
    })

    it('that fail after the dialog was closed are told on the board', async () => {
        server.hold('POST board/reports/10/status').hold('POST board/reports/10/priority')
        await draw()
        await open(10)
        await choose(priority(), 'high')
        await userEvent.keyboard('{Escape}')
        await server.give('POST board/reports/10/priority', 'lost')
        expect(alerts()).toEqual([LOST])

        await open(10)
        expect(alerts()).toEqual([])
        await choose(status(), 'closed')
        await userEvent.keyboard('{Escape}')
        await server.give('POST board/reports/10/status', { status: 409, body: { message: '', code: 'reopened', data: recorded.waiting.data } })
        expect(alerts()).toEqual(['The reporter reopened report #10 because the problem is not fixed yet. Your change was not saved.'])
        expect(columns()['new']).toEqual([10, 9])
    })
})
