// @vitest-environment-options {"url": "http://localhost/orders?status=open"}
import { act, fireEvent, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import '../../../ui/elements/button'
import { mountForm } from '../../../ui/elements/form'
import type { FormConfig } from '../../../ui/core/types'
import { answer, fakeFetch, showPage } from '../core/fakes'
import { createdReport, formConfig } from '../react/helpers'
import { dialogHosts, loadStylesheets, printed, put, rootOf, serveForm, settled } from './helpers'

function launcher(element: HTMLElement): HTMLElement {
    return rootOf(element).querySelector('.fb-launcher') as HTMLElement
}

function inDialogs() {
    return within(rootOf(dialogHosts()[0] ?? null).querySelector('.fb-scope') as HTMLElement)
}

function field(name: 'Title' | 'Details'): HTMLInputElement {
    return inDialogs().getByLabelText<HTMLInputElement>(new RegExp(`^${name}`))
}

function printAgain(element: HTMLElement, config: FormConfig): Promise<void> {
    element.innerHTML = printed(config)

    return settled()
}

/** The button with the real form behind it, opened by a click. */
async function opened(attributes: Record<string, string> = {}): Promise<HTMLElement> {
    const element = put('feedback-board-button', printed(formConfig()), { 'data-form': serveForm({ loads: [], down: false, mountForm }), ...attributes })
    loadStylesheets()
    launcher(element).focus()
    launcher(element).click()
    loadStylesheets()
    await vi.waitFor(() => expect(inDialogs().getByRole('dialog')).toBeTruthy())
    // The focus moves after the drawing.
    await settled()

    return element
}

beforeEach(() => {
    document.body.innerHTML = '<main></main>'
    // jsdom has none.
    Element.prototype.scrollIntoView = () => undefined
})

afterEach(async () => {
    document.body.replaceChildren()
    await settled()
    vi.unstubAllGlobals()
})

describe('the form behind the button', () => {
    it('takes the focus and gives it back to the button, with Escape from a field too', async () => {
        const element = await opened()
        const root = rootOf(dialogHosts()[0] ?? null)
        expect(root.activeElement).not.toBeNull()
        const heard = vi.fn()
        document.addEventListener('keydown', heard)

        field('Title').focus()
        fireEvent.keyDown(field('Title'), { key: 'Escape' })

        expect(inDialogs().queryByRole('dialog')).toBeNull()
        expect(heard).not.toHaveBeenCalled()
        expect(rootOf(element).activeElement).toBe(launcher(element))
        expect(launcher(element).getAttribute('aria-expanded')).toBe('false')
        document.removeEventListener('keydown', heard)
    })

    it('keeps the text when the element is moved', async () => {
        const element = await opened()
        fireEvent.change(field('Title'), { target: { value: 'The Save button does nothing' } })
        const title = field('Title')

        document.querySelector('main')?.append(element)
        await settled()
        const body = document.createElement('body')
        document.body.replaceWith(body)
        body.append(element)
        loadStylesheets()
        await settled()

        expect(field('Title')).toBe(title)
        expect(title.value).toBe('The Save button does nothing')
        expect(dialogHosts()).toHaveLength(1)
        expect(document.documentElement.style.overflow).toBe('hidden')
    })

    it('lets the page scroll again when the element is taken out for good', async () => {
        const element = await opened()
        expect(document.documentElement.style.overflow).toBe('hidden')

        element.remove()
        await settled()

        expect(document.documentElement.style.overflow).toBe('')
        expect(dialogHosts()).toEqual([])
    })

    it('stays open with its text while the user behind it changes, and still belongs to the first one', async () => {
        const sent = fakeFetch(answer(200, { data: null }), answer(409, { message: 'Gone', code: 'other_user' }))
        await opened({ 'data-config': 'http://localhost/feedback-board/api/v1/config?lang=en' })
        fireEvent.change(field('Title'), { target: { value: 'Typed before' } })
        fireEvent.change(field('Details'), { target: { value: 'More of it' } })

        document.dispatchEvent(new Event('feedback-board:refresh'))
        await settled()
        expect(field('Title').value).toBe('Typed before')

        fireEvent.submit(field('Title').closest('form') as HTMLFormElement)
        await settled()
        expect(sent[1]?.url).toBe(formConfig().urls.reports)
        expect(field('Title').value).toBe('Typed before')
    })

    it('keeps a draft for the same user, and starts afresh for another one', async () => {
        const element = await opened()
        const close = () => fireEvent.click(inDialogs().getByRole('button', { name: 'Close' }))
        const open = async () => {
            act(() => launcher(element).click())
            await settled()
        }
        fireEvent.change(field('Title'), { target: { value: 'A draft' } })

        close()
        await printAgain(element, formConfig({ dir: 'rtl' }))
        await open()
        expect(field('Title').value).toBe('A draft')

        close()
        await printAgain(element, formConfig({ urls: { ...formConfig().urls, reports: 'http://localhost/feedback-board/api/v1/reports?user=8' } }))
        await open()
        expect(field('Title').value).toBe('')
    })

    it('sends the report with the page and the component, then tells the page', async () => {
        const sent = fakeFetch(answer(201, { data: createdReport(42) }))
        const told = vi.fn()
        document.addEventListener('feedback-board:sent', told, { once: true })
        document.dispatchEvent(new CustomEvent('inertia:navigate', { detail: { page: { component: 'ignored', props: {}, url: '/' } } }))
        const element = put('feedback-board-button', printed(formConfig()), { 'data-form': serveForm({ loads: [], down: false, mountForm }) })
        loadStylesheets()
        document.dispatchEvent(new CustomEvent('inertia:navigate', { detail: { page: { component: 'orders/index', props: {}, url: '/orders' } } }))
        launcher(element).click()
        loadStylesheets()
        await vi.waitFor(() => expect(inDialogs().getByRole('dialog')).toBeTruthy())

        fireEvent.change(field('Title'), { target: { value: 'The Save button does nothing' } })
        fireEvent.change(field('Details'), { target: { value: 'I pressed it twice.' } })
        fireEvent.submit(field('Title').closest('form') as HTMLFormElement)
        await vi.waitFor(() => expect(inDialogs().getByText('We received your report')).toBeTruthy())

        expect(sent[0]?.body).toMatchObject({
            title: 'The Save button does nothing',
            page: { url: 'http://localhost/orders?status=open', inertia: { component: 'orders/index' } },
        })
        expect((told.mock.calls[0]?.[0] as CustomEvent).detail).toEqual({ id: 42 })
    })
})

describe('the form in a page that the browser brings back', () => {
    const ASKS = { 'data-config': 'http://localhost/feedback-board/api/v1/config?lang=en' }
    const SOMEBODY_ELSE = answer(200, { data: formConfig({ urls: { ...formConfig().urls, reports: 'http://localhost/feedback-board/api/v1/reports?user=8' } }) })
    const dialog = () => inDialogs().queryByRole('dialog')

    async function written(attributes: Record<string, string> = ASKS): Promise<HTMLElement> {
        const element = await opened(attributes)
        fireEvent.change(field('Title'), { target: { value: 'Typed before' } })

        return element
    }

    async function comeBack(show = () => showPage(true)): Promise<void> {
        act(show)
        await settled()
    }

    it('is as the same person left it, in its language too', async () => {
        const sent = fakeFetch(answer(200, { data: formConfig({ dir: 'rtl' }) }))
        const element = await written()

        await comeBack()

        expect(sent.map(({ url }) => url)).toEqual([ASKS['data-config']])
        expect(field('Title').value).toBe('Typed before')
        expect(launcher(element).getAttribute('aria-expanded')).toBe('true')
        expect(rootOf(element).querySelector<HTMLElement>('.fb-scope')?.dir).toBe('ltr')
    })

    it.each([
        ['nobody is signed in', answer(401, { message: 'Unauthenticated.' })],
        ['who is signed in may not report', answer(200, { data: null })],
    ])('is gone with the button when %s', async (_, reply) => {
        fakeFetch(reply)
        const element = await written()

        await comeBack()

        expect(dialog()).toBeNull()
        expect(rootOf(element).querySelector('.fb-launcher')).toBeNull()
        expect(document.documentElement.style.overflow).toBe('')
    })

    it('is gone for somebody else, who gets an empty one', async () => {
        fakeFetch(SOMEBODY_ELSE)
        const element = await written()

        await comeBack()
        expect(dialog()).toBeNull()
        expect(launcher(element).getAttribute('aria-expanded')).toBe('false')

        act(() => launcher(element).click())
        await settled()
        expect(field('Title').value).toBe('')
    })

    it('is gone for somebody else also when the page sends a refresh at that moment', async () => {
        fakeFetch(SOMEBODY_ELSE)
        await written()
        const refresh = () => document.dispatchEvent(new Event('feedback-board:refresh'))

        await comeBack(() => {
            refresh()
            showPage(true)
            refresh()
        })

        expect(dialog()).toBeNull()
    })

    it('does not open any more for a click of the person before', async () => {
        fakeFetch(SOMEBODY_ELSE)
        const element = put('feedback-board-button', printed(formConfig()), { 'data-form': serveForm({ loads: [], down: false, mountForm }), ...ASKS })
        loadStylesheets()
        launcher(element).click()
        expect(launcher(element).getAttribute('aria-busy')).toBe('true')

        await comeBack()
        expect(launcher(element).getAttribute('aria-busy')).toBe('false')
        loadStylesheets()
        await settled()
        expect(dialog()).toBeNull()
    })

    it.each([
        ['the server fails', answer(500, { message: 'Server Error' })],
        ['the line is down', 'lost'],
    ] as const)('stays when %s', async (_, reply) => {
        fakeFetch(reply)
        await written()

        await comeBack()

        expect(field('Title').value).toBe('Typed before')
    })

    it('stays, and nothing is asked, when the page is a new one or has nobody to ask', async () => {
        const sent = fakeFetch(SOMEBODY_ELSE)
        const element = await written()
        await comeBack(() => showPage(false))
        expect(field('Title').value).toBe('Typed before')
        element.remove()
        await settled()
        await comeBack()

        await written({})
        await comeBack()
        expect(field('Title').value).toBe('Typed before')
        expect(sent).toEqual([])
    })
})
