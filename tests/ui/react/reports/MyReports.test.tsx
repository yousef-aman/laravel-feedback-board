import { cleanup, fireEvent, render, screen, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { MyReports } from '../../../../ui/react/reports/MyReports'
import { reportsScreenConfig, stylesheetLink } from '../helpers'
import { data, drawReports, FakeServer, refusal, row, rowNames, ROWS, settle } from './helpers'

let server: FakeServer

beforeEach(() => {
    window.history.replaceState(null, '', '/reports')
    server = new FakeServer()
})

afterEach(() => {
    cleanup()
    vi.unstubAllGlobals()
    document.head.innerHTML = ''
})

const filters = () => within(screen.getByRole('group', { name: 'Filter reports' })).getAllByRole('button')
const texts = (elements: Iterable<Element>) => Array.from(elements, (element) => element.textContent)

describe('the list', () => {
    it('asks once, with the query of the page', async () => {
        await drawReports()

        expect(server.routes()).toEqual(['GET reports'])
        expect(server.asked[0]?.url.search).toBe('?guard=client&locale=en&user=USER&signature=SIGNATURE')
    })

    it('has a heading, the filter and a row per report, in the order of the server', async () => {
        await drawReports()

        expect(screen.getByRole('heading', { level: 1 }).textContent).toBe('My reports')
        expect(document.querySelector('.fb-head__sub')?.textContent).toBe("Follow your reports and the support team's replies")
        expect(texts(document.querySelectorAll('.fb-rows__head > span'))).toEqual(['Report', 'Status', 'Last update', 'Replies'])
        expect(document.querySelector('.fb-rows__head')?.getAttribute('aria-hidden')).toBe('true')
        expect(rowNames()).toEqual(ROWS.map(({ title }) => title))
    })

    it('shows the type, number, status, last update and replies of a report, and that a reply is new', async () => {
        await drawReports()
        const first = row('Checkout adds the delivery fee twice')
        const second = row('How do I add a second address')

        expect(first.querySelector('.fb-type-icon--bug')).not.toBeNull()
        expect(first.querySelector('.fb-row__ref')?.textContent).toBe('#5 · Bug')
        expect(first.querySelector('.fb-row__ref')?.childNodes).toHaveLength(1)
        expect(first.querySelector('.fb-badge--warning')?.textContent).toBe('In progress')
        expect(first.querySelector('time')?.textContent).toBe('1 hour ago')
        expect(first.querySelector('time')?.dateTime).toBe('2026-06-15T11:00:00+00:00')
        expect(first.querySelector('.fb-row__replies--new .fb-row__count')?.textContent).toBe('4')
        expect(within(first).getByText('New reply').className).toBe('fb-sr-only')
        expect(second.querySelector('.fb-row__count')?.textContent).toBe('0')
        expect(second.querySelector('.fb-row__replies--new, .fb-unread')).toBeNull()
        expect(within(second).queryByText('New reply')).toBeNull()
    })

    it('keeps the columns of a report without a time in place', async () => {
        server.on('GET reports', data([{ ...ROWS[0], activity_at: null }]))
        await drawReports()

        expect(texts(row('Checkout').children)[2]).toBe('')
        expect(row('Checkout').children).toHaveLength(4)
    })

    it('says nothing about the reports while they load', async () => {
        const release = server.hold('GET reports')
        await drawReports()

        expect(texts(filters())).toEqual(['All', 'Open', 'Done'])
        expect(document.querySelector('.fb-empty')).toBeNull()

        await release()

        expect(texts(filters())).toEqual(['All 7', 'Open 3', 'Done 4'])
    })
})

describe('the filter', () => {
    it('shows all, open or done reports, and asks the server for nothing', async () => {
        const user = await drawReports()

        expect(filters().map((button) => button.getAttribute('aria-pressed'))).toEqual(['true', 'false', 'false'])

        await user.click(screen.getByRole('button', { name: 'Open 3' }))

        expect(filters().map((button) => button.getAttribute('aria-pressed'))).toEqual(['false', 'true', 'false'])
        expect(filters().map((button) => button.className)).toEqual(['fb-segmented__btn', 'fb-segmented__btn fb-tint', 'fb-segmented__btn'])
        expect(rowNames()).toEqual(['Checkout adds the delivery fee twice', 'How do I add a second address?', 'Reset e-mail never arrives'])

        await user.click(screen.getByRole('button', { name: 'Done 4' }))

        expect(rowNames()).toHaveLength(4)
        expect(rowNames()).toContain('The footer still says 2025')
        expect(server.routes()).toEqual(['GET reports'])
    })

    it.each([
        ['All', "You haven't sent any reports yet."],
        ['Open', 'No open reports.'],
        ['Done', 'No finished reports yet.'],
    ])('says that there is nothing under %s', async (name, text) => {
        server.on('GET reports', data([]))
        const user = await drawReports()
        await user.click(screen.getByRole('button', { name: `${name} 0` }))

        expect(document.querySelector('.fb-empty')?.textContent).toBe(text)
    })
})

describe('a list that does not load', () => {
    it('says so and loads when asked again', async () => {
        server.on('GET reports', refusal(500))
        const user = await drawReports()

        expect(screen.getByRole('alert').textContent).toContain('This could not be loaded.')
        expect(screen.queryByText("You haven't sent any reports yet.")).toBeNull()

        server.on('GET reports', data(ROWS))
        await user.click(screen.getByRole('button', { name: 'Try again' }))
        await settle()

        expect(document.activeElement).toBe(screen.getByRole('heading', { level: 1 }))
        expect(screen.queryByRole('alert')).toBeNull()
        expect(rowNames()).toHaveLength(7)
    })

    it.each([401, 419])('says that the session ended (%i)', async (status) => {
        server.on('GET reports', refusal(status))
        await drawReports()

        expect(screen.getByRole('alert').textContent).toContain('Your session has expired. Reload the page and try again.')
    })
})

describe('the frame', () => {
    it('is the part of a page', async () => {
        await drawReports()

        expect(document.querySelector('.fb-reports')?.getAttribute('data-fb-theme')).toBe('class')
        expect(screen.queryByRole('main')).toBeNull()
        expect(document.querySelector('.fb-appbar')).toBeNull()
    })

    it('is a whole page with the app bar when it stands alone', async () => {
        await drawReports({ standalone: true })
        const main = screen.getByRole('main')

        expect(main.className).toBe('fb-standalone__main')
        expect(main.parentElement?.className).toBe('fb-standalone')
        expect(main.firstElementChild?.className).toBe('fb-reports')
        expect(main.firstElementChild?.getAttribute('data-fb-theme')).toBe('class')
        expect(within(main).getByRole('heading', { level: 1 }).textContent).toBe('My reports')
        expect(screen.getByRole('link', { name: 'Back to the app' }).getAttribute('href')).toBe('https://app.test')
    })

    it('leaves out its heading on a page that has one, and keeps the button for a new report', async () => {
        await drawReports({ heading: false })

        expect(screen.queryByRole('heading')).toBeNull()
        expect(document.querySelector('.fb-head__sub')?.textContent).toBe("Follow your reports and the support team's replies")
        expect(screen.getByRole('button', { name: 'New report' })).toBeTruthy()
    })

    it('waits for the stylesheet in a page of React', async () => {
        render(<MyReports config={reportsScreenConfig()} />)

        expect(document.querySelector('.fb-reports')).toBeNull()

        fireEvent.load(stylesheetLink())
        await settle()

        expect(document.querySelector('.fb-scope.fb-reports')?.getAttribute('dir')).toBe('ltr')
        expect(rowNames()).toHaveLength(7)
    })

    it('stays as it is when the page gives it the same configuration anew', async () => {
        const { rerender } = render(<MyReports config={reportsScreenConfig()} />)
        fireEvent.load(stylesheetLink())
        await settle()
        fireEvent.click(row('Checkout'))
        await settle()
        const reply = screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Your reply' })
        fireEvent.change(reply, { target: { value: 'Half a sentence' } })
        rerender(<MyReports config={structuredClone(reportsScreenConfig())} />)
        await settle()

        expect(screen.getByRole('textbox', { name: 'Your reply' })).toBe(reply)
        expect(reply.value).toBe('Half a sentence')
        expect(server.routes()).toEqual(['GET reports', 'GET reports/5'])
    })

    it('loads the list of another user when the page is theirs now', async () => {
        const config = reportsScreenConfig()
        const { rerender } = render(<MyReports config={config} />)
        fireEvent.load(stylesheetLink())
        await settle()
        const release = server.hold('GET reports')
        rerender(<MyReports config={{ ...config, api: { ...config.api, query: 'user=OTHER' } }} />)
        await settle()

        expect(rowNames()).toEqual([])
        expect(server.asked.map(({ url }) => url.searchParams.get('user'))).toEqual(['USER', 'OTHER'])

        await release()

        expect(rowNames()).toHaveLength(7)
    })
})
