import { addStylesheet } from '../core/stylesheet'
import type { Theme } from '../core/types'

/** What every configuration says about how it is drawn. */
export interface Look {
    theme: Theme
    dir: 'ltr' | 'rtl'
    locale?: string
    urls: { stylesheet: string }
    strings: object
}

/** Outside the shadow root the event would come from the element, and a one-key shortcut of the page would take it. */
function keepInside(event: Event): void {
    if (event.target instanceof Element && event.target.matches('input, select, textarea, [contenteditable]')) event.stopPropagation()
}

/** The shadow root an element draws in: the stylesheet, then `.fb-root > .fb-scope`, hidden until the stylesheet has loaded or failed. */
export class Frame {
    readonly host: HTMLElement
    readonly wrapper = document.createElement('div')
    readonly scope = document.createElement('div')
    readonly root: ShadowRoot
    readonly #onReady: () => void
    #stylesheet = ''
    #stopWaiting: () => void = () => undefined

    constructor(host: HTMLElement, onReady: () => void) {
        this.host = host
        this.#onReady = onReady
        this.root = host.attachShadow({ mode: 'open' })
        this.wrapper.className = 'fb-root'
        this.wrapper.hidden = true
        this.scope.className = 'fb-scope'
        this.wrapper.append(this.scope)
        this.root.append(this.wrapper)
        for (const type of ['keydown', 'keypress', 'keyup']) this.root.addEventListener(type, keepInside)
    }

    get ready(): boolean {
        return !this.wrapper.hidden
    }

    dress({ theme, dir, locale, urls }: Look): void {
        this.scope.dataset['fbTheme'] = theme
        this.scope.dir = dir
        if (locale !== undefined) this.scope.lang = locale.replace(/_/g, '-')
        if (urls.stylesheet !== this.#stylesheet) this.#load(urls.stylesheet)
    }

    /** `dark` is what the page around the element says; only the theme `class` follows it. */
    paint(dark: boolean): void {
        this.wrapper.classList.toggle('dark', dark && this.scope.dataset['fbTheme'] === 'class')
    }

    /** A link that was out of the page has lost its styles, and gets them again only after a while. */
    reload(): void {
        if (this.#stylesheet !== '') this.#load(this.#stylesheet)
    }

    #load(stylesheet: string): void {
        this.#stopWaiting()
        this.root.querySelector('link')?.remove()
        this.wrapper.hidden = true
        this.#stylesheet = stylesheet
        this.#stopWaiting = addStylesheet(this.root, stylesheet, () => {
            this.wrapper.hidden = false
            this.#onReady()
        })
    }
}
