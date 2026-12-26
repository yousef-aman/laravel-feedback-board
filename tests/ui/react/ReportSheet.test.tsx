import { act, cleanup, fireEvent, render, screen, within } from '@testing-library/react'
import { StrictMode, useState } from 'react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { sendReport } from '../../../ui/core/send'
import type { SendState } from '../../../ui/core/send'
import type { CreatedReport } from '../../../ui/core/types'
import { ReportSheet } from '../../../ui/react/ReportSheet'
import type { ReportPage } from '../../../ui/react/ReportSheet'
import { SurfaceContext } from '../../../ui/react/Surface'
import { createdReport, file, formConfig, listedNames, shadowPlace } from './helpers'

vi.mock('../../../ui/core/send')

const send = vi.mocked(sendReport)
let emit: (state: SendState) => void
let setOpen: (open: boolean) => void

beforeEach(() => {
    vi.resetAllMocks()
    send.mockImplementation((_config, _input, _files, onState) => {
        emit = onState

        return Promise.resolve()
    })
    Element.prototype.scrollIntoView = vi.fn()
    URL.createObjectURL = vi.fn(() => 'blob:preview')
    URL.revokeObjectURL = vi.fn()
})

afterEach(() => {
    cleanup()
    document.body.innerHTML = ''
    window.history.replaceState(null, '', '/')
})

function Page({ page, onSent, onClose }: { page?: ReportPage; onSent?: (report: CreatedReport) => void; onClose?: () => void }) {
    const [open, set] = useState(false)
    setOpen = set

    return (
        <>
            <h1>My reports</h1>
            <ReportSheet
                open={open}
                config={formConfig()}
                page={page}
                onSent={onSent}
                onClose={() => {
                    onClose?.()
                    set(false)
                }}
            />
        </>
    )
}

const title = () => screen.getByRole<HTMLInputElement>('textbox', { name: 'Title' })
const details = () => screen.getByRole<HTMLTextAreaElement>('textbox', { name: 'Details' })

function submit(): void {
    fireEvent.change(title(), { target: { value: 'Save does nothing' } })
    fireEvent.click(screen.getByRole('button', { name: 'Send report' }))
}

describe('a refused report', () => {
    function refuse(errors: Record<string, string[]>): void {
        render(<Page />)
        act(() => setOpen(true))
        fireEvent.click(screen.getByRole('radio', { name: /^Question/ }))
        submit()
        act(() => emit({ step: 'sending' }))
        vi.mocked(Element.prototype.scrollIntoView).mockClear()
        act(() => emit({ step: 'failed', status: 422, errors }))
    }

    const message = (field: Element) => document.getElementById(field.getAttribute('aria-describedby') ?? '')?.textContent
    const scrolledTo = () => vi.mocked(Element.prototype.scrollIntoView).mock.contexts

    it('focuses the first field with an error and ties each to its message', () => {
        refuse({ description: ['Too long.'], title: ['Too short.'] })
        expect(document.activeElement).toBe(title())
        expect(scrolledTo()).toEqual([title().closest('.fb-field')])
        for (const [field, text] of [[title(), 'Too short.'], [details(), 'Too long.']] as const) {
            expect(field.getAttribute('aria-invalid')).toBe('true')
            expect(message(field)).toBe(text)
        }
    })

    it('leaves a good field alone', () => {
        refuse({ description: ['Too long.'] })
        expect(document.activeElement).toBe(details())
        expect(title().hasAttribute('aria-invalid')).toBe(false)
        expect(title().hasAttribute('aria-describedby')).toBe(false)
    })

    it('goes to the chosen type when that is wrong', () => {
        refuse({ type: ['Pick a type.'], title: ['Too short.'] })
        const chosen = screen.getByRole('radio', { name: /^Question/ })
        const group = screen.getByRole('group', { name: 'Report type' })
        expect(document.activeElement).toBe(chosen)
        expect(scrolledTo()).toEqual([group])
        expect(message(group)).toBe('Pick a type.')
    })

    it('says what is wrong with something the form does not show', () => {
        refuse({ 'page.url': ['The address is too long.'] })
        expect(screen.getByRole('alert').textContent).toBe('The address is too long.')
    })

    it('still says so when the sheet was closed and opened again', () => {
        refuse({ title: ['Too short.'] })
        fireEvent.keyDown(title(), { key: 'Escape' })
        act(() => setOpen(true))
        expect(message(title())).toBe('Too short.')
    })

    it('forgets the messages with the next attempt, and focuses again after it', () => {
        refuse({ title: ['Too short.'] })
        act(() => details().focus())
        submit()
        act(() => emit({ step: 'sending' }))
        expect(title().hasAttribute('aria-invalid')).toBe(false)

        act(() => emit({ step: 'failed', status: 422, errors: { title: ['Still too short.'] } }))
        expect(document.activeElement).toBe(title())
        expect(message(title())).toBe('Still too short.')
    })
})

