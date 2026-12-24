// @vitest-environment-options {"url": "http://localhost/"}
import { act, cleanup, fireEvent, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import type { UserEvent } from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createReport, uploadFile } from '../../../ui/core/client'
import { ICONS } from '../../../ui/core/icons'
import { sendReport } from '../../../ui/core/send'
import type { SendState } from '../../../ui/core/send'
import { createdReport, errorTexts, file, formConfig, listedNames, openForm } from './helpers'

vi.mock('../../../ui/core/send')
vi.mock('../../../ui/core/client', async (importOriginal) => ({
    ...(await importOriginal<typeof import('../../../ui/core/client')>()),
    createReport: vi.fn(),
    uploadFile: vi.fn(),
}))

const send = vi.mocked(sendReport)
const create = vi.mocked(createReport)
const upload = vi.mocked(uploadFile)
const scrolled: string[] = []
// jsdom has no scrollIntoView.
const scroll = vi.fn(function (this: Element, _options?: boolean | ScrollIntoViewOptions): void {
    scrolled.push(this.textContent ?? '')
})
Element.prototype.scrollIntoView = scroll

let emit: (state: SendState) => void = () => {}

function holdStates(...initial: SendState[]): void {
    send.mockImplementation((_config, _input, _files, onState) => {
        emit = onState
        for (const state of initial) onState(state)
        return new Promise(() => {})
    })
}

function lastInput() {
    const call = send.mock.calls[send.mock.calls.length - 1]
    if (call === undefined) throw new Error('sendReport was not called.')
    return call[1]
}

function fileInput(dialog: HTMLElement): HTMLInputElement {
    const input = dialog.querySelector<HTMLInputElement>('input[type="file"]')
    if (input === null) throw new Error('No file input.')
    return input
}

async function fillTitle(user: UserEvent, dialog: HTMLElement, text = 'Save does nothing'): Promise<HTMLInputElement> {
    const title = within(dialog).getByRole<HTMLInputElement>('textbox', { name: 'Title' })
    await user.type(title, text)
    return title
}

function sendButton(dialog: HTMLElement): HTMLButtonElement {
    return within(dialog).getByRole<HTMLButtonElement>('button', { name: 'Send report' })
}

function scrolledTo(): string[] {
    for (const args of scroll.mock.calls) expect(args).toEqual([{ block: 'nearest' }])

    return [...scrolled]
}

beforeEach(() => {
    document.head.innerHTML = ''
    vi.resetAllMocks()
    scrolled.length = 0
    URL.createObjectURL = vi.fn((blob: Blob) => `blob:${blob instanceof File ? blob.name : 'blob'}`)
    URL.revokeObjectURL = vi.fn()
})

afterEach(() => {
    cleanup()
})

