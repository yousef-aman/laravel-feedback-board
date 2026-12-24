/// <reference types="vite/client" />
// @vitest-environment-options {"url": "http://localhost/orders/5"}
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import partial from '../../../resources/views/partials/session-ended.blade.php?raw'

interface Sent { id: string; ours?: boolean; calls?: string[] }
type Callback<Value> = (callback: (value: Value) => void) => void
type Hook = (request: {
    url: string
    options: RequestInit
    payload: string
    respond: Callback<{ response: Response }>
    succeed: Callback<object>
    fail: Callback<{ status: number; preventDefault: () => void }>
}) => void

const template = partial.slice(partial.indexOf('<template'))
let hooks: Hook[]
let page: AbortController

/** What Alpine does with the attributes of the partial, wherever it is included. */
function start(html: string): (name: string) => boolean {
    document.body.innerHTML = html.replace(/<place ([^>]+)>/g, (_all, attributes: string) => template.replace('<template', `<template ${attributes}`))
    const scopes = new Map<string, { ended: boolean }>()
    for (const place of document.querySelectorAll('[data-fb-session]')) {
        const scope = { ended: false, $el: place }
        const run = (attribute: string, more = {}) => new Function('scope', 'more', `with (scope) with (more) { ${place.getAttribute(attribute)} }`)(scope, more)
        window.addEventListener('feedback-session-ended', ($event) => run('x-on:feedback-session-ended.window', { $event }), { signal: page.signal })
        run('x-init')
        scopes.set(place.id, scope)
    }

    return (name) => scopes.get(name)?.ended ?? false
}

/** One request as Livewire 3 and 4 send it; tells what Livewire is left to do with the answer. */
async function send(components: Sent[], response: Response): Promise<'handled' | 'its window' | 'the answer' | 'the redirect'> {
    const body = JSON.stringify({
        _token: 'page',
        components: components.map(({ id, ours = true, calls = [] }) => ({
            snapshot: JSON.stringify({ data: {}, memo: { id, ...(ours ? { feedbackBoard: { guard: 'web', user: 'digest' } } : {}) } }),
            calls: calls.map((method) => ({ method, params: [] })),
        })),
    })
    const responding: ((value: { response: Response }) => void)[] = []
    const succeeding: ((value: object) => void)[] = []
    const failing: ((value: { status: number; preventDefault: () => void }) => void)[] = []
    for (const hook of hooks) {
        hook({
            url: '/livewire/update',
            options: { method: 'POST', body, headers: { 'X-Livewire': '1' } },
            payload: body,
            respond: (callback) => responding.push(callback),
            succeed: (callback) => succeeding.push(callback),
            fail: (callback) => failing.push(callback),
        })
    }
    responding.forEach((callback) => callback({ response }))
    await response.text()
    if (response.ok) {
        if (response.redirected) return 'the redirect'
        succeeding.forEach((callback) => callback({}))

        return 'the answer'
    }
    let handled = false
    failing.forEach((callback) => callback({ status: response.status, preventDefault: () => (handled = true) }))

    return handled ? 'handled' : 'its window'
}

const answer = (status: number, redirected = false) => Object.defineProperty(new Response('{}', { status }), 'redirected', { value: redirected })

beforeEach(() => {
    hooks = []
    page = new AbortController()
    vi.stubGlobal('Livewire', { hook: (_name: string, callback: Hook) => hooks.push(callback) })
    vi.spyOn(Element.prototype, 'getClientRects').mockImplementation(function (this: Element) {
        return (this.closest('[hidden]') ? [] : [{}]) as unknown as DOMRectList
    })
    document.cookie = 'XSRF-TOKEN=cookie%3D'
})

afterEach(() => {
    page.abort()
    delete (window as { fbSession?: unknown }).fbSession
    vi.unstubAllGlobals()
    vi.restoreAllMocks()
})

describe('an ended session', () => {
    it('is said in the refused component, in place of the window of Livewire', async () => {
        const said = start('<div wire:id="form"><place id="form"></div><div wire:id="reports"><place id="reports"></div>')

        expect(await send([{ id: 'form' }], answer(401))).toBe('handled')
        expect([said('form'), said('reports')]).toEqual([true, false])

        expect(await send([{ id: 'reports' }], answer(200))).toBe('the answer')
        expect(said('form')).toBe(false)
    })

    it('is said where it can be seen: in the open dialog, not in the page below it', async () => {
        const said = start('<div wire:id="board"><place id="board"><div wire:id="card"><place id="card"></div><div hidden><place id="closed"></div></div>')
        await send([{ id: 'board' }], answer(401))

        expect([said('board'), said('card'), said('closed')]).toEqual([false, true, false])
    })

    it('is what a way to the login page means', async () => {
        const said = start('<div wire:id="form"><place id="form"></div>')

        expect(await send([{ id: 'form' }], answer(200, true))).toBe('handled')
        expect(said('form')).toBe(true)
    })

    it('stays said while another component asks, and is said again to a person who sends again', async () => {
        const said = start('<div wire:id="form"><place id="form"></div><div wire:id="card"><place id="card"></div>')
        await send([{ id: 'form', calls: ['submit'] }], answer(401))
        await send([{ id: 'card', calls: ['$refresh'] }], answer(401))
        expect([said('form'), said('card')]).toEqual([true, true])

        const again = send([{ id: 'form', calls: ['submit'] }], answer(401))
        expect(said('form')).toBe(false)
        await again
        expect(said('form')).toBe(true)
    })
})

