// @vitest-environment-options {"url": "http://localhost/orders?status=open"}
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { LAUNCHER_ICONS } from '../../../ui/core/icons'
import '../../../ui/elements/button'
import { formConfig, reportsConfig } from '../react/helpers'
import { dialogHosts, links, loadStylesheets, printed, put, rootOf, serveForm, settled, standInForm, visible } from './helpers'

const NAME = 'feedback-board-button'
const errors = vi.fn()

function launcher(element: HTMLElement): HTMLElement {
    const found = rootOf(element).querySelector<HTMLElement>('.fb-launcher')
    if (found === null) throw new Error('There is no launcher.')

    return found
}

function alert(element: HTMLElement): string | null | undefined {
    return rootOf(element).querySelector('[role="alert"]')?.textContent
}

beforeEach(() => {
    window.addEventListener('error', errors)
    vi.spyOn(console, 'error').mockImplementation(errors)
})

afterEach(async () => {
    document.body.replaceChildren()
    await settled()
    window.removeEventListener('error', errors)
    vi.restoreAllMocks()
    expect(errors).not.toHaveBeenCalled()
    window.history.replaceState(null, '', '/orders?status=open')
})

describe('what it draws', () => {
    it('draws the button of the Blade launcher, and shows it once the stylesheet has loaded', () => {
        const config = formConfig()
        const element = put(NAME, printed(config))
        const root = rootOf(element)

        expect(visible(element)).toBe(false)
        expect(links(root).map((link) => link.href)).toEqual([config.urls.stylesheet])

        loadStylesheets()

        const button = launcher(element)
        expect(visible(element)).toBe(true)
        expect(button.outerHTML).toBe(
            '<button type="button" aria-haspopup="dialog" class="fb-launcher" part="launcher" aria-busy="false" aria-expanded="false">' +
                '<svg class="fb-icon fb-launcher__icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
                `<path d="${LAUNCHER_ICONS['chat-bubble-oval-left-ellipsis']}"></path></svg>` +
                '<span class="fb-launcher__label">Report an issue</span></button>',
        )
        const scope = button.parentElement
        expect(scope?.className).toBe('fb-scope')
        expect(scope?.dataset['fbTheme']).toBe('class')
        expect(scope?.dir).toBe('ltr')
        expect(scope?.parentElement?.className).toBe('fb-root')
    })

    it('follows the direction of its texts', () => {
        const element = put(NAME, printed(formConfig({ dir: 'rtl', theme: 'system' })))

        expect(launcher(element).parentElement?.dir).toBe('rtl')
        expect(launcher(element).parentElement?.dataset['fbTheme']).toBe('system')
    })

    it('shows without styles when the stylesheet does not load', () => {
        const element = put(NAME, printed(formConfig()))

        loadStylesheets('error')

        expect(visible(element)).toBe(true)
    })

    it('draws a link to "My reports" for a user who may only follow earlier reports', () => {
        const element = put(NAME, printed(reportsConfig()))
        loadStylesheets()

        const link = launcher(element)
        expect(link.localName).toBe('a')
        expect(link.getAttribute('href')).toBe('http://localhost/feedback-board/feedback')
        expect(link.getAttribute('part')).toBe('launcher')
        expect(link.textContent).toBe('My reports')
        expect(link.querySelector('path')?.getAttribute('d')).toBe(LAUNCHER_ICONS['chat-bubble-left-right'])
        expect(link.hasAttribute('aria-haspopup')).toBe(false)
    })

    it.each([
        ['none', ''],
        ['an empty one', printed('')],
        ['one that was cut off', printed(JSON.stringify(formConfig()).slice(0, 200))],
        ['null', printed('null')],
        ['a text', printed('"form"')],
        ['a list', printed('[]')],
        ['an object of something else', printed('{"access":"form"}')],
        ['one without texts', printed({ ...formConfig(), strings: undefined })],
        ['one for an access it does not know', printed({ ...formConfig(), access: 'board' })],
    ])('shows nothing for a missing or broken configuration: %s', (_, content) => {
        const element = put(NAME, content)
        loadStylesheets()

        expect(rootOf(element).querySelector('.fb-launcher')).toBeNull()
    })

    it('keeps the focus when it draws again', async () => {
        const element = put(NAME, printed(formConfig()))
        loadStylesheets()
        const button = launcher(element)
        button.focus()

        element.innerHTML = printed(formConfig({ strings: { ...formConfig().strings, launcher: 'Something is wrong' } }))
        await settled()

        expect(button.textContent).toBe('Something is wrong')
        expect(rootOf(element).activeElement).toBe(button)
    })

    it('leaves the light DOM to the server', () => {
        const element = put(NAME, printed(formConfig()))
        const before = element.outerHTML
        loadStylesheets()
        launcher(element).click()

        expect(element.outerHTML).toBe(before)
    })
})

