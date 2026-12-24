import { isSignedOut } from '../core/errors'
import { LAUNCHER_ICONS } from '../core/icons'
import { loadButtonConfig } from '../core/screens'
import type { FormConfig, ReportConfig } from '../core/types'
import type { ReportPage } from '../react/ReportSheet'
import { ConfiguredElement, define } from './element'
import type { mountForm, MountedForm } from './form'
import { InertiaPages } from './inertia'

const REFRESH = 'feedback-board:refresh'
const SVG = 'http://www.w3.org/2000/svg'
const ICON = {
    'class': 'fb-icon fb-launcher__icon',
    'viewBox': '0 0 24 24',
    'fill': 'none',
    'stroke': 'currentColor',
    'stroke-width': '1.5',
    'stroke-linecap': 'round',
    'stroke-linejoin': 'round',
    'aria-hidden': 'true',
}

type Attributes = Readonly<Record<string, string>>

function make<Made extends Element>(element: Made, attributes: Attributes, ...children: Element[]): Made {
    for (const [name, value] of Object.entries(attributes)) element.setAttribute(name, value)
    element.append(...children)

    return element
}

function launcher<Tag extends 'a' | 'button'>(tag: Tag, icon: keyof typeof LAUNCHER_ICONS, attributes: Attributes = {}): { element: HTMLElementTagNameMap[Tag]; label: Element } {
    const path = make(document.createElementNS(SVG, 'path'), { d: LAUNCHER_ICONS[icon] })
    const label = make(document.createElement('span'), { class: 'fb-launcher__label' })
    const parts = [make(document.createElementNS(SVG, 'svg'), ICON, path), label]

    return { element: make(document.createElement(tag), { ...attributes, class: 'fb-launcher', part: 'launcher' }, ...parts), label }
}

/** Writes only what is new: a live region speaks whenever it is written. */
function write(element: Element, text: string): void {
    if (element.textContent !== text) element.textContent = text
}

/** The person a form is for, as its address names them. The link is the same for everybody. */
function userOf(config: ReportConfig | null): string | null | undefined {
    return config?.access === 'form' ? new URL(config.urls.reports, document.baseURI).searchParams.get('user') : config?.access
}

class ButtonElement extends ConfiguredElement<ReportConfig> {
    readonly #button = launcher('button', 'chat-bubble-oval-left-ellipsis', { 'type': 'button', 'aria-haspopup': 'dialog' })
    readonly #link = launcher('a', 'chat-bubble-left-right')
    readonly #alert = make(document.createElement('span'), { class: 'fb-sr-only', role: 'alert' })

    #file: Promise<void> | null = null
    #failures = 0
    #mountForm: typeof mountForm | null = null
    #form: MountedForm | null = null
    #isOpen = false
    /** The page that a click wants to report about, until the form shows. */
    #wanted: ReportPage | null = null
    #failed = false

    #question = 0
    readonly #refresh = (): void => void this.#ask()
    readonly #returned = ({ persisted }: PageTransitionEvent): void => {
        if (persisted) void this.#ask(true)
    }
    readonly #pages = new InertiaPages((config) => this.take(config), this.#refresh)

    constructor() {
        super()
        const { element } = this.#button
        element.addEventListener('click', () => this.#press())
        for (const type of ['pointerenter', 'focus']) element.addEventListener(type, () => void this.#load().catch(() => undefined))
    }

    override connectedCallback(): void {
        super.connectedCallback()
        this.#pages.follow()
        document.addEventListener(REFRESH, this.#refresh)
        window.addEventListener('pageshow', this.#returned)
    }

    protected override release(): void {
        this.#pages.leave()
        document.removeEventListener(REFRESH, this.#refresh)
        window.removeEventListener('pageshow', this.#returned)
        this.#drop()
    }

    #drop(): void {
        this.#form?.unmount()
        this.#form = this.#wanted = null
        this.#isOpen = false
        this.draw()
    }

    protected override take(config: unknown): void {
        // Whatever is still being asked is older than this.
        this.#question++
        super.take(config)
    }

    protected override draw(): void {
        const { config } = this
        if (config?.access === 'form') {
            if (this.#wanted !== null) this.#open(config, this.#wanted)
            const { element, label } = this.#button
            const { strings } = config
            write(label, this.#failed ? strings.load_failed : strings.launcher)
            write(this.#alert, this.#failed ? strings.load_failed : '')
            element.classList.toggle('fb-launcher--failed', this.#failed)
            element.setAttribute('aria-busy', String(this.#wanted !== null))
            element.setAttribute('aria-expanded', String(this.#isOpen))
            this.#place(element, this.#alert)

            return
        }

        this.#wanted = null
        if (config?.access === 'reports') {
            const { element, label } = this.#link
            element.href = config.urls.my_reports
            write(label, config.strings.my_reports)
            this.#place(element)
        } else {
            this.#place()
        }
    }

    /** What is there already stays: a button that is taken out loses the focus. */
    #place(...elements: Element[]): void {
        const { scope } = this.frame
        if (scope.firstChild !== (elements[0] ?? null)) scope.replaceChildren(...elements)
    }

    #press(): void {
        if (this.#isOpen || this.#wanted !== null) return

        this.#wanted = { url: window.location.href, component: this.#pages.component }
        this.#failed = false
        this.#load().catch(() => {
            this.#failed = this.#wanted !== null
            this.#wanted = null
            this.draw()
        })
        this.draw()
    }

    #load(): Promise<void> {
        const address = new URL(this.dataset['form'] ?? '', document.baseURI)
        // A browser may keep the failure of an address as long as the page lives.
        if (this.#failures > 0) address.searchParams.set('retry', String(this.#failures))

        return (this.#file ??= import(/* @vite-ignore */ address.href).then(
            (file: { mountForm: typeof mountForm }) => {
                this.#mountForm = file.mountForm
                this.#failed = false
                this.draw()
            },
            (error: unknown) => {
                this.#file = null
                this.#failures++
                throw error
            },
        ))
    }

    /** Waits for the file and for the stylesheet: nothing that is hidden can take the focus. */
    #open(config: FormConfig, page: ReportPage): void {
        const { host, ready, scope } = this.dialogs(config)
        if (this.#mountForm === null || !ready) return

        // A dialog of the page shuts out what is beside it when it opens. This one opens above it.
        for (const lock of ['inert', 'aria-hidden']) host.removeAttribute(lock)
        this.#wanted = null
        this.#isOpen = true
        const form = (this.#form ??= this.#mountForm(scope))
        // It keeps this configuration while it is open, whatever the button gets meanwhile.
        const sheet = {
            config,
            page,
            opener: { current: this.#button.element },
            onClose: () => {
                this.#isOpen = false
                form.render({ ...sheet, open: false })
                this.draw()
            },
            onSent: ({ id }: { id: number }) => document.dispatchEvent(new CustomEvent('feedback-board:sent', { detail: { id } })),
        }
        form.render({ ...sheet, open: true })
    }

    /** `isBack`: the browser brought the page back as it was left, for somebody else or for nobody by now. */
    async #ask(isBack = false): Promise<void> {
        const address = this.dataset['config']
        if (!address) return

        const question = ++this.#question
        const user = userOf(this.config)
        let config: ReportConfig | null = null
        try {
            config = await loadButtonConfig(address)
        } catch (error) {
            // Nobody is signed in. After any other failure the button stays as it is.
            if (!isSignedOut(error)) return
        }
        if (isBack) {
            // Who comes back to their own page finds everything as they left it.
            if (userOf(config) === user) return
            this.#drop()
        }
        if (question === this.#question) this.take(config)
    }
}

define('feedback-board-button', ButtonElement)
