import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import '../../../ui/elements/button'
import { formConfig, reportsConfig } from '../react/helpers'
import { dialogHosts, links, loadStylesheets, printed, put, rootOf, serveForm, settled, standInForm, visible } from './helpers'

const NAME = 'feedback-board-button'

function label(element: HTMLElement): string | null {
    return rootOf(element).querySelector('.fb-launcher__label')?.textContent ?? null
}

function wrapper(host: Element | null | undefined): Element {
    const found = rootOf(host ?? null).querySelector('.fb-root')
    if (found === null) throw new Error('There is no .fb-root.')

    return found
}

function around(className: string, parent: Element = document.body): HTMLElement {
    const element = document.createElement('section')
    element.className = className
    parent.append(element)

    return element
}

async function opened(parent: Element = document.body, config = formConfig()) {
    const file = standInForm()
    const element = put(NAME, printed(config), { 'data-form': serveForm(file) }, parent)
    loadStylesheets()
    rootOf(element).querySelector<HTMLElement>('.fb-launcher')?.click()
    loadStylesheets()
    await vi.waitFor(() => expect(file.shown).toHaveLength(1))

    return { element, file, dialogs: dialogHosts()[0] as HTMLElement }
}

beforeEach(() => {
    document.body.innerHTML = '<main></main>'
})

afterEach(async () => {
    document.documentElement.className = ''
    document.body.replaceChildren()
    await settled()
    vi.restoreAllMocks()
})

describe('the configuration child', () => {
    it('may come after the element, in pieces, as a parser adds it', async () => {
        const element = put(NAME, '')
        const text = JSON.stringify(formConfig())
        const script = document.createElement('script')
        script.type = 'application/json'

        element.append(script)
        await settled()
        script.append(text.slice(0, 900))
        await settled()
        expect(label(element)).toBeNull()

        script.append(text.slice(900))
        await settled()
        expect(label(element)).toBe('Report an issue')
    })

    it('is taken again when the server prints another one', async () => {
        const element = put(NAME, printed(formConfig()))
        loadStylesheets()
        const button = rootOf(element).querySelector('.fb-launcher')

        const text = element.querySelector('script')?.firstChild as Text
        text.data = JSON.stringify(formConfig({ dir: 'rtl', strings: { ...formConfig().strings, launcher: 'بلّغ عن مشكلة' } }))
        await settled()
        expect(label(element)).toBe('بلّغ عن مشكلة')
        expect(wrapper(element).firstElementChild?.getAttribute('dir')).toBe('rtl')
        expect(rootOf(element).querySelector('.fb-launcher')).toBe(button)

        element.innerHTML = printed(reportsConfig())
        await settled()
        expect(label(element)).toBe('My reports')
        expect(rootOf(element).querySelectorAll('.fb-launcher')).toHaveLength(1)

        element.replaceChildren()
        await settled()
        expect(label(element)).toBeNull()
    })

    it('brings its own stylesheet, and the one before it goes', async () => {
        const element = put(NAME, printed(formConfig()))
        loadStylesheets()

        const config = formConfig()
        element.innerHTML = printed({ ...config, urls: { ...config.urls, stylesheet: 'http://localhost/feedback-board/assets/stylesheet?id=next' } })
        await settled()
        expect(links(rootOf(element)).map((link) => link.href)).toEqual(['http://localhost/feedback-board/assets/stylesheet?id=next'])
        expect(visible(element)).toBe(false)

        loadStylesheets()
        expect(visible(element)).toBe(true)
    })
})

