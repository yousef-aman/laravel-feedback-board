// @vitest-environment-options {"url": "https://app.test/feedback-board/kanban"}
import { act, cleanup, fireEvent, render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ICONS } from '../../../../ui/core/icons'
import { ReportButton } from '../../../../ui/react'
import { Board } from '../../../../ui/react/board/Board'
import { formConfig, launcher, stylesheetLink } from '../helpers'
import { alerts, arabicConfig, boardConfig, boardWith, button, card, column, columns, draw, ok, recorded, Server, settle, visit } from './helpers'

let server: Server

beforeEach(() => {
    document.head.innerHTML = ''
    visit('/feedback-board/kanban')
    server = new Server()
})

afterEach(() => {
    cleanup()
    vi.unstubAllGlobals()
})

const texts = (selector: string, within_: ParentNode = document) => Array.from(within_.querySelectorAll(selector)).map((element) => element.textContent)
const icon = (element: Element | null) => Object.entries(ICONS).find(([, path]) => path === element?.querySelector('svg path')?.getAttribute('d'))?.[0]

describe('the columns', () => {
    it('has one for each status, with its colour, its count and the newest report first', async () => {
        await draw()

        expect(columns()).toEqual({ new: [10, 9], in_review: [7, 6, 4], in_progress: [5], resolved: [8, 3], closed: [1], declined: [2] })
        const headers = Array.from(document.querySelectorAll('.fb-col')).map((element) => [
            element.getAttribute('data-status'),
            element.querySelector('.fb-dot')?.className,
            element.querySelector('h3')?.textContent,
            element.querySelector('.fb-col__count')?.textContent,
        ])
        expect(headers).toEqual([
            ['new', 'fb-dot fb-dot--gray', 'New', '2'],
            ['in_review', 'fb-dot fb-dot--info', 'In review', '3'],
            ['in_progress', 'fb-dot fb-dot--warning', 'In progress', '1'],
            ['resolved', 'fb-dot fb-dot--success', 'Resolved', '2'],
            ['closed', 'fb-dot fb-dot--gray', 'Closed', '1'],
            ['declined', 'fb-dot fb-dot--danger', 'Declined', '1'],
        ])
    })

    it('says that a column is empty', async () => {
        server.on('GET board', boardWith(() => ({ status: 'new' })))
        await draw()

        expect(within(column('closed')).getByText('No items').className).toBe('fb-col__empty')
        expect(within(column('new')).queryByText('No items')).toBeNull()
        expect(column('closed').querySelector('.fb-col__count')?.textContent).toBe('0')
    })
})