describe('requests of the host', () => {
    it.each([401, 419])('are left to Livewire on a %i', async (status) => {
        const said = start('<div wire:id="form"><place id="form"></div>')

        expect(await send([{ id: 'counter', ours: false }], answer(status))).toBe('its window')
        expect(await send([{ id: 'counter', ours: false }], answer(200, true))).toBe('the redirect')
        expect(said('form')).toBe(false)
    })

    it('are left to Livewire when one of the package travels with them', async () => {
        const said = start('<div wire:id="form"><place id="form"></div>')

        expect(await send([{ id: 'form' }, { id: 'counter', ours: false }], answer(401))).toBe('its window')
        expect(said('form')).toBe(true)
        expect(await send([{ id: 'form' }, { id: 'counter', ours: false }], answer(200, true))).toBe('the redirect')
    })
})

it('keeps the notice of a Filament panel from following a refusal, since asking for it would leave the page', async () => {
    const notices = { '': { title: 'Error while loading page' } }
    const page = window as { filamentErrorNotifications?: object | null }
    const seen: unknown[] = []
    const wait = () => new Promise((resolve) => setTimeout(resolve))
    // The hook of Filament is registered first, so it looks before the one of the package.
    hooks.push(({ fail }) => fail(() => seen.push(page.filamentErrorNotifications)))
    start('<div wire:id="form"><place id="form"></div>')

    for (const response of [answer(401), answer(419), answer(200, true), answer(500)]) {
        page.filamentErrorNotifications = notices
        await send([{ id: 'form' }], response)
        await wait()
        expect(page.filamentErrorNotifications).toBe(notices)
    }
    expect(seen).toEqual([null, null, null, notices])

    await send([{ id: 'counter', ours: false }], answer(401))
    expect(seen[seen.length - 1]).toBe(notices)
})

it('gives back the send button that Livewire 4 leaves disabled, whatever the refusal was', async () => {
    start('<div wire:id="form"><form wire:submit="submit"><button type="submit"></button><place id="form"></form></div><div wire:id="other"><form wire:submit="save"><button type="submit" disabled></button></form></div>')
    const [button, other] = document.querySelectorAll('button')

    for (const status of [401, 500]) {
        const sending = send([{ id: 'form', calls: ['submit'] }], answer(status))
        button?.setAttribute('disabled', '')
        await sending
        await new Promise((resolve) => setTimeout(resolve))
        expect([button?.disabled, other?.disabled]).toEqual([false, true])
    }
})

it('puts the lists that save at once back to what is saved, and leaves what waits for a button as it was written', async () => {
    start('<div wire:id="card"><select wire:change="setPriority()"><option value="">None</option><option selected>high</option></select><textarea>Before</textarea><place id="card"></div>')
    const list = document.querySelector('select') as HTMLSelectElement
    const text = document.querySelector('textarea') as HTMLTextAreaElement
    list.value = ''
    text.value = 'Typed'

    await send([{ id: 'card', calls: ['setPriority'] }], answer(401))

    expect([list.value, text.value]).toEqual(['high', 'Typed'])
})

it('leaves every other refusal to Livewire, and a component without a place for the line', async () => {
    const said = start('<div wire:id="form"><place id="form"></div><div wire:id="old"></div>')

    expect(await send([{ id: 'form' }], answer(403))).toBe('its window')
    expect(await send([{ id: 'form' }], answer(500))).toBe('its window')
    expect(await send([{ id: 'old' }], answer(401))).toBe('its window')
    expect(said('form')).toBe(false)
})

describe('the token of a page that is older than the sign-in in another tab', () => {
    it('gives way to the one in the cookie', async () => {
        const fetch = vi.fn(() => Promise.resolve(answer(200)))
        vi.stubGlobal('fetch', fetch)
        const said = start('<div wire:id="form"><place id="form"></div>')

        expect(await send([{ id: 'form' }], answer(419))).toBe('the answer')
        expect(said('form')).toBe(false)
        expect(fetch).toHaveBeenCalledTimes(1)
        const [url, options] = fetch.mock.calls[0] as unknown as [string, RequestInit]
        expect(url).toBe('/livewire/update')
        expect(options.headers).toEqual({ 'X-Livewire': '1', 'X-XSRF-TOKEN': 'cookie=' })
        expect(JSON.parse(String(options.body))).toMatchObject({ _token: '', components: [{ calls: [] }] })
    })

    it('says that the session ended when the second answer does', async () => {
        vi.stubGlobal('fetch', () => Promise.resolve(answer(401)))
        const said = start('<div wire:id="form"><place id="form"></div>')

        expect(await send([{ id: 'form' }], answer(419))).toBe('handled')
        expect(said('form')).toBe(true)
    })

    it('is not sent twice when the server did something before it refused', async () => {
        const fetch = vi.fn()
        vi.stubGlobal('fetch', fetch)
        const said = start('<div wire:id="form"><place id="form"></div>')
        const response = answer(419)
        const sending = send([{ id: 'form' }], Object.defineProperty(response, 'status', { get: () => ((document.cookie = 'XSRF-TOKEN=new'), 419) }))

        expect(await sending).toBe('handled')
        expect(said('form')).toBe(true)
        expect(fetch).not.toHaveBeenCalled()
    })
})
