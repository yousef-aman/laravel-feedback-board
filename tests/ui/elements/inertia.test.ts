// @vitest-environment-options {"url": "http://localhost/orders?status=open"}
import { afterEach, describe, expect, it, vi } from 'vitest'
import type { ReportPage } from '../../../ui/react/ReportSheet'
import '../../../ui/elements/button'
import { answer, fakeFetch, showPage } from '../core/fakes'
import { formConfig, reportsConfig } from '../react/helpers'
import { dialogHosts, loadStylesheets, printed, put, rootOf, serveForm, settled, standInForm } from './helpers'

const NAME = 'feedback-board-button'
const CONFIG_URL = 'http://localhost/feedback-board/api/v1/config?lang=en'

type Props = Record<string, unknown>

function fire(name: string, detail: object): void {
    document.dispatchEvent(new CustomEvent(name, { detail }))
}

function show(component: string, props: Props = {}, name = 'inertia:navigate'): void {
    fire(name, { page: { component, props, url: '/' } })
}

/** A visit as Inertia tells about it; without a component it ends where it began. */
function visit(method: string, component: string | null, props: Props = {}, outcome: object = { completed: true, cancelled: false, interrupted: false }): void {
    fire('inertia:before', { visit: { method } })
    fire('inertia:start', { visit: { method } })
    if (component !== null) {
        show(component, props)
        show(component, props, 'inertia:success')
    }
    fire('inertia:finish', { visit: { method, ...outcome } })
}

function guest(attributes: Record<string, string> = { 'data-config': CONFIG_URL }): HTMLElement {
    return put(NAME, '', attributes)
}

function label(element: HTMLElement): string | null {
    return rootOf(element).querySelector('.fb-launcher__label')?.textContent ?? null
}

function firstPage(page: object, older = false, name = 'app'): void {
    if (older) {
        const app = document.createElement('div')
        app.id = name
        app.dataset['page'] = JSON.stringify(page)
        document.body.append(app)

        return
    }
    const script = document.createElement('script')
    script.type = 'application/json'
    script.dataset['page'] = name
    script.textContent = JSON.stringify(page)
    document.body.append(script)
}

/** Clicks the button and gives the page the report is about. */
async function reportedPage(first = () => {}): Promise<ReportPage | undefined> {
    const file = standInForm()
    const element = put(NAME, printed(formConfig()), { 'data-form': serveForm(file) })
    loadStylesheets()
    first()
    rootOf(element).querySelector<HTMLElement>('.fb-launcher')?.click()
    loadStylesheets()
    await vi.waitFor(() => expect(file.shown).toHaveLength(1))

    return file.shown[0]?.page
}

afterEach(async () => {
    document.body.replaceChildren()
    await settled()
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/orders?status=open')
})

describe('the component of the page', () => {
    it.each([
        ['a script', false, 'app'],
        ["the app's element, in older versions", true, 'app'],
        ['a script of an app with a name of its own', false, 'shop'],
        ['the element of an app with a name of its own', true, 'shop'],
    ])('comes from the first page: %s', async (_, older, name) => {
        document.body.innerHTML = '<a data-page="2">Next</a>'
        firstPage({ component: 'orders/index', props: {}, url: '/orders?status=open' }, older, name)

        expect(await reportedPage()).toEqual({ url: 'http://localhost/orders?status=open', component: 'orders/index' })
    })

    it('comes from the last visit after that', async () => {
        firstPage({ component: 'orders/index', props: {}, url: '/orders?status=open' })
        const element = put(NAME, '')
        show('orders/show')
        element.remove()
        const file = standInForm()
        document.body.append(element)
        element.innerHTML = printed(formConfig())
        element.dataset['form'] = serveForm(file)
        await settled()
        loadStylesheets()

        rootOf(element).querySelector<HTMLElement>('.fb-launcher')?.click()
        show('customers/index')
        loadStylesheets()
        await vi.waitFor(() => expect(file.shown).toHaveLength(1))

        expect(file.shown[0]?.page?.component).toBe('orders/show')
    })

    it.each(['inertia:navigate', 'inertia:clientVisit', 'inertia:success'])('comes from the page that %s brings', async (name) => {
        firstPage({ component: 'orders/index', props: {}, url: '/orders?status=open' })

        expect((await reportedPage(() => show('orders/draft', {}, name)))?.component).toBe('orders/draft')
    })

    it('comes from the history, which also has a page that came without an event', async () => {
        window.history.replaceState({ page: { component: 'orders/draft', props: {}, url: '/orders?status=open' } }, '')

        expect((await reportedPage(() => show('orders/index')))?.component).toBe('orders/draft')
    })

    it.each([
        ['is encrypted', { page: new ArrayBuffer(8) }],
        ['is not of Inertia', { page: 2 }],
        ['is no object', 7],
    ])('comes from the last visit when the entry of the history %s', async (_, entry) => {
        window.history.replaceState(entry, '')

        expect((await reportedPage(() => show('orders/show')))?.component).toBe('orders/show')
    })

    it.each([
        ['there is no such page', null],
        ['the app has moved on since', { component: 'dashboard', props: {}, url: '/dashboard' }],
        ['it cannot be read', 'orders'],
    ])('is left out when %s', async (_, page) => {
        if (page !== null) firstPage(page as object)

        expect(await reportedPage()).toEqual({ url: 'http://localhost/orders?status=open', component: undefined })
    })
})