describe('a card', () => {
    it('shows what there is to know about a report', async () => {
        await draw()
        const five = card(5)

        expect(five.getAttribute('role')).toBe('button')
        expect(five.tabIndex).toBe(0)
        expect(five.getAttribute('draggable')).toBe('true')
        expect(five.getAttribute('aria-keyshortcuts')).toBe('Alt+ArrowUp Alt+ArrowDown')
        expect(texts('.fb-card__chips > *', five)).toEqual(['Urgent', 'Bug', 'Reply ready'])
        expect(five.querySelector('.fb-card__prio')?.className).toBe('fb-badge fb-badge--danger fb-card__prio')
        expect(icon(five.querySelector('.fb-card__type'))).toBe('exclamation-triangle')
        expect(five.querySelector('.fb-card__title')?.textContent).toBe('Checkout adds the delivery fee twice')
        expect(five.querySelector('.fb-card__title')?.getAttribute('dir')).toBe('auto')
        expect(texts('.fb-card__foot .fb-sr-only', five)).toEqual([
            ...['Overdue: ', '2 of 4 done', 'Comments: 4', 'Attachments: 6', 'Internal notes: 2'],
            ...['Reporter: Lena Hart', 'Assignee: Dana Reed', 'Members: عمر الزهراني'],
        ])
        expect(texts('.fb-card__stat [aria-hidden]:not(svg)', five)).toEqual(['2/4', '4', '6', '2'])
        expect(texts('.fb-card__people .fb-avatar', five)).toEqual(['L', 'D', 'ع'])
    })

    it('leaves out what a report does not have', async () => {
        await draw()
        const nine = card(9)

        expect(texts('.fb-card__chips > *', nine)).toEqual(['High', 'Other'])
        expect(texts('.fb-card__foot > *', nine)).toEqual(['#9', ''])
        expect(nine.querySelector('.fb-card__cover')).toBeNull()
    })

    it.each([
        ['low', 'gray', 'Low'],
        ['medium', 'info', 'Medium'],
        ['high', 'warning', 'High'],
        ['urgent', 'danger', 'Urgent'],
    ] as const)('colours the priority %s', async (priority, color, name) => {
        server.on('GET board', boardWith(() => ({ priority })))
        await draw()

        expect(card(1).querySelector('.fb-card__prio')?.outerHTML).toBe(`<span class="fb-badge fb-badge--${color} fb-card__prio">${name}</span>`)
    })

    it('shows what the reporter answered', async () => {
        await draw()

        expect(within(card(3)).getByText('Confirmed by the reporter').className).toBe('fb-badge fb-badge--success fb-card__prio')
        expect(within(card(4)).getByText('Not fixed yet').className).toBe('fb-badge fb-badge--warning fb-card__prio')
    })

    it('marks a new report, and else the comments nobody has read', async () => {
        await draw()

        expect(texts('.fb-card__news--new > *', card(10))).toEqual(['New', 'New report'])
        expect(card(8).querySelector('.fb-card__news')?.className).toBe('fb-card__news')
        expect(icon(card(8).querySelector('.fb-card__news'))).toBe('bell')
        expect(texts('.fb-card__news span', card(8))).toEqual(['1', 'New comments: 1'])
        expect(card(7).querySelector('.fb-card__news')).toBeNull()
    })

    it.each([
        [99, '99'],
        [100, '99+'],
        [1240, '99+'],
    ])('shows %i unread comments as %s, and says the number', async (unread, shown) => {
        server.on('GET board', boardWith(() => ({ news: { new: false, unread } })))
        await draw()

        expect(texts('.fb-card__news span', card(1))).toEqual([shown, `New comments: ${unread}`])
    })

    it('has no marks where the server keeps none', async () => {
        server.on('GET board', boardWith(() => ({ news: null })))
        await draw()

        expect(document.querySelector('.fb-card__news')).toBeNull()
    })

    it('shows the cover, and nothing in its place when it does not load', async () => {
        await draw()
        const cover = card(5).querySelector<HTMLImageElement>('.fb-card__cover') as HTMLImageElement
        expect(cover.getAttribute('src')).toBe('https://app.test/feedback-board/attachments/1')
        expect([cover.alt, cover.getAttribute('loading'), cover.getAttribute('decoding'), cover.getAttribute('draggable')]).toEqual(['', 'lazy', 'async', 'false'])

        fireEvent.error(cover)
        expect(card(5).querySelector('img')).toBeNull()
        expect(card(7).querySelector('img')).not.toBeNull()
    })

    it('writes a title as text', async () => {
        await draw()

        expect(within(card(8)).getByText(`"Save" does nothing <script>alert('x')</script>`)).toBeTruthy()
        expect(document.querySelector('.fb-kanban script')).toBeNull()
    })
})

