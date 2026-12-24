import { act, cleanup, screen } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { showPage } from '../../core/fakes'
import { data, drawReports, fakeScrolling, FakeServer, refusal, REPORTS, row, rowNames, ROWS, settle } from './helpers'

let server: FakeServer

beforeEach(() => {
    window.history.replaceState(null, '', '/reports')
    server = new FakeServer()
    fakeScrolling()
})

afterEach(() => {
    cleanup()
    vi.unstubAllGlobals()
})

const CHECKOUT = 'Checkout adds the delivery fee twice'
const reply = () => screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Your reply' })
const title = () => screen.getByRole<HTMLInputElement>('textbox', { name: 'Title' })
const newReport = () => screen.queryByRole('button', { name: 'New report' })

async function comeBack(persisted = true): Promise<void> {
    act(() => showPage(persisted))
    await settle()
}

describe('"My reports" in a page that the browser brings back', () => {
    it('reads the list and the open report again, and keeps a half-written reply', async () => {
        const user = await drawReports()
        await user.click(row(CHECKOUT))
        await settle()
        await user.type(reply(), 'Half a sentence')
        server.on('GET reports', data([{ ...ROWS[0], status: 'resolved' }, ...ROWS.slice(1)]))
        server.on('GET reports/5', data({ ...REPORTS.conversation, status: 'resolved' }))

        await comeBack()

        expect(server.routes().sort()).toEqual(['GET reports', 'GET reports', 'GET reports/5', 'GET reports/5'])
        expect(document.querySelector('.fb-row .fb-badge')?.textContent).toBe('Resolved')
        expect(screen.getByRole('dialog', { name: CHECKOUT }).querySelector('.fb-badge')?.textContent).toBe('Resolved')
        expect(reply().value).toBe('Half a sentence')
    })

    it('shows nothing of the person before when nobody, or somebody else, is signed in by now', async () => {
        const user = await drawReports()
        await user.click(row(CHECKOUT))
        await settle()
        await user.type(reply(), 'Half a sentence')
        server.on('GET reports', refusal(401))
        server.on('GET reports/5', refusal(401))

        await comeBack()

        expect(screen.queryByRole('dialog')).toBeNull()
        expect(rowNames()).toEqual([])
        expect(screen.getByRole('alert').textContent).toContain('Your session has expired. Reload the page and try again.')
        expect(document.body.textContent).not.toContain('Checkout')
    })

    it('keeps a half-written report for the same person, and for nobody else', async () => {
        const user = await drawReports()
        await user.click(newReport() as HTMLElement)
        await user.type(title(), 'The map stays grey')

        await comeBack()
        expect(title().value).toBe('The map stays grey')

        server.on('GET reports', refusal(401))
        await comeBack()
        expect(screen.queryByRole('dialog')).toBeNull()
        expect(newReport()).toBeNull()

        const release = server.hold('GET reports')
        await user.click(screen.getByRole('button', { name: 'Try again' }))
        await settle()
        expect(screen.queryByRole('dialog')).toBeNull()

        await release(data(ROWS))
        expect(screen.queryByRole('dialog')).toBeNull()
        await user.click(newReport() as HTMLElement)
        expect(title().value).toBe('')
    })

    it('asks for nothing when the page is a new one', async () => {
        await drawReports()

        await comeBack(false)

        expect(server.routes()).toEqual(['GET reports'])
    })
})