describe('ReportPanel', () => {
    it('lists the types from the config and selects the first', async () => {
        const dialog = await openForm(userEvent.setup())

        const radios = within(dialog).getAllByRole<HTMLInputElement>('radio')
        expect(radios.map((radio) => radio.value)).toEqual(['bug', 'feature', 'question', 'other'])
        expect(radios.map((radio) => radio.checked)).toEqual([true, false, false, false])
        expect(within(dialog).getByText('Feature request')).toBeDefined()
        expect(within(dialog).getByText('An idea to improve the app')).toBeDefined()
        expect(dialog.querySelector('.fb-type-icon--feature path')?.getAttribute('d')).toBe(ICONS['light-bulb'])
    })

    it('sends the fields, the absolute page URL and the component', async () => {
        const user = userEvent.setup()
        const dialog = await openForm(user, { page: { url: '/settings/profile', component: 'settings/profile' } })
        await user.click(within(dialog).getByRole('radio', { name: /^Feature request/ }))
        await fillTitle(user, dialog)
        await user.type(within(dialog).getByRole('textbox', { name: 'Details' }), 'Nothing happens')
        expect(within(dialog).getByText('http://localhost/settings/profile')).toBeDefined()

        await user.click(sendButton(dialog))

        expect(send).toHaveBeenCalledTimes(1)
        expect(send.mock.calls[0]?.[0]).toEqual(formConfig())
        expect(lastInput()).toStrictEqual({
            type: 'feature',
            title: 'Save does nothing',
            description: 'Nothing happens',
            page: { url: 'http://localhost/settings/profile', inertia: { component: 'settings/profile' } },
        })
        expect(send.mock.calls[0]?.[2]).toEqual([])
    })

    it('omits inertia when there is no component', async () => {
        const user = userEvent.setup()
        const dialog = await openForm(user, { page: { url: '/orders?page=2' } })
        await fillTitle(user, dialog)
        await user.click(sendButton(dialog))

        expect(lastInput().page).toStrictEqual({ url: 'http://localhost/orders?page=2' })
    })

    it('shows the three steps', async () => {
        holdStates()
        const user = userEvent.setup()
        const dialog = await openForm(user)
        await fillTitle(user, dialog)
        await user.click(sendButton(dialog))

        act(() => emit({ step: 'sending' }))
        expect(within(dialog).getByText('Sending…').className).toBe('fb-hint')
        expect(sendButton(dialog).disabled).toBe(true)

        act(() => emit({ step: 'uploading', current: 2, total: 5, percent: 40 }))
        expect(within(dialog).getByText('Uploading attachments: 2 of 5 · 40%').className).toBe('fb-hint')
        expect(sendButton(dialog).disabled).toBe(true)

        act(() => emit({ step: 'sent', report: createdReport(42), failed: [] }))
        const sent = within(dialog).getByRole('status')
        expect(within(sent).getByText('#42')).toBeDefined()
        expect(document.activeElement).toBe(sent)
        expect(sent.querySelector('.fb-notice')).toBeNull()
    })

    it('creates one report when Send is pressed twice', async () => {
        send.mockReturnValue(new Promise(() => {}))
        const user = userEvent.setup()
        const dialog = await openForm(user)
        const title = await fillTitle(user, dialog)

        await user.click(sendButton(dialog))
        await user.click(sendButton(dialog))
        await user.type(title, '{Enter}')

        expect(send).toHaveBeenCalledTimes(1)
    })

    it('creates one report when a submit lands before the sent state renders', async () => {
        holdStates()
        const user = userEvent.setup()
        const dialog = await openForm(user)
        await fillTitle(user, dialog)
        await user.click(sendButton(dialog))
        const form = dialog.querySelector('form')
        if (form === null) throw new Error('No form.')

        emit({ step: 'sent', report: createdReport(), failed: [] })
        form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
        await act(async () => {})

        expect(send).toHaveBeenCalledTimes(1)
        expect(within(dialog).getByRole('status')).toBeDefined()

        await user.click(within(dialog).getByRole('button', { name: 'New report' }))
        await fillTitle(user, dialog, 'Another one')
        await user.click(sendButton(dialog))
        expect(send).toHaveBeenCalledTimes(2)
    })

    it('cannot be closed while sending', async () => {
        holdStates({ step: 'sending' })
        const user = userEvent.setup()
        const dialog = await openForm(user)
        await fillTitle(user, dialog)
        await user.click(sendButton(dialog))

        await user.keyboard('{Escape}')
        const backdrop = document.querySelector('.fb-slide-over__backdrop')
        if (backdrop === null) throw new Error('No backdrop.')
        await user.click(backdrop)
        await user.click(within(dialog).getByRole('button', { name: 'Cancel' }))
        await user.click(within(dialog).getByRole('button', { name: 'Close' }))

        expect(screen.getByRole('dialog')).toBe(dialog)
    })

    it('keeps what was typed as it is while sending', async () => {
        holdStates({ step: 'sending' })
        const user = userEvent.setup()
        const dialog = await openForm(user)
        const title = await fillTitle(user, dialog)
        const details = within(dialog).getByRole<HTMLTextAreaElement>('textbox', { name: 'Details' })
        const feature = within(dialog).getByRole<HTMLInputElement>('radio', { name: /^Feature request/ })
        await user.click(sendButton(dialog))

        await user.type(title, ' at all')
        await user.type(details, 'Nothing happens')
        await user.click(feature)
        expect([title.value, details.value, feature.checked]).toEqual(['Save does nothing', '', false])

        act(() => emit({ step: 'failed', status: 500, errors: {} }))
        await user.type(title, ' at all')
        await user.type(details, 'Nothing happens')
        await user.click(feature)
        expect([title.value, details.value, feature.checked]).toEqual(['Save does nothing at all', 'Nothing happens', true])
    })

    it('adds no files while sending or after a send', async () => {
        holdStates({ step: 'sending' })
        const user = userEvent.setup()
        const dialog = await openForm(user)
        await fillTitle(user, dialog)
        await user.upload(fileInput(dialog), [file('a.png')])
        await user.click(sendButton(dialog))

        await user.upload(fileInput(dialog), [file('b.png')])
        expect(listedNames()).toEqual(['a.png'])
        expect(within(dialog).getByRole<HTMLButtonElement>('button', { name: 'Remove a.png' }).disabled).toBe(true)

        act(() => emit({ step: 'sent', report: createdReport(), failed: [] }))
        fireEvent.paste(within(dialog).getByRole('status'), { clipboardData: { files: [file('image.png')], items: [], getData: () => '' } })
        await user.click(within(dialog).getByRole('button', { name: 'New report' }))

        expect(listedNames()).toEqual([])
    })

    it('keeps a file added before the sent state renders out of the next report', async () => {
        holdStates()
        const user = userEvent.setup()
        const dialog = await openForm(user)
        await fillTitle(user, dialog)
        await user.click(sendButton(dialog))

        emit({ step: 'sent', report: createdReport(), failed: [] })
        fireEvent.paste(within(dialog).getByRole('button', { name: 'Close' }), { clipboardData: { files: [file('late.png')], items: [], getData: () => '' } })
        await act(async () => {})
        await user.click(within(dialog).getByRole('button', { name: 'New report' }))

        expect(listedNames()).toEqual([])
    })

    it('names the attachments that failed', async () => {
        holdStates()
        const user = userEvent.setup()
        const dialog = await openForm(user)
        await fillTitle(user, dialog)
        await user.click(sendButton(dialog))

        act(() => emit({ step: 'sent', report: createdReport(), failed: ['b.png', 'c.pdf'] }))

        const notice = dialog.querySelector('.fb-notice.fb-notice--warning')
        expect(notice?.textContent).toBe('These attachments could not be saved: b.png, c.pdf')
    })

    it('links Follow to the report URL', async () => {
        holdStates()
        const user = userEvent.setup()
        const dialog = await openForm(user)
        await fillTitle(user, dialog)
        await user.click(sendButton(dialog))

        act(() => emit({ step: 'sent', report: createdReport(42), failed: [] }))

        expect(within(dialog).getByRole('link', { name: 'Follow the report' }).getAttribute('href')).toBe('http://localhost/feedback-board/feedback/42')
    })

    it('starts a new report from the sent state', async () => {
        holdStates()
        const user = userEvent.setup()
        const dialog = await openForm(user)
        await user.click(within(dialog).getByRole('radio', { name: /^Question/ }))
        await fillTitle(user, dialog)
        await user.upload(fileInput(dialog), [file('a.png'), file('a.exe', 'application/octet-stream')])
        expect(listedNames()).toEqual(['a.png'])
        expect(errorTexts()).toEqual(['a.exe is not an allowed file type.'])
        await user.click(sendButton(dialog))

        act(() => emit({ step: 'sent', report: createdReport(), failed: ['a.png'] }))
        expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:a.png')
        await user.click(within(dialog).getByRole('button', { name: 'New report' }))

        expect(within(dialog).queryByRole('status')).toBeNull()
        expect(within(dialog).getByRole<HTMLInputElement>('textbox', { name: 'Title' }).value).toBe('')
        expect(within(dialog).getByRole<HTMLInputElement>('radio', { name: /^Bug/ }).checked).toBe(true)
        expect(listedNames()).toEqual([])
        expect(errorTexts()).toEqual([])
        expect(dialog.querySelector('.fb-notice')).toBeNull()
    })

    it('places 422 errors under their fields and keeps the text', async () => {
        holdStates()
        const user = userEvent.setup()
        const dialog = await openForm(user)
        const title = await fillTitle(user, dialog)
        await user.upload(fileInput(dialog), [file('a.png')])
        await user.click(sendButton(dialog))

        act(() => emit({
            step: 'failed',
            status: 422,
            errors: { title: ['The title is too long.', 'Second message.'], description: ['The details are too long.'], type: ['Pick a type.'] },
        }))

        expect(title.closest('.fb-field')?.querySelector('.fb-error')?.textContent).toBe('The title is too long.')
        const details = within(dialog).getByRole('textbox', { name: 'Details' })
        expect(details.closest('.fb-field')?.querySelector('.fb-error')?.textContent).toBe('The details are too long.')
        expect(dialog.querySelector('.fb-fieldset .fb-error')?.textContent).toBe('Pick a type.')
        expect(errorTexts()).not.toContain('Second message.')
        expect(within(dialog).queryByRole('alert')).toBeNull()
        expect(title.value).toBe('Save does nothing')
        expect(listedNames()).toEqual(['a.png'])
        expect(sendButton(dialog).disabled).toBe(false)

        await user.click(sendButton(dialog))
        expect(send).toHaveBeenCalledTimes(2)
    })

    it.each([
        [419, 'Your session has expired. Reload the page and try again.'],
        [401, 'Your session has expired. Reload the page and try again.'],
        [429, 'Too many reports in a short time. Wait a minute and try again.'],
        [500, 'The report could not be sent. Try again.'],
        [0, 'The report could not be sent. Try again.'],
    ])('shows the session, rate and generic messages (%i)', async (status, message) => {
        holdStates()
        const user = userEvent.setup()
        const dialog = await openForm(user)
        const title = await fillTitle(user, dialog)
        await user.upload(fileInput(dialog), [file('a.png')])
        await user.click(sendButton(dialog))

        act(() => emit({ step: 'failed', status, errors: {} }))

        const alert = within(dialog).getByRole('alert')
        expect(alert.textContent).toBe(message)
        expect(alert.className).toBe('fb-error')
        expect(title.value).toBe('Save does nothing')
        expect(listedNames()).toEqual(['a.png'])
    })

    it('brings the progress line and the send error into view when they appear', async () => {
        holdStates()
        const user = userEvent.setup()
        const dialog = await openForm(user)
        const title = await fillTitle(user, dialog)
        await user.click(sendButton(dialog))
        expect(scrolledTo()).toEqual([])

        act(() => emit({ step: 'sending' }))
        expect(scrolledTo()).toEqual(['Sending…'])

        await user.type(title, '!')
        act(() => emit({ step: 'uploading', current: 1, total: 2, percent: 50 }))
        expect(scrolledTo()).toEqual(['Sending…'])

        act(() => emit({ step: 'failed', status: 500, errors: {} }))
        expect(scrolledTo()).toEqual(['Sending…', 'The report could not be sent. Try again.'])

        await user.type(title, '!')
        expect(scrolledTo()).toHaveLength(2)
    })

    it('brings the message for a refused file into view', async () => {
        const user = userEvent.setup()
        const dialog = await openForm(user)
        await user.upload(fileInput(dialog), [file('a.png')])
        expect(scrolledTo()).toEqual([])

        await user.upload(fileInput(dialog), [file('a.exe', 'application/octet-stream')])
        expect(scrolledTo()).toEqual(['a.exe is not an allowed file type.'])

        await fillTitle(user, dialog)
        expect(scrolledTo()).toHaveLength(1)

        await user.upload(fileInput(dialog), [file('b.exe', 'application/octet-stream'), file('big.png', 'image/png', 10 * 1024 * 1024 + 1)])
        expect(scrolledTo()).toEqual(['a.exe is not an allowed file type.', 'big.png is larger than 10 MB.'])
    })

    it('adds picked, dropped and pasted files', async () => {
        const user = userEvent.setup()
        const dialog = await openForm(user)
        const input = fileInput(dialog)

        await user.upload(input, [file('a.png')])
        expect(input.value).toBe('')

        const heading = within(dialog).getByText('Report an issue')
        // Safari refuses a drop when either of them is left to the browser.
        expect(fireEvent.dragEnter(heading)).toBe(false)
        expect(fireEvent.dragOver(heading)).toBe(false)
        fireEvent.drop(heading, { dataTransfer: { files: [file('notes.txt', 'text/plain')] } })

        fireEvent.paste(document.body, {
            clipboardData: { files: [file('image.png')], items: [], getData: () => '' },
        })

        const names = listedNames()
        expect(names.slice(0, 2)).toEqual(['a.png', 'notes.txt'])
        expect(names[2]).toMatch(/^screenshot-\d{8}-\d{6}\.png$/)
        expect(dialog.querySelector('.fb-upload__thumb img')?.getAttribute('src')).toBe('blob:a.png')
        expect(dialog.querySelectorAll('.fb-upload__size')[0]?.textContent).toBe('1 KB')
    })

    it('lets pasted text through in the title field', async () => {
        const user = userEvent.setup()
        const dialog = await openForm(user)
        const title = within(dialog).getByRole('textbox', { name: 'Title' })

        const notPrevented = fireEvent.paste(title, {
            clipboardData: { files: [file('image.png')], items: [], getData: (type: string) => (type === 'text/plain' ? 'Q3 totals' : '') },
        })

        expect(notPrevented).toBe(true)
        expect(listedNames()).toEqual([])
    })

    it('refuses a wrong type and an oversized file with their messages', async () => {
        const user = userEvent.setup()
        const dialog = await openForm(user)

        await user.upload(fileInput(dialog), [file('PHOTO.JPG', 'image/jpeg'), file('a.exe', 'application/octet-stream'), file('big.png', 'image/png', 10 * 1024 * 1024 + 1)])

        expect(listedNames()).toEqual(['PHOTO.JPG'])
        expect(errorTexts()).toEqual(['a.exe is not an allowed file type.', 'big.png is larger than 10 MB.'])
    })

    it('stops at max_files', async () => {
        const user = userEvent.setup()
        const dialog = await openForm(user)

        await user.upload(fileInput(dialog), Array.from({ length: 11 }, (_, index) => file(`shot-${index + 1}.png`)))

        expect(listedNames()).toHaveLength(10)
        expect(listedNames()[9]).toBe('shot-10.png')
        expect(errorTexts()).toEqual(['You can attach up to 10 files.'])
    })

    it('removes a file and revokes its preview', async () => {
        const user = userEvent.setup()
        const dialog = await openForm(user)
        await user.upload(fileInput(dialog), [file('a.png'), file('b.png')])

        await user.click(within(dialog).getByRole('button', { name: 'Remove a.png' }))

        expect(listedNames()).toEqual(['b.png'])
        expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:a.png')
        expect(URL.revokeObjectURL).not.toHaveBeenCalledWith('blob:b.png')

        cleanup()
        expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:b.png')
    })

    it('shows the document icon for an image that cannot be shown', async () => {
        const user = userEvent.setup()
        const dialog = await openForm(user)
        await user.upload(fileInput(dialog), [file('a.png'), file('notes.pdf', 'application/pdf')])

        const image = dialog.querySelector('.fb-upload__thumb img')
        if (image === null) throw new Error('No preview.')
        fireEvent.error(image)

        const thumbs = Array.from(dialog.querySelectorAll('.fb-upload__thumb'))
        expect(thumbs.map((thumb) => thumb.querySelector('img'))).toEqual([null, null])
        expect(thumbs.map((thumb) => thumb.querySelector('path')?.getAttribute('d'))).toEqual([ICONS.document, ICONS.document])
        expect(URL.createObjectURL).toHaveBeenCalledTimes(1)
    })

    it('keeps uploading after the button unmounts', async () => {
        const { sendReport: realSend } = await vi.importActual<typeof import('../../../ui/core/send')>('../../../ui/core/send')
        send.mockImplementation(realSend)
        create.mockResolvedValue(createdReport())
        const settle: Array<() => void> = []
        upload.mockImplementation(() => new Promise<void>((resolve) => settle.push(resolve)))
        const user = userEvent.setup()
        const dialog = await openForm(user)
        await fillTitle(user, dialog)
        await user.upload(fileInput(dialog), [file('a.png'), file('b.png'), file('c.png')])
        await user.click(sendButton(dialog))
        await vi.waitFor(() => expect(upload).toHaveBeenCalledTimes(1))

        cleanup()
        settle[0]?.()
        await vi.waitFor(() => expect(upload).toHaveBeenCalledTimes(2))
        settle[1]?.()
        await vi.waitFor(() => expect(upload).toHaveBeenCalledTimes(3))
        settle[2]?.()

        expect(upload.mock.calls.map((call) => call[1].name)).toEqual(['a.png', 'b.png', 'c.png'])
        expect(upload.mock.calls.map((call) => call[0])).toEqual(Array(3).fill(createdReport().attachments.url))
    })
})
