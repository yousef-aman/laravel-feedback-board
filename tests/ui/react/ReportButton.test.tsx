import { cleanup, fireEvent, render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { renderToString } from 'react-dom/server'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { sendReport } from '../../../ui/core/send'
import { ReportButton } from '../../../ui/react'
import { createdReport, formConfig, launcher, openForm, reportsConfig, stylesheetLink } from './helpers'

vi.mock('../../../ui/core/send')

const send = vi.mocked(sendReport)

beforeEach(() => {
    document.head.innerHTML = ''
    vi.resetAllMocks()
})

afterEach(() => {
    cleanup()
})

describe('ReportButton', () => {
    it('renders nothing for a null and for an undefined config', () => {
        const { container, rerender } = render(<ReportButton config={null} />)
        expect(container.innerHTML).toBe('')

        rerender(<ReportButton config={undefined} />)
        expect(container.innerHTML).toBe('')
        expect(document.head.querySelector('link')).toBeNull()
    })

    it('renders nothing to a server string', () => {
        expect(renderToString(<ReportButton config={formConfig()} />)).toBe('')
    })

    it('adds the stylesheet link once, with the page nonce', () => {
        document.head.innerHTML = '<script nonce="abc"></script>'
        render(
            <>
                <ReportButton config={formConfig()} />
                <ReportButton config={formConfig()} />
            </>,
        )

        const links = document.head.querySelectorAll<HTMLLinkElement>('link[rel="stylesheet"]')
        expect(links).toHaveLength(1)
        expect(links[0]?.href).toBe(formConfig().urls.stylesheet)
        expect(links[0]?.nonce).toBe('abc')
        expect(links[0]?.getAttribute('nonce')).toBe('abc')
        expect(screen.queryAllByRole('button', { name: 'Report an issue' })).toHaveLength(0)

        fireEvent.load(stylesheetLink())
        expect(screen.getAllByRole('button', { name: 'Report an issue' })).toHaveLength(2)
    })

    it('reads a nonce the browser hides from the attribute', () => {
        const script = document.createElement('script')
        script.setAttribute('nonce', '')
        Object.defineProperty(script, 'nonce', { value: 'hidden' })
        document.head.append(script)
        render(<ReportButton config={formConfig()} />)

        expect(stylesheetLink().nonce).toBe('hidden')
        expect(stylesheetLink().getAttribute('nonce')).toBe('hidden')
    })

    it('shows the launcher once the stylesheet has loaded', () => {
        render(<ReportButton config={formConfig()} />)
        expect(screen.queryByRole('button')).toBeNull()

        fireEvent.load(stylesheetLink())
        expect(launcher().className).toBe('fb-launcher')
    })

    it('still shows the launcher when the stylesheet fails to load', () => {
        render(<ReportButton config={formConfig()} />)

        fireEvent.error(stylesheetLink())
        expect(launcher()).toBeDefined()
    })

    it('shows only the My reports link for reports access', () => {
        render(<ReportButton config={reportsConfig()} />)
        fireEvent.load(stylesheetLink())

        const link = screen.getByRole('link', { name: 'My reports' })
        expect(link.className).toBe('fb-launcher')
        expect(link.getAttribute('href')).toBe(reportsConfig().urls.my_reports)
        expect(screen.queryByRole('button')).toBeNull()
    })

    it('carries the theme and direction', () => {
        const { container } = render(<ReportButton config={formConfig({ theme: 'dark', dir: 'rtl' })} />)
        fireEvent.load(stylesheetLink())

        const scope = container.querySelector('.fb-scope')
        expect(scope?.getAttribute('data-fb-theme')).toBe('dark')
        expect(scope?.getAttribute('dir')).toBe('rtl')
    })

    it('opens the dialog, traps focus and closes on Escape', async () => {
        const user = userEvent.setup()
        const dialog = await openForm(user)

        expect(launcher().getAttribute('aria-expanded')).toBe('true')
        expect(dialog.getAttribute('aria-modal')).toBe('true')
        expect(screen.getByRole('dialog', { name: 'Report an issue' })).toBe(dialog)
        expect(document.documentElement.style.overflow).toBe('hidden')

        const first = within(dialog).getByRole('button', { name: 'Close' })
        const last = within(dialog).getByRole('link', { name: 'My previous reports' })
        expect(document.activeElement).toBe(first)

        last.focus()
        await user.tab()
        expect(document.activeElement).toBe(first)
        await user.tab({ shift: true })
        expect(document.activeElement).toBe(last)

        await user.keyboard('{Escape}')
        expect(screen.queryByRole('dialog')).toBeNull()
        expect(document.activeElement).toBe(launcher())
        expect(launcher().getAttribute('aria-expanded')).toBe('false')
        expect(document.documentElement.style.overflow).toBe('')
    })

    it('returns focus to the launcher when clicking it did not focus it', async () => {
        const user = userEvent.setup()
        render(<ReportButton config={formConfig()} />)
        fireEvent.load(stylesheetLink())
        // Safari and Firefox on macOS do not focus a clicked button; fireEvent.click does not either.
        expect(document.activeElement).toBe(document.body)
        fireEvent.click(launcher())
        expect(screen.getByRole('dialog')).toBeDefined()

        await user.keyboard('{Escape}')
        expect(screen.queryByRole('dialog')).toBeNull()
        expect(document.activeElement).toBe(launcher())
    })

    it('closes on the backdrop and on Cancel, and keeps the draft', async () => {
        const user = userEvent.setup()
        const dialog = await openForm(user)
        await user.type(within(dialog).getByRole('textbox', { name: 'Title' }), 'Save does nothing')

        const backdrop = document.querySelector('.fb-slide-over__backdrop')
        if (backdrop === null) throw new Error('No backdrop.')
        await user.click(backdrop)
        expect(screen.queryByRole('dialog')).toBeNull()

        await user.click(launcher())
        expect(screen.getByRole<HTMLInputElement>('textbox', { name: 'Title' }).value).toBe('Save does nothing')

        await user.click(screen.getByRole('button', { name: 'Cancel' }))
        expect(screen.queryByRole('dialog')).toBeNull()

        await user.click(launcher())
        expect(screen.getByRole<HTMLInputElement>('textbox', { name: 'Title' }).value).toBe('Save does nothing')
    })

    it('keeps the draft for the same user only', async () => {
        const user = userEvent.setup()
        const { rerender } = render(<ReportButton config={formConfig()} />)
        fireEvent.load(stylesheetLink())
        await user.click(launcher())
        const title = () => screen.getByRole<HTMLInputElement>('textbox', { name: 'Title' })
        await user.type(title(), 'Save does nothing')

        rerender(<ReportButton config={formConfig()} />)
        expect(title().value).toBe('Save does nothing')

        const { urls } = formConfig()
        rerender(<ReportButton config={formConfig({ urls: { ...urls, reports: `${urls.reports}&user=OTHER` } })} />)
        expect(screen.queryByRole('dialog')).toBeNull()
        await user.click(launcher())
        expect(title().value).toBe('')
    })

    it('starts a fresh form when reopened after a send', async () => {
        send.mockImplementation((_config, _input, _files, onState) => {
            onState({ step: 'sending' })
            onState({ step: 'sent', report: createdReport(), failed: [] })
            return Promise.resolve()
        })
        const user = userEvent.setup()
        const dialog = await openForm(user)
        await user.type(within(dialog).getByRole('textbox', { name: 'Title' }), 'Save does nothing')
        await user.click(within(dialog).getByRole('button', { name: 'Send report' }))
        expect(within(dialog).getByText('We received your report')).toBeDefined()

        await user.click(within(dialog).getByRole('button', { name: 'Close' }))
        await user.click(launcher())

        expect(screen.queryByText('We received your report')).toBeNull()
        expect(screen.getByRole<HTMLInputElement>('textbox', { name: 'Title' }).value).toBe('')

        await user.type(screen.getByRole('textbox', { name: 'Title' }), 'Another one')
        await user.click(screen.getByRole('button', { name: 'Send report' }))
        expect(send).toHaveBeenCalledTimes(2)
    })

    it('tells the page about a sent report', async () => {
        send.mockImplementation((_config, _input, _files, onState) => {
            onState({ step: 'sent', report: createdReport(), failed: [] })
            return Promise.resolve()
        })
        const told = vi.fn<(event: Event) => void>()
        document.addEventListener('feedback-board:sent', told, { once: true })
        const user = userEvent.setup()
        const dialog = await openForm(user)
        await user.type(within(dialog).getByRole('textbox', { name: 'Title' }), 'Save does nothing')
        await user.click(within(dialog).getByRole('button', { name: 'Send report' }))

        expect(told).toHaveBeenCalledTimes(1)
        expect(told.mock.calls[0]?.[0]).toMatchObject({ detail: { id: createdReport().id } })
    })
})