describe('the prop feedbackBoard', () => {
    it.each(['inertia:navigate', 'inertia:clientVisit', 'inertia:success'])('decides on %s, null included', async (name) => {
        const sent = fakeFetch(answer(200, { data: formConfig() }))
        const element = guest()
        await settled()
        expect(label(element)).toBeNull()

        show('dashboard', { feedbackBoard: formConfig() }, name)
        expect(label(element)).toBe('Report an issue')
        show('dashboard', { feedbackBoard: reportsConfig() }, name)
        expect(label(element)).toBe('My reports')
        show('welcome', { feedbackBoard: null }, name)
        expect(label(element)).toBeNull()

        visit('post', 'dashboard', { feedbackBoard: formConfig() })
        await settled()
        expect(label(element)).toBe('Report an issue')
        expect(sent).toEqual([])
    })

    it('shows nothing when it is something else', () => {
        const element = guest()

        show('dashboard', { feedbackBoard: 'yes' })

        expect(label(element)).toBeNull()
    })
})

describe('without the prop', () => {
    it('asks after a visit that was not a GET and ended on another component', async () => {
        const sent = fakeFetch(answer(200, { data: formConfig() }))
        const element = guest()
        show('auth/login')

        visit('post', 'dashboard')
        await vi.waitFor(() => expect(label(element)).toBe('Report an issue'))

        expect(sent.map(({ url, method }) => [method, url])).toEqual([['GET', CONFIG_URL]])
    })

    it('does not ask after a GET, or when the component stays', async () => {
        const sent = fakeFetch(answer(200, { data: formConfig() }))
        guest()
        show('auth/login')

        visit('get', 'auth/register')
        visit('post', 'auth/register')
        visit('post', null)
        visit('get', 'dashboard')
        await settled()

        expect(sent).toEqual([])
    })

    it('compares with the first page before any visit', async () => {
        firstPage({ component: 'orders/index', props: {}, url: '/orders' })
        const sent = fakeFetch(answer(200, { data: formConfig() }))
        guest()

        visit('post', 'orders/index')
        await settled()
        expect(sent).toEqual([])

        visit('delete', 'dashboard')
        await settled()
        expect(sent).toHaveLength(1)
    })

    it('asks when another visit carries the redirect of the first', async () => {
        const sent = fakeFetch(answer(200, { data: formConfig() }))
        guest()
        show('auth/login')

        visit('post', null, {}, { completed: false, cancelled: false, interrupted: true })
        await settled()
        expect(sent).toEqual([])

        visit('get', 'dashboard')
        await settled()
        expect(sent).toHaveLength(1)
        visit('get', 'orders/index')
        await settled()
        expect(sent).toHaveLength(1)
    })

    it('asks when the page was swapped before the request went out', async () => {
        const sent = fakeFetch(answer(200, { data: null }))
        put(NAME, printed(formConfig()), { 'data-config': CONFIG_URL })
        show('dashboard')

        fire('inertia:before', { visit: { method: 'post' } })
        show('welcome')
        fire('inertia:start', { visit: { method: 'post' } })
        show('welcome', {}, 'inertia:success')
        fire('inertia:finish', { visit: { method: 'post', completed: true } })
        await settled()

        expect(sent).toHaveLength(1)
    })

    it('has nobody to ask without data-config', async () => {
        const sent = fakeFetch(answer(200, { data: formConfig() }))
        const element = guest({})
        show('auth/login')

        visit('post', 'dashboard')
        fire('feedback-board:refresh', {})
        await settled()

        expect(sent).toEqual([])
        expect(label(element)).toBeNull()
    })
})

