import { act } from '@testing-library/react'
import { useContext, useEffect, useState } from 'react'
import { createPortal } from 'react-dom'
import { afterEach, beforeEach, describe, expect, it, onTestFinished, vi } from 'vitest'
import type { ReportsScreenConfig } from '../../../ui/core/contract'
import '../../../ui/elements/screens'
import { SurfaceContext } from '../../../ui/react/Surface'
import { reportsScreenConfig } from '../react/helpers'
import { dialogHosts, links, loadStylesheets, printed, put, rootOf, settled, visible } from './helpers'

const life = vi.hoisted(() => ({ mounted: 0, unmounted: 0 }))

function StandIn({ config, standalone = false, heading = true }: { config: ReportsScreenConfig; standalone?: boolean; heading?: boolean }) {
    const surface = useContext(SurfaceContext)
    const [text, setText] = useState('')
    useEffect(() => {
        life.mounted++

        return () => void life.unmounted++
    }, [])

    return (
        <section className={standalone ? 'fb-standalone' : 'fb-screen'} data-standalone={standalone} data-heading={heading}>
            <h1>{config.app.name}</h1>
            <button type="button" onClick={() => setText('typed')}>
                type
            </button>
            {surface !== null && text !== '' && createPortal(<p role="dialog">{text}</p>, surface.overlay)}
        </section>
    )
}

vi.mock('../../../ui/react/reports/MyReports', () => ({ MyReports: StandIn }))
vi.mock('../../../ui/react/board/Board', () => ({ Board: StandIn }))

function section(element: HTMLElement): HTMLElement | null {
    return rootOf(element).querySelector('.fb-root > .fb-scope > section')
}

function dialog(): string | null | undefined {
    return rootOf(dialogHosts()[0] ?? null).querySelector('.fb-root > .fb-scope > [role="dialog"]')?.textContent
}

/** What the page or the stylesheet says about the font, and what the dialogs get. */
function font({ style }: HTMLElement, family: string, weight = ''): void {
    Object.assign(style, { fontFamily: family, fontWeight: weight })
}

function dialogFont(): string[] {
    const place = rootOf(dialogHosts()[0] ?? null).querySelector('.fb-root > .fb-scope') as Element
    const { fontFamily, fontWeight } = getComputedStyle(place)

    return [fontFamily, fontWeight]
}

function wrapper(family: string, weight?: string): HTMLElement {
    const element = document.createElement('div')
    font(element, family, weight)
    document.body.append(element)

    return element
}

function named(name: string, changes: Partial<ReportsScreenConfig> = {}): ReportsScreenConfig {
    return reportsScreenConfig({ app: { name, url: '/' }, ...changes })
}

beforeEach(() => {
    life.mounted = life.unmounted = 0
})

afterEach(async () => {
    document.body.replaceChildren()
    await settled()
})