describe('the sheet without its button', () => {
    it('keeps what was typed while it is closed', () => {
        render(<Page />)
        act(() => setOpen(true))
        fireEvent.change(title(), { target: { value: 'Half a thought' } })
        fireEvent.change(details(), { target: { value: 'And the other half' } })
        fireEvent.keyDown(title(), { key: 'Escape' })
        expect(screen.queryByRole('dialog')).toBeNull()
        expect(document.activeElement?.textContent).toBe('My reports')

        act(() => setOpen(true))
        expect(title().value).toBe('Half a thought')
        expect(details().value).toBe('And the other half')
    })

    it('tells browsers and screen readers what the fields are', () => {
        render(<Page />)
        act(() => setOpen(true))
        const attributes = (field: Element) => Object.fromEntries(Array.from(field.attributes).map(({ name, value }) => [name, value]))
        const { title_placeholder, description_placeholder } = formConfig().strings
        expect(attributes(title())).toEqual({
            'id': expect.any(String),
            'type': 'text',
            'class': 'fb-input',
            'value': '',
            'maxlength': '255',
            'aria-required': 'true',
            'dir': 'auto',
            'placeholder': title_placeholder,
        })
        expect(attributes(details())).toEqual({ id: expect.any(String), class: 'fb-textarea', rows: '4', dir: 'auto', placeholder: description_placeholder })
        const types = screen.getAllByRole<HTMLInputElement>('radio')
        expect(types.map(({ className, name }) => [className, name])).toEqual(types.map(() => ['fb-type__input', types[0]?.name]))
        expect(types[0]?.name).not.toBe('')
    })

    it('leaves neither a file nor the form to the browser', () => {
        render(<Page />)
        act(() => setOpen(true))
        const zone = document.querySelector('.fb-dropzone') as HTMLElement
        const marked = () => zone.classList.contains('fb-dropzone--over')
        expect(marked()).toBe(false)
        expect(document.querySelector('.fb-uploads')).toBeNull()
        expect(fireEvent.dragOver(zone)).toBe(false)
        expect(marked()).toBe(true)
        fireEvent.dragLeave(zone)
        expect(marked()).toBe(false)

        fireEvent.dragOver(zone)
        expect(fireEvent.drop(zone, { dataTransfer: { files: [file('a.txt', 'text/plain')] } })).toBe(false)
        expect(marked()).toBe(false)
        expect(fireEvent.paste(title(), { clipboardData: { files: [file('image.png')], items: [], getData: () => '' } })).toBe(false)
        expect(listedNames()).toHaveLength(2)
        expect(fireEvent.submit(title().form as HTMLFormElement)).toBe(false)
    })

    it('sends the address of the moment it opened', () => {
        render(<Page />)
        window.history.replaceState(null, '', '/orders')
        act(() => setOpen(true))
        window.history.replaceState(null, '', '/elsewhere')
        submit()
        expect(send.mock.calls[0]?.[1].page).toStrictEqual({ url: `${window.location.origin}/orders` })
    })

    it('tells once about a sent report and stays open, in Strict Mode too', () => {
        const onSent = vi.fn()
        render(
            <StrictMode>
                <Page onSent={onSent} />
            </StrictMode>,
        )
        act(() => setOpen(true))
        submit()
        act(() => emit({ step: 'sending' }))
        act(() => emit({ step: 'uploading', current: 1, total: 1, percent: 50 }))
        expect(onSent).not.toHaveBeenCalled()

        const report = createdReport(7)
        act(() => emit({ step: 'sent', report, failed: ['a.png'] }))
        expect(send).toHaveBeenCalledTimes(1)
        expect(onSent.mock.calls).toEqual([[report]])
        expect(screen.getByRole('status').textContent).toContain('#7')
        expect(screen.getByRole('status').textContent).toContain('These attachments could not be saved: a.png')
    })

    it('puts the focus where the opening put it when another report is started', () => {
        render(<Page />)
        act(() => setOpen(true))
        const close = screen.getByRole('button', { name: 'Close' })
        expect(document.activeElement).toBe(close)
        submit()
        act(() => emit({ step: 'sent', report: createdReport(), failed: [] }))
        expect(document.activeElement).toBe(screen.getByRole('status'))

        const another = screen.getByRole('button', { name: 'New report' })
        act(() => another.focus())
        fireEvent.click(another)
        expect(title().value).toBe('')
        expect(document.activeElement).toBe(close)

        submit()
        act(() => emit({ step: 'sent', report: createdReport(), failed: [] }))
        fireEvent.keyDown(document.body, { key: 'Escape' })
        expect(document.activeElement?.textContent).toBe('My reports')
    })

    it('lets the screen open the sent report, but not when the click asks for another tab', () => {
        const onFollow = vi.fn()
        const report = createdReport(7)
        render(<ReportSheet open config={formConfig()} onClose={() => undefined} onFollow={onFollow} />)
        submit()
        act(() => emit({ step: 'sent', report, failed: [] }))
        const link = screen.getByRole('link', { name: 'Follow the report' })
        for (const key of ['ctrlKey', 'metaKey', 'shiftKey', 'altKey']) {
            window.addEventListener('click', (event) => event.preventDefault(), { once: true })
            fireEvent.click(link, { [key]: true })
        }
        expect(onFollow).not.toHaveBeenCalled()

        expect(fireEvent.click(link)).toBe(false)
        expect(onFollow.mock.calls).toEqual([[report]])
        expect(link.getAttribute('href')).toBe(report.url)
    })

    it('does not ask to be closed while a report is on its way', () => {
        const onClose = vi.fn()
        render(<Page onClose={onClose} />)
        act(() => setOpen(true))
        submit()
        fireEvent.keyDown(document.body, { key: 'Escape' })
        expect(onClose).not.toHaveBeenCalled()

        act(() => emit({ step: 'failed', status: 500, errors: {} }))
        fireEvent.keyDown(document.body, { key: 'Escape' })
        expect(onClose).toHaveBeenCalledTimes(1)
    })

    it('opens in the place an element gives it', () => {
        const { place, root } = shadowPlace()
        render(
            <SurfaceContext.Provider value={{ overlay: place }}>
                <Page />
            </SurfaceContext.Provider>,
        )
        act(() => setOpen(true))
        const dialog = within(place).getByRole('dialog', { name: 'Report an issue' })
        expect(root.activeElement).toBe(within(dialog).getByRole('button', { name: 'Close' }))

        fireEvent.change(within(dialog).getByRole('textbox', { name: 'Title' }), { target: { value: 'From an element' } })
        fireEvent.click(within(dialog).getByRole('button', { name: 'Send report' }))
        act(() => emit({ step: 'failed', status: 422, errors: { title: ['Too short.'] } }))
        expect(root.activeElement).toBe(within(dialog).getByRole('textbox', { name: 'Title' }))
    })
})