describe('an element that is moved or taken out', () => {
    it('stays as it is when it is moved, and loads the stylesheet that went out with it again', async () => {
        const element = put(NAME, printed(formConfig()))
        loadStylesheets()
        const button = rootOf(element).querySelector('.fb-launcher')

        document.querySelector('main')?.append(element)
        expect(visible(element)).toBe(false)
        expect(links(rootOf(element))).toHaveLength(1)
        loadStylesheets()
        await settled()

        expect(visible(element)).toBe(true)
        expect(rootOf(element).querySelector('.fb-launcher')).toBe(button)
        expect(rootOf(element).querySelectorAll('.fb-root')).toHaveLength(1)
    })

    it('keeps an open form when it is moved, also into a new body', async () => {
        const { element, file, dialogs } = await opened()

        document.querySelector('main')?.append(element)
        await settled()
        expect(dialogHosts()).toEqual([dialogs])

        const body = document.createElement('body')
        document.body.replaceWith(body)
        body.append(element)
        expect(dialogs.parentElement).toBe(body)
        expect(visible(dialogs)).toBe(false)
        loadStylesheets()
        await settled()

        expect(dialogHosts()).toEqual([dialogs])
        expect(visible(dialogs)).toBe(true)
        expect(file.unmounted).toBe(0)
        expect(file.shown).toHaveLength(1)
    })

    it('leaves nothing behind when it is taken out, and starts afresh when it comes back later', async () => {
        const add = vi.spyOn(document, 'addEventListener')
        const remove = vi.spyOn(document, 'removeEventListener')
        const { element, file } = await opened()
        const observed = vi.spyOn(MutationObserver.prototype, 'disconnect')

        element.remove()
        await settled()

        expect(dialogHosts()).toEqual([])
        expect(file.unmounted).toBe(1)
        expect(observed).toHaveBeenCalled()
        expect(add.mock.calls.length).toBeGreaterThan(0)
        for (const [type, listener] of add.mock.calls) expect(remove.mock.calls.some((call) => call[0] === type && call[1] === listener)).toBe(true)

        document.body.append(element)
        loadStylesheets()
        expect(label(element)).toBe('Report an issue')
        const button = rootOf(element).querySelector<HTMLElement>('.fb-launcher')
        expect(button?.getAttribute('aria-expanded')).toBe('false')
        button?.click()
        loadStylesheets()
        await vi.waitFor(() => expect(file.shown).toHaveLength(2))
        expect(dialogHosts()).toHaveLength(1)
        expect(file.places).toHaveLength(2)
    })

    it('does not open a form that arrives after it was taken out', async () => {
        const file = standInForm()
        const element = put(NAME, printed(formConfig()), { 'data-form': serveForm(file) })
        loadStylesheets()
        rootOf(element).querySelector<HTMLElement>('.fb-launcher')?.click()
        element.remove()

        await vi.waitFor(() => expect(file.loads).toHaveLength(1))
        await settled()
        expect(file.shown).toEqual([])
        expect(dialogHosts()).toEqual([])
    })

    it('puts the place of the dialogs back when a morph of the page takes it out', async () => {
        const { element, dialogs } = await opened()

        dialogs.remove()
        await settled()
        expect(dialogHosts()).toEqual([dialogs])

        element.remove()
        await settled()
        expect(dialogHosts()).toEqual([])
    })

    it('drops the place of the dialogs that a page kept as HTML brings back', async () => {
        const { element } = await opened()
        const html = document.body.innerHTML
        element.remove()
        await settled()

        document.body.innerHTML = html
        await settled()

        expect(document.querySelectorAll(NAME)).toHaveLength(1)
        expect(dialogHosts()).toEqual([])
    })
})

describe('a page that is kept as HTML and comes back', () => {
    /** Livewire brings back what was on <html> as well. */
    async function comeBack(): Promise<string> {
        document.documentElement.style.cssText = 'overflow: hidden; padding-right: 15px'
        await settled()
        const { innerHTML } = document.body
        document.body.innerHTML = innerHTML
        const { cssText } = document.documentElement.style
        document.documentElement.removeAttribute('style')

        return cssText
    }

    it('scrolls again when it was left with an open dialog', async () => {
        await opened()

        expect(await comeBack()).toBe('')
    })

    it('stays locked when something else had locked it', async () => {
        const { file } = await opened()
        file.shown[0]?.onClose()

        expect(await comeBack()).toBe('overflow: hidden; padding-right: 15px;')
    })

    it('brings back no inline style of ours, which a content policy would refuse', async () => {
        await opened()

        expect(document.body.querySelectorAll('[style]')).toHaveLength(0)
    })
})

