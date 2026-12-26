// @vitest-environment-options {"url": "https://app.test/feedback-board/kanban"}
import { cleanup, fireEvent, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { BoardDocument, Status } from '../../../../ui/core/contract'
import type { Answer } from './helpers'
import { alerts, boardConfig, boardWith, button, card, column, columns, drag, dragData, draw, ok, layOut, pickUp, recorded, Server, settle, visit } from './helpers'

const MOVE = 'POST board/moves'
const move = (report: number, status: Status, shown: Status, above: number | null, below: number | null) => `${MOVE} ${JSON.stringify({ report, status, shown, above, below })}`
const as = (statuses: Readonly<Record<number, Status>>) => boardWith(({ id, status }) => ({ status: statuses[id] ?? status }))
const refusal = (code: string, { body }: Answer = ok(recorded.board)): Answer => ({ status: 409, body: { message: '', code, data: (body as { data: BoardDocument }).data } })
/** The column, and what is in it from top to bottom, with the gap as 0. */
function gap(): [string | null | undefined, number[]] | null {
    const found = document.querySelectorAll('.fb-card-gap')
    expect(found.length).toBeLessThan(2)
    const body = found[0]?.parentElement
    if (!body) return null

    return [body.closest('.fb-col')?.getAttribute('data-status'), Array.from(body.children).filter((one) => !one.classList.contains('fb-card--away')).map((one) => Number(one.getAttribute('data-report')))]
}

let server: Server

beforeEach(() => {
    visit('/feedback-board/kanban')
    server = new Server().on(MOVE, ok(recorded.boardMoved))
})

afterEach(() => {
    cleanup()
    vi.unstubAllGlobals()
    vi.restoreAllMocks()
})

describe('a card that is dragged to another column', () => {
    it('is there at once, and the board then shows what the server says', async () => {
        server.hold(MOVE).on(MOVE, boardWith(({ id }) => (id === 10 ? { status: 'in_review' } : id === 1 ? { title: 'Changed by someone else' } : {}), { confirmed: 7 }))
        await draw()
        await drag(10, 'in_review')

        expect(columns()).toMatchObject({ new: [9], in_review: [10, 7, 6, 4] })
        expect(column('in_review').querySelector('.fb-col__count')?.textContent).toBe('4')
        expect(server.asked).toEqual(['GET board', move(10, 'in_review', 'new', null, 7)])

        await server.give(MOVE)
        expect(columns()).toMatchObject({ new: [9], in_review: [10, 7, 6, 4] })
        expect(card(1).textContent).toContain('Changed by someone else')
        expect(screen.getByText(/^Confirmed: 7/)).toBeTruthy()
        expect(alerts()).toEqual([])
        expect(server.asked).toHaveLength(2)
    })

    it('goes back when the reporter reopened the report meanwhile, and says so', async () => {
        server.on('GET board', as({ 4: 'resolved' })).on(MOVE, { status: 409, body: recorded.boardRefusedMove })
        await draw()
        expect(columns()['resolved']).toEqual([8, 4, 3])
        await drag(4, 'closed')

        expect(server.asked[1]).toBe(move(4, 'closed', 'resolved', null, 1))
        expect(columns()).toMatchObject({ in_review: [7, 6, 4], resolved: [8, 3], closed: [1] })
        expect(alerts()).toEqual(['The reporter reopened report #4 because the problem is not fixed yet. Your change was not saved.'])
        const notice = screen.getByRole('alert')
        expect(notice.className).toBe('fb-notice fb-notice--warning')
        expect(notice.previousElementSibling?.className).toBe('fb-numbers')
        expect(notice.nextElementSibling?.className).toBe('fb-kanban__columns')
    })

    it.each<[string, Answer | 'lost', string]>([
        ['another change is running', refusal('busy'), 'Try again in a moment.'],
        ['the connection is lost', 'lost', 'This was not saved. Try again.'],
        ['the server fails', { status: 500, body: { message: 'Server Error' } }, 'This was not saved. Try again.'],
        ['the session has ended', { status: 401, body: { message: 'Unauthenticated.' } }, 'Your session has expired. Reload the page and try again.'],
        ['there were too many', { status: 429, body: { message: 'Too Many Attempts.' } }, 'Too many requests in a short time. Wait a minute and try again.'],
    ])('goes back when %s', async (_, answer, text) => {
        server.on(MOVE, answer)
        await draw()
        await drag(10, 'closed')

        expect(columns()).toMatchObject({ new: [10, 9], closed: [1] })
        expect(alerts()).toEqual([text])
    })

    it.each<[string, () => Promise<unknown>]>([
        ['the next move', () => drag(9, 'in_review')],
        ['a report is opened', () => userEvent.click(card(5))],
        ['a filter is chosen', () => userEvent.click(button('Bug 4'))],
    ])('says why it went back until %s', async (_, next) => {
        server.on(MOVE, 'lost', ok(recorded.boardMoved))
        await draw()
        await drag(10, 'closed')
        expect(alerts()).toHaveLength(1)

        await next()
        await settle()
        expect(alerts()).toEqual([])
    })

    it('can be one of a filtered board', async () => {
        visit('/feedback-board/kanban?type=bug')
        server.on(MOVE, as({ 5: 'closed' }))
        await draw()
        await drag(5, 'closed')

        expect(columns()).toEqual({ in_review: [4], closed: [5], resolved: [8, 3] })
        expect(server.asked[1]).toBe(move(5, 'closed', 'in_progress', null, null))
    })

    it('is sent once in Strict Mode', async () => {
        await draw(boardConfig(), { strict: true })
        await drag(10, 'in_review')

        expect(server.asked).toEqual(['GET board', move(10, 'in_review', 'new', null, 7)])
    })
})

describe('moves that follow each other quickly', () => {
    it('are sent one after the other, and none goes back in between', async () => {
        server.hold(MOVE).on(MOVE, as({ 10: 'in_review' }), as({ 10: 'in_review', 9: 'closed' }))
        await draw()
        await drag(10, 'in_review')
        await drag(9, 'closed')
        expect(columns()).toEqual({ in_review: [10, 7, 6, 4], in_progress: [5], resolved: [8, 3], closed: [9, 1], declined: [2] })
        expect(server.asked).toHaveLength(2)

        await server.give(MOVE)
        expect(columns()['closed']).toEqual([9, 1])
        expect(server.asked).toEqual(['GET board', move(10, 'in_review', 'new', null, 7), move(9, 'closed', 'new', null, 1)])

        await server.give(MOVE)
        expect(columns()).toMatchObject({ in_review: [10, 7, 6, 4], closed: [9, 1] })
    })

    it('keep the second card where it was dropped when the first one goes back', async () => {
        server.hold(MOVE).on(MOVE, 'lost', as({ 9: 'closed' }))
        await draw()
        await drag(10, 'in_review')
        await drag(9, 'closed')
        await server.give(MOVE)
        expect(columns()).toMatchObject({ new: [10], closed: [9, 1] })
        expect(alerts()).toEqual(['This was not saved. Try again.'])

        await server.give(MOVE)
        expect(columns()).toMatchObject({ new: [10], closed: [9, 1] })
        expect(alerts()).toEqual(['This was not saved. Try again.'])
    })

    it('can be of the same card, each with the column it was picked up from', async () => {
        server.hold(MOVE).on(MOVE, 'lost', as({ 10: 'in_progress' }))
        await draw()
        await drag(10, 'in_review')
        await drag(10, 'in_progress')
        expect(columns()).toMatchObject({ new: [9], in_review: [7, 6, 4], in_progress: [10, 5] })

        await server.give(MOVE)
        expect(columns()['in_progress']).toEqual([10, 5])
        await server.give(MOVE)
        expect(server.asked.slice(1)).toEqual([move(10, 'in_review', 'new', null, 7), move(10, 'in_progress', 'in_review', null, 5)])
        expect(columns()['in_progress']).toEqual([10, 5])
        // It is where the developer wanted it, so nothing went wrong in the end.
        expect(alerts()).toEqual([])
    })

    it('do not overrule a "Not yet" that nobody has seen', async () => {
        const reopened = refusal('reopened', ok({ data: recorded.boardRefusedMove.data }))
        server.hold(MOVE).on('GET board', as({ 4: 'resolved' })).on(MOVE, reopened)
        await draw()
        await drag(4, 'in_progress')
        await drag(4, 'closed')
        await server.give(MOVE)
        await server.give(MOVE)

        expect(server.asked.slice(1)).toEqual([move(4, 'in_progress', 'resolved', null, 5), move(4, 'closed', 'resolved', null, 1)])
        expect(columns()).toMatchObject({ in_review: [7, 6, 4], closed: [1] })
        expect(alerts()).toEqual(['The reporter reopened report #4 because the problem is not fixed yet. Your change was not saved.'])

        // Now it was seen.
        server.on(MOVE, as({ 4: 'closed' }))
        await drag(4, 'closed')
        await server.give(MOVE)
        expect(server.asked[3]).toBe(move(4, 'closed', 'in_review', null, 1))
        expect(columns()['closed']).toEqual([4, 1])
    })
})

describe('a drag that moves nothing', () => {
    afterEach(() => {
        expect(server.asked).toEqual(['GET board'])
        expect(columns()).toEqual({ new: [10, 9], in_review: [7, 6, 4], in_progress: [5], resolved: [8, 3], closed: [1], declined: [2] })
        expect(gap()).toBeNull()
    })

    it.each([110, 140])('ends where it began, at %i', async (y) => {
        await draw()
        layOut()
        const held = pickUp(card(6))
        held.over(column('in_review'), { y: 310 })
        held.over(column('in_review'), { y })
        expect(gap()).toEqual(['in_review', [7, 0, 4]])
        held.drop(column('in_review'), { y })
        await settle()
    })

    it('ends outside the columns', async () => {
        await draw()
        const held = pickUp(card(6))
        held.enter(column('closed'))
        expect(card(6).className).toBe('fb-card fb-card--away')
        held.leave(column('closed'), { x: -5 })
        expect(gap()).toBeNull()
        expect(card(6).className).toBe('fb-card')
        held.cancel()
        expect(card(6).className).toBe('fb-card')
    })

    it.each<[string, Record<string, string>]>([
        ['a text', { 'text/plain': '10' }],
        ['a link', { 'text/uri-list': 'https://app.test', 'text/plain': 'https://app.test' }],
        ['a file', { Files: '' }],
        ['something of the page with a number of its own', { id: '10' }],
        ['a card of another board', { id: '77', shown: 'new' }],
    ])('is %s', async (_, data) => {
        await draw()
        const held = pickUp(null, dragData(data))

        // Handled, so the browser does not leave the page for a file or a link.
        expect(held.enter(column('closed'))).toBe(true)
        expect(held.over(column('closed'))).toBe(true)
        expect(held.drop(column('closed'))).toBe(true)
        await settle()
        expect(alerts()).toEqual([])
    })
})

describe('a card that is put elsewhere in its column', () => {
    it.each<[string, number, number, number | null, number | null, number[]]>([
        ['up', 4, 20, null, 7, [4, 7, 6]],
        ['between two', 4, 120, 7, 6, [7, 4, 6]],
        ['down', 7, 190, 6, 4, [6, 7, 4]],
        ['to the bottom', 7, 480, 4, null, [6, 4, 7]],
    ])('goes %s, and stays there', async (_, id, y, above, below, order) => {
        server.hold(MOVE).on(MOVE, ok({ data: { ...recorded.board.data, reports: order.map((one) => recorded.board.data.reports.find((report) => report.id === one)) } }))
        await draw()
        layOut()
        const held = pickUp(card(id))
        held.over(column('in_review'), { y })
        held.drop(column('in_review'), { y })
        await settle()
        expect(columns()).toMatchObject({ new: [10, 9], in_review: order })
        expect(server.asked.slice(1)).toEqual([move(id, 'in_review', 'in_review', above, below)])

        await server.give(MOVE)
        expect(columns()).toEqual({ in_review: order })
        expect(alerts()).toEqual([])
    })

    it('goes back when it was not saved', async () => {
        server.on(MOVE, 'lost')
        await draw()
        await drag(4, 'in_review')
        expect(columns()['in_review']).toEqual([7, 6, 4])
        expect(alerts()).toEqual(['This was not saved. Try again.'])
    })

    it('is put between the cards that the filter shows', async () => {
        visit('/feedback-board/kanban?type=bug')
        server.on('GET board', as({ 5: 'resolved' }))
        await draw()
        expect(columns()['resolved']).toEqual([8, 5, 3])
        await drag(3, 'resolved')
        expect(server.asked[1]).toBe(move(3, 'resolved', 'resolved', null, 8))
    })

    it('that has just been taken out of the column goes back into it, wherever that is', async () => {
        server.hold(MOVE).on(MOVE, as({ 8: 'closed' }), ok(recorded.board))
        await draw()
        await drag(8, 'closed')
        await drag(8, 'resolved')
        await server.give(MOVE)
        await server.give(MOVE)
        // The same status twice with a place would mean that only the place has changed.
        expect(server.asked.slice(1)).toEqual([move(8, 'closed', 'resolved', null, 1), `${MOVE} {"report":8,"status":"resolved","shown":"resolved"}`])
    })
})

describe('Alt with an arrow', () => {
    const press = (id: number, key: string, more = {}) => !fireEvent.keyDown(card(id), { key, altKey: true, ...more })

    it('moves the card one step, and the card keeps the focus', async () => {
        await draw()
        card(6).focus()
        expect(press(6, 'ArrowDown')).toBe(true)
        expect(columns()['in_review']).toEqual([7, 4, 6])
        expect(document.activeElement).toBe(card(6))
        press(6, 'ArrowUp')
        press(6, 'ArrowUp')
        expect(columns()['in_review']).toEqual([6, 7, 4])
        expect(document.activeElement).toBe(card(6))
        await settle()

        expect(server.asked.slice(1)).toEqual([move(6, 'in_review', 'in_review', 4, null), move(6, 'in_review', 'in_review', 7, 4), move(6, 'in_review', 'in_review', null, 7)])
        expect(screen.queryByRole('dialog')).toBeNull()
    })

    it('does nothing at the end of the column, while it is held down, or without Alt', async () => {
        await draw()
        expect(press(7, 'ArrowUp')).toBe(true)
        press(4, 'ArrowDown')
        press(6, 'ArrowDown', { repeat: true })
        expect(press(6, 'ArrowDown', { altKey: false })).toBe(false)
        expect(press(6, 'ArrowLeft')).toBe(false)
        await settle()
        expect(server.asked).toEqual(['GET board'])
        expect(columns()['in_review']).toEqual([7, 6, 4])
    })
})

describe('while a card is dragged', () => {
    it('carries itself only, and leaves its place to the gap', async () => {
        await draw()
        Object.defineProperty(card(10), 'offsetHeight', { value: 87 })
        const held = pickUp(card(10))
        expect(held.data.effectAllowed).toBe('move')
        expect(held.data.types).toEqual(['id', 'shown'])
        // The browser takes its picture of the card after this event.
        expect(card(10).className).toBe('fb-card')

        held.enter(column('new'))
        expect(card(10).className).toBe('fb-card fb-card--away')
        expect(card(9).className).toBe('fb-card')
        expect(gap()).toEqual(['new', [0, 9]])
        expect(document.querySelector<HTMLElement>('.fb-card-gap')?.style.blockSize).toBe('87px')

        held.cancel()
        expect(card(10).className).toBe('fb-card')
        expect(gap()).toBeNull()
    })

    it('the gap goes where the card would land', async () => {
        await draw()
        layOut()
        const held = pickUp(card(10))
        held.over(card(7), { y: 49 })
        expect(gap()).toEqual(['in_review', [0, 7, 6, 4]])
        // The gap has moved the card down, so the pointer is still above its middle.
        held.over(column('in_review'), { y: 149 })
        expect(gap()).toEqual(['in_review', [0, 7, 6, 4]])
        held.over(card(7), { y: 151 })
        expect(gap()).toEqual(['in_review', [7, 0, 6, 4]])
        held.over(column('in_review'), { y: 490 })
        expect(gap()).toEqual(['in_review', [7, 6, 4, 0]])
        held.leave(card(4), { x: 150, y: 400 })
        expect(gap()).toEqual(['in_review', [7, 6, 4, 0]])
        held.cancel()
    })

    it('the nearest column counts below a short one and between two', async () => {
        await draw()
        layOut()
        const board = column('new').parentElement as HTMLElement
        const held = pickUp(card(10))
        held.over(board, { x: 450, y: 900 })
        expect(gap()).toEqual(['closed', [1, 0]])
        held.over(board, { x: 330, y: 900 })
        expect(gap()).toEqual(['resolved', [8, 3, 0]])
        held.drop(board, { x: 330, y: 900 })
        await settle()
        expect(server.asked[1]).toBe(move(10, 'resolved', 'new', 3, null))
    })

    it('an empty column has the gap in place of its words', async () => {
        server.on('GET board', as({ 1: 'new' }))
        await draw()
        expect(column('closed').querySelector('.fb-col__empty')).not.toBeNull()
        const held = pickUp(card(10))
        held.enter(column('closed'))
        expect(gap()).toEqual(['closed', [0]])
        held.cancel()
        expect(column('closed').querySelector('.fb-col__empty')).not.toBeNull()
    })

    it('there is a gap for a card from another window too', async () => {
        await draw()
        const held = pickUp(null, dragData({ id: '10', shown: 'new' }))
        held.enter(column('closed'))
        expect(gap()).toEqual(['closed', [0, 1]])
        held.drop(column('closed'), { y: -1 })
        await settle()
        expect(server.asked[1]).toBe(move(10, 'closed', 'new', null, 1))
        expect(gap()).toBeNull()
    })

    it('there is none for a text or a file', async () => {
        await draw()
        const held = pickUp(null, dragData({ 'text/plain': 'x' }))
        held.enter(column('closed'))
        expect(gap()).toBeNull()
        held.leave(column('closed'))
        expect(gap()).toBeNull()
    })
})
