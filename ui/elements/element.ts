import { Frame } from './frame'
import type { Look } from './frame'

const DIALOGS = 'feedback-board-dialogs'
const CONFIG = 'script[type="application/json"]'
const TOKENS = ['--fb-accent', '--fb-accent-hover', '--fb-accent-contrast', '--fb-radius', '--fb-font', '--fb-z']
/** No box in the layout of the page, so its rules for the children of <body> can neither clip nor stack a dialog. */
const NO_BOX = ':host{display:contents!important}.fb-root{position:absolute}'

/** The page may have this file twice, or an older version of it as well: the first one stays. */
export function define(name: string, element: CustomElementConstructor): void {
    if (customElements.get(name) === undefined) customElements.define(name, element)
}

/** The second host, at the end of the page. */
class Dialogs extends HTMLElement {
    connectedCallback(): void {
        if (this.shadowRoot !== null) return

        // A page that was kept as HTML brings it back without an owner, and locked if a dialog was open.
        this.remove()
        if (this.hasAttribute('open')) Object.assign(document.documentElement.style, { overflow: '', paddingRight: '' })
    }

    disconnectedCallback(): void {
        this.dispatchEvent(new Event('removed'))
    }
}

/** An element and everything around it, out of shadow roots too. */
function lineage(element: Element): Element[] {
    const found: Element[] = []
    let next: Element | null = element
    while (next !== null) {
        found.push(next)
        next = next.parentNode instanceof ShadowRoot ? next.parentNode.host : next.parentElement
    }

    return found
}

function parse(printed: string): unknown {
    try {
        return JSON.parse(printed)
    } catch {
        return null
    }
}

function isUsable<Config extends Look>(config: unknown): config is Config {
    const { urls, strings } = (config ?? {}) as Partial<Look>

    return typeof urls?.stylesheet === 'string' && strings instanceof Object
}

/** An element that draws its configuration, the JSON inside it, in a shadow root. It never touches what the server printed. */
export abstract class ConfiguredElement<Config extends Look> extends HTMLElement {
    protected config: Config | null = null
    protected readonly frame = new Frame(this, () => {
        this.#paint()
        this.draw()
    })
    #dialogs: Frame | null = null
    #printed: string | null = null
    readonly #observer = new MutationObserver(() => this.#sync())

    /** Brings the page in line with the state. Called after every change, also while a frame is not ready. */
    protected abstract draw(): void

    /** The element is gone for good: gives back everything it holds outside itself. */
    protected abstract release(): void

    /** Runs again when the element was moved: other ancestors, perhaps another body. */
    connectedCallback(): void {
        this.#observer.disconnect()
        for (const element of lineage(this)) this.#observer.observe(element, { attributeFilter: ['class'] })
        this.#observer.observe(this, { attributeFilter: ['class'], childList: true, characterData: true, subtree: true })
        this.frame.reload()
        this.#placeDialogs()
        this.#sync()
    }

    disconnectedCallback(): void {
        // A move takes the element out and puts it back at once.
        setTimeout(() => {
            if (this.isConnected) return
            this.#observer.disconnect()
            this.release()
            this.#dialogs?.host.remove()
        })
    }

    protected take(config: unknown): void {
        this.config = isUsable<Config>(config) ? config : null
        if (this.config !== null) this.frame.dress(this.config)
        this.#paint()
        this.draw()
    }

    /** Where dialogs are drawn: a transformed or stacked ancestor of the element would clip them. */
    protected dialogs(look: Look): Frame {
        if (this.#dialogs === null) {
            const host = document.createElement(DIALOGS)
            host.className = 'fb-scope'
            // Morphing a page takes out what the server did not print.
            host.addEventListener('removed', () => setTimeout(() => this.#placeDialogs()))
            this.#dialogs = new Frame(host, () => this.draw())
            // Not an inline style: that comes back with a page that is kept as HTML, and a content policy refuses it.
            const sheet = new CSSStyleSheet()
            sheet.replaceSync(NO_BOX)
            this.#dialogs.root.adoptedStyleSheets = [sheet]
        }
        this.#placeDialogs()
        this.#dialogs.dress(look)

        return this.#dialogs
    }

    #placeDialogs(): void {
        if (this.#dialogs === null || !this.isConnected) return
        this.#observer.observe(this.#dialogs.scope, { childList: true })
        if (this.#dialogs.host.isConnected) return
        document.body.append(this.#dialogs.host)
        this.#dialogs.reload()
    }

    /** Runs when the configuration or a class around the element has changed, and when a dialog was drawn. */
    #sync(): void {
        const printed = this.querySelector(CONFIG)?.textContent ?? ''
        if (printed === this.#printed) {
            this.#paint()
        } else {
            this.#printed = printed
            this.take(parse(printed))
        }
    }

    #paint(): void {
        const dark = lineage(this).some(({ classList }) => classList.contains('dark'))
        this.frame.paint(dark)
        if (this.#dialogs === null) return

        this.#dialogs.paint(dark)
        this.#dialogs.host.toggleAttribute('open', this.#dialogs.scope.hasChildNodes())
        // Without its stylesheet a standalone screen does not have its own font.
        if (!this.frame.ready) return

        const computed = getComputedStyle(this.frame.scope.querySelector('.fb-standalone') ?? this.frame.wrapper)
        const font = Array.from(computed).filter((name) => name.includes('font'))
        for (const name of [...TOKENS, ...font]) this.#dialogs.wrapper.style.setProperty(name, computed.getPropertyValue(name))
    }
}

define(DIALOGS, Dialogs)