describe('the theme "class"', () => {
    it('is dark below an ancestor with the class dark, in both shadow roots', async () => {
        const outer = around('app')
        const inner = around('', outer)
        const { element, dialogs } = await opened(inner)
        const wrappers = [wrapper(element), wrapper(dialogs)]
        const dark = () => wrappers.map((found) => found.classList.contains('dark'))
        expect(dark()).toEqual([false, false])

        outer.classList.add('dark')
        await settled()
        expect(dark()).toEqual([true, true])

        outer.classList.remove('dark')
        document.documentElement.classList.add('dark')
        await settled()
        expect(dark()).toEqual([true, true])

        document.documentElement.classList.remove('dark')
        await settled()
        expect(dark()).toEqual([false, false])
        expect(wrappers.map((found) => found.firstElementChild?.getAttribute('data-fb-theme'))).toEqual(['class', 'class'])
    })

    it('is looked up again when the element is moved', async () => {
        const night = around('dark')
        const element = put(NAME, printed(formConfig()))
        expect(wrapper(element).classList.contains('dark')).toBe(false)

        night.append(element)
        expect(wrapper(element).classList.contains('dark')).toBe(true)

        night.className = ''
        await settled()
        expect(wrapper(element).classList.contains('dark')).toBe(false)

        document.body.append(element)
        night.className = 'dark'
        await settled()
        expect(wrapper(element).classList.contains('dark')).toBe(false)
    })

    it('looks out of the shadow root of a component around it', async () => {
        const component = around('')
        const shell = component.attachShadow({ mode: 'open' })
        const place = document.createElement('div')
        shell.append(place)
        const element = put(NAME, printed(formConfig()), {}, place)

        component.classList.add('dark')
        await settled()
        expect(wrapper(element).classList.contains('dark')).toBe(true)
    })

    it.each(['light', 'dark', 'system'] as const)('is the only one the element looks at: %s', (theme) => {
        document.documentElement.classList.add('dark')
        const element = put(NAME, printed(formConfig({ theme })))

        expect(wrapper(element).classList.contains('dark')).toBe(false)
        expect(wrapper(element).firstElementChild?.getAttribute('data-fb-theme')).toBe(theme)
    })
})

describe('the place of the dialogs', () => {
    it('is the last child of the page, without a box of its own', async () => {
        const { dialogs } = await opened()

        expect(document.body.lastElementChild).toBe(dialogs)
        expect(dialogs.className).toBe('fb-scope')
        expect(getComputedStyle(dialogs).display).toBe('contents')
        expect(getComputedStyle(wrapper(dialogs)).position).toBe('absolute')
        expect(wrapper(dialogs).firstElementChild?.getAttribute('dir')).toBe('ltr')
    })

    it('gets the colours, the radius, the font and the level the button has', async () => {
        const style = document.createElement('style')
        style.textContent = '.brand { --fb-accent: teal; --fb-accent-hover: navy; --fb-accent-contrast: white; --fb-radius: 2px; --fb-font: Inter; --fb-z: 40; font-family: Georgia }'
        document.head.append(style)
        const brand = around('brand')
        const { element, file, dialogs } = await opened(brand)
        const names = ['--fb-accent', '--fb-accent-hover', '--fb-accent-contrast', '--fb-radius', '--fb-font', '--fb-z', 'font-family']
        const values = () => names.map((name) => getComputedStyle(wrapper(dialogs).firstElementChild as Element).getPropertyValue(name))
        await settled()
        expect(values()).toEqual(['teal', 'navy', 'white', '2px', 'Inter', '40', 'Georgia'])

        file.shown[0]?.onClose()
        style.textContent = '.brand { --fb-accent: crimson; font-family: Georgia }'
        rootOf(element).querySelector<HTMLElement>('.fb-launcher')?.click()
        await settled()
        expect(values()).toEqual(['crimson', '', '', '', '', '', 'Georgia'])
        style.remove()
    })

    it('is not locked by what a dialog of the page did to it before', async () => {
        const { element, file, dialogs } = await opened()
        file.shown[0]?.onClose()
        dialogs.setAttribute('inert', '')
        dialogs.setAttribute('aria-hidden', 'true')

        rootOf(element).querySelector<HTMLElement>('.fb-launcher')?.click()
        expect(file.shown[2]?.open).toBe(true)
        expect(dialogs.hasAttribute('inert')).toBe(false)
        expect(dialogs.hasAttribute('aria-hidden')).toBe(false)

        // A dialog the page opens above the form may lock it.
        dialogs.setAttribute('inert', '')
        await settled()
        expect(dialogs.hasAttribute('inert')).toBe(true)
    })
})

describe('keys', () => {
    it.each(['keydown', 'keypress', 'keyup'])('keeps a %s that starts in a field from the shortcuts of the page', async (type) => {
        const { element, dialogs } = await opened()
        const heard = vi.fn()
        document.addEventListener(type, heard)

        for (const host of [element, dialogs]) {
            const root = rootOf(host)
            const inside = vi.fn()
            root.addEventListener(type, inside)
            for (const name of ['input', 'textarea', 'select']) {
                const field = document.createElement(name)
                root.querySelector('.fb-scope')?.append(field)
                field.dispatchEvent(new KeyboardEvent(type, { key: 'k', bubbles: true, composed: true }))
            }
            expect(inside).toHaveBeenCalledTimes(3)
        }
        expect(heard).not.toHaveBeenCalled()

        rootOf(element).querySelector('.fb-launcher')?.dispatchEvent(new KeyboardEvent(type, { key: 'k', bubbles: true, composed: true }))
        expect(heard).toHaveBeenCalledTimes(1)
        document.removeEventListener(type, heard)
    })
})
