interface Page {
    component: string
    props: Readonly<Record<string, unknown>>
    url: string
}

interface Visit {
    method: string
    completed?: boolean
}

const EVENTS = ['before', 'start', 'navigate', 'clientVisit', 'success', 'finish'].map((name) => `inertia:${name}`)

/** The page the document came with, as long as it is the one on the screen. */
function firstPage(): Page | null {
    const printed =
        document.querySelector('script[data-page][type="application/json"]')?.textContent ?? document.querySelector('[data-page^="{"]')?.getAttribute('data-page')
    try {
        const page = JSON.parse(printed ?? '') as Page

        return new URL(page.url, window.location.href).pathname === window.location.pathname ? page : null
    } catch {
        return null
    }
}

/** Follows the pages of an Inertia app. Its layout is drawn once, so a sign-in or a sign-out never reaches what the server printed there. */
export class InertiaPages {
    readonly #decide: (config: unknown) => void
    readonly #ask: () => void
    #page: Page | null = null
    /** The component a visit that may have signed somebody in or out began on. */
    #left: { component: string | undefined } | null = null

    /** `decide` gets the page's own prop, `ask` is called when the page has none and the user may be another one. */
    constructor(decide: (config: unknown) => void, ask: () => void) {
        this.#decide = decide
        this.#ask = ask
    }

    /** The one on the screen. Inertia 2 tells nobody about `router.replace()`, but both versions write the page into the history. */
    get component(): string | undefined {
        const stored: unknown = window.history.state?.page?.component

        return typeof stored === 'string' ? stored : this.#latest
    }

    /** The one of the last event. */
    get #latest(): string | undefined {
        return (this.#page ?? firstPage())?.component
    }

    follow(): void {
        for (const name of EVENTS) document.addEventListener(name, this)
    }

    leave(): void {
        for (const name of EVENTS) document.removeEventListener(name, this)
    }

    handleEvent({ type, detail }: CustomEvent<{ page: Page } | { visit: Visit }>): void {
        if ('page' in detail) this.#arrive(detail.page)
        else if (type === 'inertia:finish') this.#finish(detail.visit)
        // An instant visit shows its page between "before" and "start".
        else if (detail.visit.method !== 'get') this.#left ??= { component: this.#latest }
    }

    #arrive(page: Page): void {
        this.#page = page
        if ('feedbackBoard' in page.props) this.#decide(page.props['feedbackBoard'])
    }

    #finish({ method, completed }: Visit): void {
        if (this.#left === null) return
        if (this.#left.component !== this.#latest) {
            this.#left = null
            if (this.#page === null || !('feedbackBoard' in this.#page.props)) this.#ask()
        } else if (method !== 'get' && completed !== false) {
            // Cut off by another visit, which may be its redirect, it goes on with that one.
            this.#left = null
        }
    }
}