describe('the filter', () => {
    const filters = () => screen.getByRole('group', { name: 'Filter by type' })
    const pressed = () => texts('[aria-pressed="true"]', filters())

    it('counts every report, whatever is shown', async () => {
        await draw()

        expect(texts('.fb-filter', filters())).toEqual(['All 10', 'Bug 4', 'Feature request 2', 'Question 2', 'Other 2'])
        expect(Array.from(filters().children).map(icon)).toEqual([undefined, 'exclamation-triangle', 'light-bulb', 'question-mark-circle', 'ellipsis-horizontal-circle'])
        expect(pressed()).toEqual(['All 10'])
    })

    it('shows one type and keeps it in the address', async () => {
        visit('/feedback-board/kanban?tenant=5&signature=a%2Fb')
        await draw()
        await userEvent.click(button('Bug 4'))

        expect(columns()).toEqual({ in_review: [4], in_progress: [5], resolved: [8, 3] })
        expect(column('in_review').querySelector('.fb-col__count')?.textContent).toBe('1')
        expect(pressed()).toEqual(['Bug 4'])
        expect(button('Bug 4').className).toBe('fb-filter fb-tint')
        expect(texts('.fb-filter', filters())).toEqual(['All 10', 'Bug 4', 'Feature request 2', 'Question 2', 'Other 2'])
        expect(window.location.search).toBe('?tenant=5&signature=a%2Fb&type=bug')
        expect(window.history.state).toEqual({ page: 'kept' })

        await userEvent.click(button('All 10'))
        expect(window.location.search).toBe('?tenant=5&signature=a%2Fb')
        expect(columns()['new']).toEqual([10, 9])
        expect(server.asked).toEqual(['GET board'])
    })

    it('starts with the type in the address, and ignores one that does not exist', async () => {
        visit('/feedback-board/kanban?type=feature')
        const { unmount } = await draw()
        expect(columns()).toEqual({ in_review: [7], declined: [2] })
        unmount()

        visit('/feedback-board/kanban?type=toString')
        await draw()
        expect(pressed()).toEqual(['All 10'])
        expect(columns()['closed']).toEqual([1])
    })
})

describe('the numbers', () => {
    const lines = () => Array.from(document.querySelectorAll('.fb-numbers li')).map((line) => [line.textContent, line.getAttribute('title')])

    it('shows the last 30 days, each with what it means', async () => {
        await draw()

        expect(screen.getByRole('region', { name: 'Last 30 days' }).className).toBe('fb-numbers')
        const { median_hint, resolved_agent_hint, confirmed_hint, not_yet_hint } = boardConfig().strings['numbers'] as Record<string, string>
        expect(lines()).toEqual([
            [`Median time to resolve: \u20681 day 11 hours\u2069 ${median_hint}`, median_hint],
            [`Resolved: 2 (by an agent: 1) ${resolved_agent_hint}`, resolved_agent_hint],
            [`Confirmed: 1 ${confirmed_hint}`, confirmed_hint],
            [`Not yet: 1 ${not_yet_hint}`, not_yet_hint],
        ])
    })

    it('says nothing about agents where they are off, and has a dash for no median', async () => {
        server.on('GET board', boardWith(() => ({}), { median: null, resolved: 0, by_agent: null }))
        await draw()

        const [median, resolved] = lines()
        expect(median?.[0]).toMatch(/^Median time to resolve: — Half/)
        expect(resolved?.[0]).toBe('Resolved: 0 Reports resolved in this period that are still resolved or closed.')
    })
})

describe('the page around it', () => {
    it('draws only the board', async () => {
        const { container } = await draw()

        expect(container.querySelector('h1')).toBeNull()
        expect(container.firstElementChild?.className).toBe('fb-kanban')
        expect(container.firstElementChild?.getAttribute('data-fb-theme')).toBe('class')
    })

    it('adds the bar, the wrapper and the heading when it stands alone', async () => {
        const { container } = await draw(boardConfig(), { standalone: true })

        const main = screen.getByRole('main')
        expect(container.firstElementChild?.className).toBe('fb-standalone')
        expect(container.querySelector('.fb-appbar')?.className).toBe('fb-appbar fb-appbar--wide')
        expect(main.className).toBe('fb-standalone__main fb-standalone__main--wide')
        expect(within(main).getByRole('heading', { level: 1 }).textContent).toBe('Feedback board')
        expect(main.querySelector('.fb-head__sub')?.textContent).toBe('Drag a card between columns to change its status; click it to open.')
        expect(main.lastElementChild?.className).toBe('fb-kanban')
        expect(main.lastElementChild?.getAttribute('data-fb-theme')).toBe('class')
        expect(columns()['closed']).toEqual([1])
    })

    it('waits for its stylesheet on a page of its own', async () => {
        const { container } = render(<Board config={boardConfig()} />)
        expect(container.innerHTML).toBe('')

        fireEvent.load(stylesheetLink())
        await settle()
        expect(container.firstElementChild?.className).toBe('fb-scope fb-kanban')
        expect(columns()['closed']).toEqual([1])
    })

    it('reads right to left where the language does', async () => {
        const { container } = await draw(arabicConfig({ 'status.new': 'جديد', 'kanban.reporter': 'المُبلِّغ: :name' }))

        expect(container.firstElementChild?.getAttribute('dir')).toBe('rtl')
        expect(column('new').querySelector('h3')?.textContent).toBe('جديد')
        expect(within(card(7)).getByText('المُبلِّغ: يارا الحربي')).toBeTruthy()
    })
})

