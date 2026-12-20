// @vitest-environment-options {"url": "http://localhost/"}
import { cleanup, fireEvent, render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { sendReport } from '../../../ui/core/send'
import { ReportButton } from '../../../ui/inertia'
import { formConfig, launcher, stylesheetLink } from '../react/helpers'

interface FakePage {
    url: string
    component: string
    props: Record<string, unknown>
}

let page: FakePage = { url: '/', component: 'dashboard', props: {} }

vi.mock('@inertiajs/react', () => ({ usePage: () => page }))
vi.mock('../../../ui/core/send')

const send = vi.mocked(sendReport)

beforeEach(() => {
    document.head.innerHTML = ''
    vi.resetAllMocks()
})

afterEach(() => {
    cleanup()
})

describe('Inertia ReportButton', () => {
    it('renders the button from the feedbackBoard prop', () => {
        page = { url: '/dashboard', component: 'dashboard', props: { feedbackBoard: formConfig() } }
        render(<ReportButton />)
        fireEvent.load(stylesheetLink())

        expect(launcher().className).toBe('fb-launcher')
    })

    it('renders nothing when the prop is null, and when it is missing', () => {
        page = { url: '/dashboard', component: 'dashboard', props: { feedbackBoard: null } }
        const { container, rerender } = render(<ReportButton />)
        expect(container.innerHTML).toBe('')

        page = { url: '/dashboard', component: 'dashboard', props: {} }
        rerender(<ReportButton />)
        expect(container.innerHTML).toBe('')
        expect(document.head.querySelector('link')).toBeNull()
    })

    it('passes the page URL and component', async () => {
        send.mockReturnValue(new Promise(() => {}))
        page = { url: '/orders/5?tab=items', component: 'orders/show', props: { feedbackBoard: formConfig() } }
        const user = userEvent.setup()
        render(<ReportButton />)
        fireEvent.load(stylesheetLink())
        await user.click(launcher())
        const dialog = screen.getByRole('dialog')
        await user.type(within(dialog).getByRole('textbox', { name: 'Title' }), 'Wrong total')
        await user.click(within(dialog).getByRole('button', { name: 'Send report' }))

        expect(send.mock.calls[0]?.[1].page).toStrictEqual({ url: 'http://localhost/orders/5?tab=items', inertia: { component: 'orders/show' } })
    })
})