describe('feedback-board:refresh', () => {
    function refresh(): void {
        document.dispatchEvent(new Event('feedback-board:refresh'))
    }

    it.each([
        ['the answer has none', answer(200, { data: null })],
        ['nobody is signed in', answer(401, { message: 'Unauthenticated.' })],
    ])('takes the button away when %s', async (_, reply) => {
        fakeFetch(reply)
        const element = put(NAME, printed(formConfig()), { 'data-config': CONFIG_URL })

        refresh()
        await settled()

        expect(label(element)).toBeNull()
    })

    it.each([
        ['the server fails', answer(500, { message: 'Server Error' })],
        ['the line is down', 'lost'],
        ['the answer is a page', answer(200, 'welcome')],
    ] as const)('keeps the button when %s', async (_, reply) => {
        fakeFetch(reply)
        const element = put(NAME, printed(formConfig()), { 'data-config': CONFIG_URL })

        refresh()
        await settled()

        expect(label(element)).toBe('Report an issue')
    })

    it('drops an answer when something newer has decided', async () => {
        fakeFetch(answer(200, { data: null }), answer(200, { data: formConfig() }))
        const element = guest()

        refresh()
        show('dashboard', { feedbackBoard: reportsConfig() })
        await settled()
        expect(label(element)).toBe('My reports')
    })

    it('does not close or change a form that is open', async () => {
        const other = formConfig({ dir: 'rtl', urls: { ...formConfig().urls, reports: 'http://localhost/feedback-board/api/v1/reports?user=8' } })
        fakeFetch(answer(200, { data: other }), answer(200, { data: null }), answer(200, { data: other }))
        const file = standInForm()
        const element = put(NAME, printed(formConfig()), { 'data-config': CONFIG_URL, 'data-form': serveForm(file) })
        loadStylesheets()
        rootOf(element).querySelector<HTMLElement>('.fb-launcher')?.click()
        loadStylesheets()
        await vi.waitFor(() => expect(file.shown).toHaveLength(1))
        const scope = rootOf(dialogHosts()[0] ?? null).querySelector<HTMLElement>('.fb-scope')

        refresh()
        await settled()
        expect(rootOf(element).querySelector<HTMLElement>('.fb-scope')?.dir).toBe('rtl')
        refresh()
        await settled()
        expect(label(element)).toBeNull()
        expect(file.shown).toHaveLength(1)
        expect(file.unmounted).toBe(0)
        expect(scope?.dir).toBe('ltr')

        file.shown[0]?.onClose()
        expect(file.shown[1]).toMatchObject({ open: false, config: formConfig() })

        refresh()
        await settled()
        rootOf(element).querySelector<HTMLElement>('.fb-launcher')?.click()
        await settled()
        expect(file.shown[2]).toMatchObject({ open: true, config: other })
        expect(scope?.dir).toBe('rtl')
    })
})

describe('the link in a page that the browser brings back', () => {
    it.each([
        ['goes when nobody is signed in any more', printed(reportsConfig()), answer(401, { message: 'Unauthenticated.' }), null],
        ['comes for somebody who may only follow earlier reports', '', answer(200, { data: reportsConfig() }), 'My reports'],
    ])('%s', async (_, before, reply, after) => {
        fakeFetch(reply)
        const element = put(NAME, before, { 'data-config': CONFIG_URL })

        showPage(true)
        await settled()

        expect(label(element)).toBe(after)
    })
})
