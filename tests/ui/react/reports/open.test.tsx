import { act, cleanup, fireEvent, screen, waitFor, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { data, drawReports, fakeScrolling, FakeServer, refusal, REPORTS, row, rowNames, ROWS, settle } from './helpers'

let server: FakeServer

beforeEach(() => {
    window.history.replaceState({ page: 'reports' }, '', '/reports?tab=mine')
    server = new FakeServer()
    fakeScrolling()
})

afterEach(() => {
    cleanup()
    vi.unstubAllGlobals()
})

const CHECKOUT = 'Checkout adds the delivery fee twice'
const ADDRESS = 'How do I add a second address?'
const drawer = () => screen.queryByRole('dialog')
const title = () => drawer()?.querySelector('h2')?.textContent
const body = () => drawer()?.querySelector('.fb-sheet__body')?.textContent ?? ''
const close = () => screen.getByRole('button', { name: 'Close' })

describe('opening a report', () => {
    it('opens it from the list, asks for it once and keeps it in the address', async () => {
        const user = await drawReports()
        await user.click(row(CHECKOUT))
        await settle()

        expect(screen.getByRole('dialog', { name: CHECKOUT }).getAttribute('aria-modal')).toBe('true')
        expect(drawer()?.parentElement?.className).toBe('fb-slide-over fb-slide-over--wide')
        expect(body()).toContain('Two lines say delivery.')
        expect(window.location.search).toBe('?tab=mine&report=5')
        expect(window.history.state).toEqual({ page: 'reports' })
        expect(server.count('GET reports/5')).toBe(1)
    })

    it('shows what the list knows while it loads, with the focus inside', async () => {
        const user = await drawReports()
        const release = server.hold('GET reports/5')
        await user.click(row(CHECKOUT))
        const button = close()

        expect(title()).toBe(CHECKOUT)
        expect(drawer()?.querySelector('.fb-slide-over__sub')?.textContent).toBe('#5 · BugIn progress')
        expect(drawer()?.querySelector('.fb-slide-over__sub > span')?.childNodes).toHaveLength(1)
        expect(document.activeElement).toBe(button)
        expect(screen.queryByRole('textbox')).toBeNull()

        await release()

        expect(body()).toContain('Two lines say delivery.')
        expect(close()).toBe(button)
        expect(document.activeElement).toBe(button)
    })

    it.each([
        ['the close button', () => fireEvent.click(close())],
        ['Escape', () => fireEvent.keyDown(document, { key: 'Escape' })],
        ['the backdrop', () => fireEvent.click(document.querySelector('.fb-slide-over__backdrop') as Element)],
    ])('closes with %s, cleans the address and gives the focus back to the row', async (_name, press) => {
        const user = await drawReports()
        await user.click(row(CHECKOUT))
        await settle()
        press()
        await settle()

        expect(drawer()).toBeNull()
        expect(window.location.search).toBe('?tab=mine')
        expect(document.activeElement).toBe(row(CHECKOUT))
    })

    it('opens the report in the address, and gives the focus to the heading after it', async () => {
        window.history.replaceState(null, '', '/reports?report=5')
        await drawReports()

        expect(title()).toBe(CHECKOUT)
        expect(body()).toContain('Two lines say delivery.')
        expect(document.activeElement).toBe(close())
        expect(server.routes().sort()).toEqual(['GET reports', 'GET reports/5'])

        fireEvent.click(close())
        await settle()

        expect(window.location.search).toBe('')
        expect(document.activeElement).toBe(screen.getByRole('heading', { level: 1 }))
    })

    it('opens nothing for an address without a number', async () => {
        window.history.replaceState(null, '', '/reports?report=latest')
        await drawReports()

        expect(drawer()).toBeNull()
        expect(server.routes()).toEqual(['GET reports'])
    })

    it('asks once per opening in Strict Mode', async () => {
        window.history.replaceState(null, '', '/reports?report=5')
        const user = await drawReports({ strict: true })

        expect(server.routes().sort()).toEqual(['GET reports', 'GET reports/5'])

        await user.click(close())
        await settle()
        await user.click(row(ADDRESS))
        await settle()

        expect(server.count('GET reports/10')).toBe(1)

        await user.click(close())
        await settle()
        await user.click(row(CHECKOUT))
        await settle()

        expect(server.count('GET reports/5')).toBe(2)
    })
})

describe('the row of an open report', () => {
    it('loses its unread mark and stays without it', async () => {
        const user = await drawReports()

        expect(within(row(CHECKOUT)).queryByText('New reply')).not.toBeNull()

        await user.click(row(CHECKOUT))
        await settle()

        expect(within(row(CHECKOUT)).queryByText('New reply')).toBeNull()

        const release = server.hold('GET reports')
        await user.click(close())

        expect(within(row(CHECKOUT)).queryByText('New reply')).toBeNull()

        await release(data(ROWS.map((one) => ({ ...one, unread: 0 }))))

        expect(within(row(CHECKOUT)).queryByText('New reply')).toBeNull()
    })

    it('loses it too when the list arrives after the report', async () => {
        window.history.replaceState(null, '', '/reports?report=5')
        const release = server.hold('GET reports')
        await drawReports()

        expect(title()).toBe(CHECKOUT)

        await release()

        expect(document.querySelectorAll('.fb-unread')).toHaveLength(1)
    })

    it('shows what the report says now, and the list is loaded again after it', async () => {
        const user = await drawReports()
        const { comments } = REPORTS.waiting
        server.on('GET reports/10', data({ ...REPORTS.waiting, status: 'in_review', comments: [...comments, { ...REPORTS.conversation.comments[2], id: 40 }] }))
        await user.click(row(ADDRESS))
        await settle()
        const second = document.querySelectorAll('.fb-row')[1]

        expect(second?.querySelector('.fb-badge')?.textContent).toBe('In review')
        expect(second?.querySelector('.fb-row__count')?.textContent).toBe('1')

        server.on('GET reports', data([ROWS[1], ROWS[0]]))
        await user.click(close())
        await settle()

        expect(rowNames()).toEqual([ADDRESS, CHECKOUT])
        expect(server.count('GET reports')).toBe(2)
    })
})

describe('the way back and forward', () => {
    const go = (delta: 1 | -1) =>
        act(async () => {
            const arrived = new Promise((resolve) => window.addEventListener('popstate', resolve, { once: true }))
            window.history.go(delta)
            await arrived
        })

    it('follows the address', async () => {
        await drawReports()
        window.history.pushState(null, '', '/reports?report=10')
        await go(-1)

        expect(drawer()).toBeNull()

        await go(1)
        await settle()

        expect(title()).toBe(ADDRESS)
        expect(body()).toContain('No description.')

        await go(-1)

        expect(drawer()).toBeNull()
        expect(window.location.search).toBe('?tab=mine')
    })

    it('leaves behind what was said about another report', async () => {
        window.history.replaceState(null, '', '/reports?report=77')
        await drawReports()

        expect(screen.getByRole('alert')).toBeTruthy()

        window.history.pushState(null, '', '/reports?report=10')
        window.history.pushState(null, '', '/reports')
        await go(-1)
        await settle()

        expect(title()).toBe(ADDRESS)
        expect(screen.queryByRole('alert')).toBeNull()
    })

    it('gives the focus to the heading, not to a row that was pressed before', async () => {
        const user = await drawReports()
        await user.click(row(CHECKOUT))
        await settle()
        await user.click(close())
        window.history.pushState(null, '', '/reports?report=10')
        window.history.pushState(null, '', '/reports')
        await go(-1)
        await settle()
        await user.click(close())

        expect(document.activeElement).toBe(screen.getByRole('heading', { level: 1 }))
    })

    it('is not listened to any more when the screen is gone', async () => {
        const remove = vi.spyOn(window, 'removeEventListener')
        await drawReports()
        cleanup()

        expect(remove).toHaveBeenCalledWith('popstate', expect.any(Function))

        remove.mockRestore()
    })

    it('takes an enlarged picture along with its report', async () => {
        await drawReports()
        window.history.pushState(null, '', '/reports?report=5')
        window.history.pushState(null, '', '/reports?report=10')
        await go(-1)
        await settle()
        fireEvent.click(screen.getByRole('button', { name: 'Enlarge pick-up.jpg' }))

        expect(screen.getByRole('dialog', { name: 'Image preview' })).not.toBeNull()

        await go(-1)

        expect(screen.queryAllByRole('dialog')).toEqual([])
        expect(document.activeElement).toBe(screen.getByRole('heading', { level: 1 }))
    })

    it('goes from one report to another without a mix of both', async () => {
        await drawReports()
        window.history.pushState(null, '', '/reports?report=5')
        window.history.pushState(null, '', '/reports?report=10')
        await go(-1)
        await settle()

        expect(title()).toBe(CHECKOUT)

        const release = server.hold('GET reports/10')
        await go(1)

        expect(title()).toBe(ADDRESS)
        expect(body()).toBe('')

        await release()

        expect(body()).toContain('No description.')
        expect(body()).not.toContain('Two lines say delivery.')
        expect(server.count('GET reports/5')).toBe(1)
    })
})

describe('a second report opened while the first one loads', () => {
    it('shows the second one, whichever answer comes last', async () => {
        const user = await drawReports()
        const first = server.hold('GET reports/5')
        const second = server.hold('GET reports/10')
        await user.click(row(CHECKOUT))
        await user.click(close())
        await user.click(row(ADDRESS))
        await second()

        expect(title()).toBe(ADDRESS)

        await first()

        expect(title()).toBe(ADDRESS)
        expect(body()).not.toContain('Two lines say delivery.')
    })
})

describe('a report that cannot be opened', () => {
    it.each([403, 404])('closes, says so on the page and cleans the address (%i)', async (status) => {
        const user = await drawReports()
        server.on('GET reports/5', refusal(status))
        server.on('GET reports', data(ROWS.slice(1)))
        await user.click(row(CHECKOUT))
        await settle()

        expect(drawer()).toBeNull()
        expect(screen.getByRole('alert').textContent).toBe('This could not be loaded.')
        expect(vi.mocked(Element.prototype.scrollIntoView).mock.contexts).toEqual([screen.getByRole('alert')])
        expect(window.location.search).toBe('?tab=mine')
        expect(rowNames()).not.toContain(CHECKOUT)

        await user.click(row(ADDRESS))
        await settle()

        expect(screen.queryByRole('alert')).toBeNull()
    })

    it('never opens from the address', async () => {
        window.history.replaceState(null, '', '/reports?report=77')
        await drawReports()

        expect(drawer()).toBeNull()
        expect(screen.getByRole('alert').textContent).toBe('This could not be loaded.')
        expect(window.location.search).toBe('')
        expect(rowNames()).toHaveLength(7)
    })

    it('says so for a report that is not in the list either, whatever went wrong', async () => {
        window.history.replaceState(null, '', '/reports?report=77')
        server.on('GET reports/77', refusal(500))
        await drawReports()

        expect(drawer()).toBeNull()
        expect(screen.getByRole('alert').textContent).toBe('This could not be loaded.')
        expect(window.location.search).toBe('')
    })

    it.each([
        [500, 'This could not be loaded.'],
        [401, 'Your session has expired. Reload the page and try again.'],
    ])('stays open and tries again after a failure that may pass (%i)', async (status, text) => {
        const user = await drawReports()
        server.on('GET reports/5', refusal(status))
        await user.click(row(CHECKOUT))
        await settle()

        expect(title()).toBe(CHECKOUT)
        expect(within(drawer() as HTMLElement).getByRole('alert').textContent).toContain(text)

        server.on('GET reports/5', data(REPORTS.conversation))
        await user.click(screen.getByRole('button', { name: 'Try again' }))
        await waitFor(() => expect(body()).toContain('Two lines say delivery.'))

        expect(screen.queryByRole('alert')).toBeNull()
        expect(document.activeElement).toBe(close())
        expect(window.location.search).toBe('?tab=mine&report=5')
    })

    it('opens a report of the address once the list loads after all', async () => {
        window.history.replaceState(null, '', '/reports?report=5')
        server.on('GET reports', refusal(500))
        server.on('GET reports/5', refusal(500))
        const user = await drawReports()

        expect(drawer()).toBeNull()
        expect(window.location.search).toBe('?report=5')

        server.on('GET reports', data(ROWS))
        server.on('GET reports/5', data(REPORTS.conversation))
        await user.click(screen.getByRole('button', { name: 'Try again' }))
        await settle()
        await user.click(within(drawer() as HTMLElement).getByRole('button', { name: 'Try again' }))
        await settle()

        expect(body()).toContain('Two lines say delivery.')
    })
})
