import { act, cleanup, createEvent, fireEvent, screen, within } from '@testing-library/react'
import type { UserEvent } from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { ReporterReport, ReportRow } from '../../../../ui/core/contract'
import created from '../../../contract/report-created.json'
import { data, drawReports, fakeScrolling, FakeServer, loseFocus, refusal, REPORTS, rowNames, ROWS, settle } from './helpers'

let server: FakeServer

const NEW_ROW: ReportRow = { id: 11, type: 'bug', title: 'The map stays grey', status: 'new', activity_at: '2026-06-15T12:00:00+00:00', replies: 0, unread: 0 }
const NEW_REPORT: ReporterReport = { ...REPORTS.waiting, ...NEW_ROW, created_at: '2026-06-15T12:00:00+00:00' }

beforeEach(() => {
    window.history.replaceState(null, '', '/reports')
    server = new FakeServer()
    server.on('POST reports', data(created.data, 201))
    server.on('GET reports/11', data(NEW_REPORT))
    fakeScrolling()
})

afterEach(() => {
    cleanup()
    vi.unstubAllGlobals()
})

const newReport = () => within(document.querySelector('.fb-head') as HTMLElement).getByRole('button', { name: 'New report' })

async function sendReport(user: UserEvent): Promise<void> {
    await user.click(newReport())
    await user.type(screen.getByRole('textbox', { name: 'Title' }), 'The map stays grey')
    server.on('GET reports', data([NEW_ROW, ...ROWS]))
    await user.click(screen.getByRole('button', { name: 'Send report' }))
    await settle()
}

describe('"New report"', () => {
    it('is not there for someone who may only follow earlier reports', async () => {
        await drawReports({ config: { form: null } })

        expect(screen.queryByRole('button', { name: 'New report' })).toBeNull()
        expect(rowNames()).toHaveLength(7)
    })

    it('opens the form about this page, and gets the focus back', async () => {
        const user = await drawReports()

        expect(newReport().className).toBe('fb-btn fb-btn--primary')

        await user.click(newReport())

        expect(screen.getByRole('dialog', { name: 'Report an issue' }).parentElement?.className).toBe('fb-slide-over')
        expect(document.querySelector('.fb-context-note__url')?.textContent).toBe(window.location.href)

        await user.keyboard('{Escape}')

        expect(screen.queryByRole('dialog')).toBeNull()
        expect(document.activeElement).toBe(newReport())
    })
})

describe('a report sent from this page', () => {
    it('leaves the focus on the button when it was not saved', async () => {
        const user = await drawReports()
        const release = server.hold('POST reports')
        await sendReport(user)
        loseFocus()
        await release(refusal(500))

        expect(screen.getByRole('alert')).not.toBeNull()
        expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Send report' }))
    })

    it('is in the list while the thanks are still open', async () => {
        const user = await drawReports()
        await sendReport(user)

        expect(server.routes()).toEqual(['GET reports', 'POST reports', 'GET reports'])
        expect(screen.getByRole('status').textContent).toContain('#11')
        expect(rowNames()[0]).toBe('The map stays grey')
        expect(screen.getByRole('button', { name: 'All 8' })).not.toBeNull()
    })

    it('opens here with "Follow the report", and gives the focus back to "New report"', async () => {
        const user = await drawReports()
        await sendReport(user)
        const link = screen.getByRole('link', { name: 'Follow the report' })
        const click = createEvent.click(link)
        fireEvent(link, click)
        await settle()

        expect(click.defaultPrevented).toBe(true)
        expect(screen.getAllByRole('dialog')).toHaveLength(1)
        expect(screen.getByRole('dialog', { name: 'The map stays grey' })).not.toBeNull()
        expect(window.location.search).toBe('?report=11')
        expect(server.count('GET reports/11')).toBe(1)

        await user.click(screen.getByRole('button', { name: 'Close' }))
        await settle()

        expect(document.activeElement).toBe(newReport())

        await user.click(newReport())

        expect(screen.getByRole<HTMLInputElement>('textbox', { name: 'Title' }).value).toBe('')
    })

    it('joins the list too when the button of the page sent it', async () => {
        await drawReports()
        server.on('GET reports', data([NEW_ROW, ...ROWS]))
        act(() => void document.dispatchEvent(new CustomEvent('feedback-board:sent', { detail: { id: 11 } })))
        await settle()

        expect(rowNames()[0]).toBe('The map stays grey')

        cleanup()
        document.dispatchEvent(new CustomEvent('feedback-board:sent', { detail: { id: 12 } }))
        await settle()

        expect(server.count('GET reports')).toBe(2)
    })

    it('stays readable when the list cannot be loaded after it', async () => {
        server.on('GET reports', data([]))
        const user = await drawReports()
        await user.click(newReport())
        await user.type(screen.getByRole('textbox', { name: 'Title' }), 'The map stays grey')
        server.on('GET reports', refusal(500))
        await user.click(screen.getByRole('button', { name: 'Send report' }))
        await settle()

        expect(screen.getByRole('status').textContent).toContain('#11')
        expect(screen.getByRole('alert').textContent).toContain('This could not be loaded.')
        expect(screen.queryByText("You haven't sent any reports yet.")).toBeNull()
    })
})