describe.each(['feedback-board-reports', 'feedback-board-kanban'])('%s', (name) => {
    it('draws its screen once both stylesheets are there, with a place for the dialogs', async () => {
        const element = put(name, printed(named('Acme', { locale: 'pt_BR' })), { standalone: '' })
        await settled()
        expect(section(element)).toBeNull()
        expect([element, ...dialogHosts()].flatMap((host) => links(rootOf(host)))).toHaveLength(2)

        loadStylesheets()
        await settled()

        expect(section(element)?.dataset['standalone']).toBe('true')
        expect(section(element)?.querySelector('h1')?.textContent).toBe('Acme')
        const scope = section(element)?.parentElement
        expect([scope?.dir, scope?.lang, scope?.dataset['fbTheme']]).toEqual(['ltr', 'pt-BR', 'class'])
        act(() => section(element)?.querySelector('button')?.click())
        expect(dialog()).toBe('typed')
    })

    it('draws only the screen without the attribute standalone', async () => {
        const element = put(name, printed(named('Acme')))
        loadStylesheets()
        await settled()

        expect(section(element)?.dataset['standalone']).toBe('false')
    })

    it.each([
        ['true', {}],
        ['false', { 'no-heading': '' }],
    ])('asks its screen for a heading: %s', async (heading, attributes) => {
        const element = put(name, printed(named('Acme')), attributes)
        loadStylesheets()
        await settled()

        expect(section(element)?.dataset['heading']).toBe(heading)
    })

    it('gives its dialogs the font of a standalone screen, whatever the page has', async () => {
        const element = put(name, printed(named('Acme')), { standalone: '' }, wrapper('Georgia', '300'))
        loadStylesheets()
        await settled()
        const screen = section(element) as HTMLElement
        font(screen, 'Inter')

        act(() => screen.querySelector('button')?.click())
        await settled()
        expect(dialogFont()).toEqual(['Inter', '300'])

        // Until the stylesheet is there again, the screen has the font of the page.
        font(screen, '')
        wrapper('Verdana', '700').append(element)
        await settled()
        expect(dialogFont()).toEqual(['Inter', '300'])

        font(screen, 'Inter')
        loadStylesheets()
        expect(dialogFont()).toEqual(['Inter', '700'])
    })

    it('gives its dialogs that font also when the page has a stronger rule for every element', async () => {
        const rule = document.createElement('style')
        rule.textContent = `${name}, feedback-board-dialogs { font-family: Georgia !important }`
        document.head.append(rule)
        onTestFinished(() => rule.remove())
        const element = put(name, printed(named('Acme')), { standalone: '' })
        loadStylesheets()
        await settled()
        font(section(element) as HTMLElement, 'Inter')

        act(() => section(element)?.querySelector('button')?.click())
        await settled()
        expect(dialogFont()).toEqual(['Inter', '400'])
    })

    it('gives its dialogs the font of the page around it, also after a move', async () => {
        const element = put(name, printed(named('Acme')), {}, wrapper('Georgia', '300'))
        loadStylesheets()
        await settled()
        act(() => section(element)?.querySelector('button')?.click())
        await settled()
        expect(dialogFont()).toEqual(['Georgia', '300'])

        wrapper('Verdana').append(element)
        loadStylesheets()
        expect(dialogFont()).toEqual(['Verdana', '400'])
    })

    it.each(['', printed('{'), printed('{}')])('shows nothing without a configuration it can read: %s', async (content) => {
        const element = put(name, content)
        loadStylesheets()
        await settled()

        expect(rootOf(element).querySelector('.fb-scope')?.childNodes).toHaveLength(0)
        expect(dialogHosts()).toEqual([])
        expect(visible(element)).toBe(false)
    })

    it('keeps its state when it is moved, and when the server prints new texts for the same user', async () => {
        const element = put(name, printed(named('Acme')))
        loadStylesheets()
        await settled()
        act(() => section(element)?.querySelector('button')?.click())

        const body = document.createElement('body')
        document.body.replaceWith(body)
        body.append(element)
        loadStylesheets()
        await settled()
        expect(dialog()).toBe('typed')

        element.innerHTML = printed(named('Umbrella'))
        await settled()
        expect(section(element)?.querySelector('h1')?.textContent).toBe('Umbrella')
        expect(dialog()).toBe('typed')
        expect(life).toEqual({ mounted: 1, unmounted: 0 })
        expect(dialogHosts()).toHaveLength(1)
    })

    it('starts afresh for another user, and goes when there is no configuration left', async () => {
        const element = put(name, printed(named('Acme')))
        loadStylesheets()
        await settled()

        element.innerHTML = printed(named('Acme', { api: { url: 'https://app.test/api', query: 'user=8' } }))
        await settled()
        expect(life).toEqual({ mounted: 2, unmounted: 1 })

        element.replaceChildren()
        await settled()
        expect(section(element)).toBeNull()
        expect(life).toEqual({ mounted: 2, unmounted: 2 })
    })

    it('draws nothing when its stylesheets arrive after it was taken out', async () => {
        const element = put(name, printed(named('Acme')))
        const late = [element, ...dialogHosts()].flatMap((host) => links(rootOf(host)))
        const arrive = () => act(() => late.forEach((link) => link.dispatchEvent(new Event('load'))))

        element.remove()
        arrive()
        await settled()
        expect(life.mounted).toBe(0)

        document.body.append(element)
        element.remove()
        await settled()
        arrive()
        await settled()
        expect(life.mounted).toBe(0)
        expect(dialogHosts()).toEqual([])
    })

    it('leaves nothing behind when it is taken out, and draws again when it comes back', async () => {
        const element = put(name, printed(named('Acme')))
        loadStylesheets()
        await settled()

        element.remove()
        await settled()
        expect(life).toEqual({ mounted: 1, unmounted: 1 })
        expect(dialogHosts()).toEqual([])

        document.body.append(element)
        loadStylesheets()
        await settled()
        expect(section(element)?.querySelector('h1')?.textContent).toBe('Acme')
        expect(life).toEqual({ mounted: 2, unmounted: 1 })
        expect(dialogHosts()).toHaveLength(1)
    })
})