describe('loading', () => {
    it('asks once for the board, with everything the page signed, in Strict Mode too', async () => {
        await draw(boardConfig(), { strict: true })

        expect(server.addresses).toEqual(['https://app.test/feedback-board/api/v1/board?guard=web&locale=en&user=USER&signature=SIGNATURE'])
        expect(columns()['closed']).toEqual([1])
    })

    it('says when the board cannot load, and tries again', async () => {
        server.on('GET board', 'lost', ok(recorded.board))
        await draw(boardConfig(), { standalone: true })
        expect(alerts()).toEqual(['This could not be loaded.Try again'])
        expect(document.querySelector('.fb-col')).toBeNull()

        await userEvent.click(button('Try again'))
        expect(document.activeElement).toBe(screen.getByRole('heading', { level: 1 }))
        await settle()
        expect(alerts()).toEqual([])
        expect(columns()['closed']).toEqual([1])
    })

    it('shows a report that was just sent from the same page', async () => {
        server.on('GET board', boardWith(() => ({ status: 'new' })), ok(recorded.board))
        await draw()
        expect(columns()['closed']).toBeUndefined()

        act(() => void document.dispatchEvent(new CustomEvent('feedback-board:sent', { detail: { id: 1 } })))
        await settle()
        expect(columns()['closed']).toEqual([1])
    })

    it('keeps the cards when it cannot be read again, and says so', async () => {
        server.on('GET board', ok(recorded.board), 'lost', ok(recorded.board))
        await draw()
        act(() => void document.dispatchEvent(new CustomEvent('feedback-board:sent', { detail: { id: 1 } })))
        await settle()
        expect(alerts()).toEqual(['This could not be loaded.Try again'])
        expect(columns()['closed']).toEqual([1])

        await userEvent.click(button('Try again'))
        await settle()
        expect(alerts()).toEqual([])
    })

    it('leaves the form alone that was opened while a report was on its way', async () => {
        server.hold('GET board/reports/5')
        render(<ReportButton config={formConfig()} />)
        fireEvent.load(stylesheetLink())
        await draw()
        fireEvent.click(card(5))
        await userEvent.click(launcher())
        const title = screen.getByRole<HTMLInputElement>('textbox', { name: 'Title' })
        await userEvent.type(title, 'Save does')

        await server.give('GET board/reports/5')
        await userEvent.keyboard(' nothing')
        expect(title.value).toBe('Save does nothing')
        expect(screen.getAllByRole('dialog')).toHaveLength(1)

        await userEvent.keyboard('{Escape}')
        const report = screen.getByRole('dialog', { name: /Checkout adds the delivery fee twice/ })
        expect(report.contains(document.activeElement)).toBe(true)
    })

    it('says when the session has ended', async () => {
        server.on('GET board', { status: 401, body: { message: 'Unauthenticated.' } })
        await draw()

        expect(alerts()[0]).toContain('Your session has expired. Reload the page and try again.')
    })

    it('starts again for another person', async () => {
        const { rerender } = render(<Board config={boardConfig()} />)
        fireEvent.load(stylesheetLink())
        await settle()
        rerender(<Board config={boardConfig()} />)
        await settle()
        expect(server.asked).toEqual(['GET board'])

        rerender(<Board config={boardConfig({ api: { ...boardConfig().api, query: 'user=OTHER' } })} />)
        expect(columns()).toEqual({})
        await settle()
        expect(server.addresses[1]).toBe('https://app.test/feedback-board/api/v1/board?user=OTHER')
    })
})