describe('the click', () => {
    it('loads the form once, however often it is clicked, and opens it', async () => {
        const file = standInForm()
        const element = put(NAME, printed(formConfig()), { 'data-form': serveForm(file) })
        loadStylesheets()
        const button = launcher(element)
        expect(dialogHosts()).toEqual([])

        button.click()
        button.click()
        expect(button.getAttribute('aria-busy')).toBe('true')
        expect(button.getAttribute('aria-expanded')).toBe('false')
        loadStylesheets()
        await vi.waitFor(() => expect(file.shown).toHaveLength(1))

        expect(file.loads).toHaveLength(1)
        expect(file.places).toHaveLength(1)
        expect(file.places[0]).toBe(rootOf(dialogHosts()[0] ?? null).querySelector('.fb-scope'))
        expect(file.shown[0]).toMatchObject({ open: true, config: formConfig() })
        expect(file.shown[0]?.opener?.current).toBe(button)
        expect(button.getAttribute('aria-busy')).toBe('false')
        expect(button.getAttribute('aria-expanded')).toBe('true')

        button.click()
        await settled()
        expect(file.shown).toHaveLength(1)

        file.shown[0]?.onClose()
        expect(file.shown[1]).toMatchObject({ open: false, config: formConfig() })
        expect(button.getAttribute('aria-expanded')).toBe('false')

        button.click()
        await settled()
        expect(file.shown[2]).toMatchObject({ open: true })
        expect(file.places).toHaveLength(1)
        expect(file.loads).toHaveLength(1)
        expect(dialogHosts()).toHaveLength(1)
    })

    it('waits for the stylesheet of the dialogs, or the focus would go nowhere', async () => {
        const file = standInForm()
        const element = put(NAME, printed(formConfig()), { 'data-form': serveForm(file) })
        loadStylesheets()

        launcher(element).click()
        await vi.waitFor(() => expect(file.loads).toHaveLength(1))
        await settled()
        expect(file.shown).toEqual([])
        expect(launcher(element).getAttribute('aria-busy')).toBe('true')

        loadStylesheets()
        expect(file.shown).toHaveLength(1)
        expect(visible(dialogHosts()[0] as HTMLElement)).toBe(true)
    })

    it.each(['pointerenter', 'focus'])('starts to load the form on %s, without opening it', async (type) => {
        const file = standInForm()
        const element = put(NAME, printed(formConfig()), { 'data-form': serveForm(file) })
        loadStylesheets()

        launcher(element).dispatchEvent(new Event(type))
        await vi.waitFor(() => expect(file.loads).toHaveLength(1))

        expect(launcher(element).getAttribute('aria-busy')).toBe('false')
        expect(file.shown).toEqual([])
        expect(dialogHosts()).toEqual([])
    })

    it('says that the form did not load, and tries again with the next click', async () => {
        const file = standInForm()
        file.down = true
        const element = put(NAME, printed(formConfig()), { 'data-form': serveForm(file) })
        loadStylesheets()
        const button = launcher(element)
        expect(alert(element)).toBe('')

        button.click()
        await vi.waitFor(() => expect(alert(element)).toBe('This could not be loaded.'))
        expect(button.textContent).toBe('This could not be loaded.')
        expect(button.className).toBe('fb-launcher fb-launcher--failed')
        expect(button.getAttribute('aria-busy')).toBe('false')

        file.down = false
        button.click()
        expect(alert(element)).toBe('')
        expect(button.textContent).toBe('Report an issue')
        expect(button.className).toBe('fb-launcher')
        loadStylesheets()
        await vi.waitFor(() => expect(file.shown).toHaveLength(1))

        // A browser may keep the failure of an address.
        expect(file.loads).toHaveLength(2)
        expect(file.loads[1]).not.toBe(file.loads[0])
    })

    it('says nothing when loading ahead of a click fails', async () => {
        const file = standInForm()
        file.down = true
        const element = put(NAME, printed(formConfig()), { 'data-form': serveForm(file) })
        loadStylesheets()

        launcher(element).dispatchEvent(new Event('focus'))
        await vi.waitFor(() => expect(file.loads).toHaveLength(1))
        await settled()

        expect(alert(element)).toBe('')
        expect(launcher(element).textContent).toBe('Report an issue')
    })

    it('files the report under the address at the moment of the click', async () => {
        const file = standInForm()
        const element = put(NAME, printed(formConfig()), { 'data-form': serveForm(file) })
        loadStylesheets()

        window.history.pushState(null, '', '/orders/7?tab=items')
        launcher(element).click()
        window.history.pushState(null, '', '/customers')
        loadStylesheets()
        await vi.waitFor(() => expect(file.shown).toHaveLength(1))
        expect(file.shown[0]?.page).toEqual({ url: 'http://localhost/orders/7?tab=items', component: undefined })

        file.shown[0]?.onClose()
        launcher(element).click()
        await settled()
        expect(file.shown[2]?.page).toEqual({ url: 'http://localhost/customers', component: undefined })
    })

    it('tells the page that a report was sent', async () => {
        const file = standInForm()
        const element = put(NAME, printed(formConfig()), { 'data-form': serveForm(file) })
        loadStylesheets()
        const sent = vi.fn()
        document.addEventListener('feedback-board:sent', sent, { once: true })

        launcher(element).click()
        loadStylesheets()
        await vi.waitFor(() => expect(file.shown).toHaveLength(1))
        file.shown[0]?.onSent?.({ id: 42, url: '', attachments: { url: '', max_files: 1, open_until: '' } })

        expect((sent.mock.calls[0]?.[0] as CustomEvent).detail).toEqual({ id: 42 })
    })
})
