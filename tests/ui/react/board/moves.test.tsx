// @vitest-environment-options {"url": "https://app.test/feedback-board/kanban"}
import { cleanup, fireEvent, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { BoardDocument, Status } from '../../../../ui/core/contract'
import type { Answer } from './helpers'
import { alerts, boardConfig, boardWith, button, card, column, columns, drag, dragData, draw, ok, pickUp, recorded, Server, settle, visit } from './helpers'

const MOVE = 'POST board/moves'
const move = (report: number, status: Status, shown: Status) => `${MOVE} ${JSON.stringify({ report, status, shown })}`
const as = (statuses: Readonly<Record<number, Status>>) => boardWith(({ id, status }) => ({ status: statuses[id] ?? status }))
const refusal = (code: string, { body }: Answer = ok(recorded.board)): Answer => ({ status: 409, body: { message: '', code, data: (body as { data: BoardDocument }).data } })
const highlighted = () => Array.from(document.querySelectorAll('.fb-col--over')).map((element) => element.getAttribute('data-status'))

let server: Server

beforeEach(() => {
    visit('/feedback-board/kanban')
    server = new Server().on(MOVE, ok(recorded.boardMoved))
})

afterEach(() => {
    cleanup()
    vi.unstubAllGlobals()
})

describe('a card that is dragged to another column', () => {
    it('is there at once, and the board then shows what the server says', async () => {
        server.hold(MOVE).on(MOVE, boardWith(({ id }) => (id === 10 ? { status: 'in_review' } : id === 1 ? { title: 'Changed by someone else' } : {}), { confirmed: 7 }))
        await draw()
        await drag(10, 'in_review')

        expect(columns()).toMatchObject({ new: [9], in_review: [10, 7, 6, 4] })
        expect(column('in_review').querySelector('.fb-col__count')?.textContent).toBe('4')
        expect(server.asked).toEqual(['GET board', move(10, 'in_review', 'new')])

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

        expect(server.asked[1]).toBe(move(4, 'closed', 'resolved'))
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
        expect(server.asked[1]).toBe(move(5, 'closed', 'in_progress'))
    })

    it('is sent once in Strict Mode', async () => {
        await draw(boardConfig(), { strict: true })
        await drag(10, 'in_review')

        expect(server.asked).toEqual(['GET board', move(10, 'in_review', 'new')])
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
        expect(server.asked).toEqual(['GET board', move(10, 'in_review', 'new'), move(9, 'closed', 'new')])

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
        expect(server.asked.slice(1)).toEqual([move(10, 'in_review', 'new'), move(10, 'in_progress', 'in_review')])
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

        expect(server.asked.slice(1)).toEqual([move(4, 'in_progress', 'resolved'), move(4, 'closed', 'resolved')])
        expect(columns()).toMatchObject({ in_review: [7, 6, 4], closed: [1] })
        expect(alerts()).toEqual(['The reporter reopened report #4 because the problem is not fixed yet. Your change was not saved.'])

        // Now it was seen.
        server.on(MOVE, as({ 4: 'closed' }))
        await drag(4, 'closed')
        await server.give(MOVE)
        expect(server.asked[3]).toBe(move(4, 'closed', 'in_review'))
        expect(columns()['closed']).toEqual([4, 1])
    })
})

describe('a drag that moves nothing', () => {
    afterEach(() => {
        expect(server.asked).toEqual(['GET board'])
        expect(columns()).toEqual({ new: [10, 9], in_review: [7, 6, 4], in_progress: [5], resolved: [8, 3], closed: [1], declined: [2] })
        expect(highlighted()).toEqual([])
    })

    it('ends in the column where it began', async () => {
        await draw()
        await drag(6, 'in_review')
    })

    it('ends outside the columns', async () => {
        await draw()
        const held = pickUp(card(6))
        held.enter(column('closed'))
        held.leave(column('closed'))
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

describe('while a card is dragged', () => {
    it('looks picked up, and carries itself only', async () => {
        await draw()
        const held = pickUp(card(10))

        expect(card(10).className).toBe('fb-card fb-card--dragging')
        expect(card(9).className).toBe('fb-card')
        expect(held.data.effectAllowed).toBe('move')
        expect(held.data.types).toEqual(['id', 'shown'])
        held.cancel()
        expect(card(10).className).toBe('fb-card')
    })

    it('the column below it stands out, whatever is in the column', async () => {
        await draw()
        const held = pickUp(card(10))
        held.enter(column('in_review'))
        expect(highlighted()).toEqual(['in_review'])

        held.enter(card(7))
        held.leave(column('in_review'))
        held.enter(card(6))
        held.leave(card(7))
        expect(highlighted()).toEqual(['in_review'])

        held.enter(column('closed'))
        held.leave(card(6))
        expect(highlighted()).toEqual(['closed'])

        held.leave(column('closed'))
        expect(highlighted()).toEqual([])
        held.enter(column('in_review'))
        held.drop(column('in_review'))
        expect(highlighted()).toEqual([])
        await settle()
    })

    it('no column stands out for a text or a file', async () => {
        await draw()
        const held = pickUp(null, dragData({ 'text/plain': 'x' }))
        held.enter(column('closed'))

        expect(highlighted()).toEqual([])
        fireEvent.dragLeave(column('closed'), { dataTransfer: held.data })
        expect(highlighted()).toEqual([])
    })
})
