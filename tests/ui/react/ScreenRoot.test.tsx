import { act, cleanup, fireEvent, render, screen } from '@testing-library/react'
import { StrictMode, useEffect } from 'react'
import { renderToString } from 'react-dom/server'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ReportApiError } from '../../../ui/core/client'
import type { ReportsScreenConfig } from '../../../ui/core/contract'
import { Drawer } from '../../../ui/react/parts/Drawer'
import { RelativeTime } from '../../../ui/react/parts/RelativeTime'
import { ScreenRoot, useScreen } from '../../../ui/react/ScreenRoot'
import { InScreen, reportsScreenConfig, shadowPlace, stylesheetLink } from './helpers'

beforeEach(() => {
    document.head.innerHTML = ''
})

afterEach(() => {
    cleanup()
    vi.useRealTimers()
    vi.restoreAllMocks()
})

describe('ScreenRoot', () => {
    const config = reportsScreenConfig({ theme: 'system', dir: 'rtl' })

    it('draws its own scope on a page, once the stylesheet is there', () => {
        const { container } = render(
            <ScreenRoot config={config} className="fb-reports">
                <p>Here</p>
            </ScreenRoot>,
        )
        expect(container.innerHTML).toBe('')
        expect(stylesheetLink().getAttribute('href')).toBe(config.urls.stylesheet)

        fireEvent.load(stylesheetLink())
        expect(container.innerHTML).toBe('<div class="fb-scope fb-reports" data-fb-theme="system" dir="rtl"><p>Here</p></div>')
    })

    it('stays when the stylesheet gets another address', () => {
        const gone = vi.fn()
        function Contents() {
            useEffect(() => gone, [])

            return <p>Here</p>
        }
        const of = (stylesheet: string) => (
            <ScreenRoot config={{ ...config, urls: { ...config.urls, stylesheet } }}>
                <Contents />
            </ScreenRoot>
        )
        const { container, rerender } = render(of('/feedback-board/assets/stylesheet?id=1'))
        fireEvent.load(stylesheetLink())

        rerender(of('/feedback-board/assets/stylesheet?id=2'))
        expect(document.head.querySelectorAll('link')).toHaveLength(2)
        expect(container.textContent).toBe('Here')
        expect(gone).not.toHaveBeenCalled()
    })

    it('leaves scope and stylesheet to an element, but keeps the theme and the direction', () => {
        const { container } = render(
            <InScreen config={config}>
                <p>Here</p>
            </InScreen>,
        )
        expect(container.innerHTML).toBe('<div class="" data-fb-theme="system" dir="rtl"><p>Here</p></div>')
        expect(document.head.querySelector('link')).toBeNull()
    })

    it('draws dialogs in place on a page, and where an element wants them', () => {
        const drawer = (
            <Drawer open onClose={() => undefined} labelledBy="x">
                <p>Inside</p>
            </Drawer>
        )
        const { container, unmount } = render(<ScreenRoot config={config}>{drawer}</ScreenRoot>)
        fireEvent.load(stylesheetLink())
        expect(container.querySelector('.fb-scope .fb-slide-over')).not.toBeNull()
        unmount()

        const { place } = shadowPlace()
        const second = render(<InScreen overlay={place}>{drawer}</InScreen>)
        expect(second.container.querySelector('.fb-slide-over')).toBeNull()
        expect(place.querySelector('.fb-slide-over')).not.toBeNull()
        second.unmount()
        expect(place.innerHTML).toBe('')
    })

    it('draws nothing on a server', () => {
        expect(renderToString(<ScreenRoot config={config}>Here</ScreenRoot>)).toBe('')
    })
})

describe('useScreen', () => {
    function read<T>(from: (screen: ReturnType<typeof useScreen<ReportsScreenConfig>>) => T, config = reportsScreenConfig()): T {
        let value: T | undefined
        function Probe() {
            value = from(useScreen<ReportsScreenConfig>())

            return null
        }
        render(
            <InScreen config={config}>
                <Probe />
            </InScreen>,
        )

        return value as T
    }

    it('gives the configuration and its texts', () => {
        const config = reportsScreenConfig()
        expect(read((screen) => screen.config, config)).toEqual(config)
        expect(read((screen) => screen.api)).toBe(config.api)
        expect(read(({ t }) => t('images.enlarge', { name: 'a.png' }))).toBe('Enlarge a.png')
        expect(read(({ t }) => t('nothing.here'))).toBe('nothing.here')
        expect(read(({ errorText }) => errorText(new ReportApiError('Slow down', 429), 'read'))).toBe('Too many requests in a short time. Wait a minute and try again.')
        expect(read(({ span }) => span(120))).toBe('2 minutes')
    })

    it('says plainly when there is no root', () => {
        vi.spyOn(console, 'error').mockImplementation(() => undefined)
        const Lost = () => <p>{useScreen().config.locale}</p>
        expect(() => render(<Lost />)).toThrow('<ScreenRoot>')
    })
})

describe('the time on screen', () => {
    const minute = () => act(() => vi.advanceTimersByTime(60_000))

    it('moves on every minute, with one timer for all of it', () => {
        vi.useFakeTimers({ now: new Date('2026-06-10T10:00:30Z') })
        const start = vi.spyOn(globalThis, 'setInterval')
        const stop = vi.spyOn(globalThis, 'clearInterval')
        const first = render(
            <StrictMode>
                <InScreen>
                    <RelativeTime iso="2026-06-10T09:58:00Z" />
                </InScreen>
            </StrictMode>,
        )
        const second = render(
            <InScreen>
                <RelativeTime iso="2026-06-10T09:55:00Z" />
            </InScreen>,
        )
        const started = start.mock.calls.length
        const times = () => screen.getAllByRole('time').map((time) => time.textContent)
        expect(times()).toEqual(['2 minutes ago', '5 minutes ago'])

        minute()
        expect(times()).toEqual(['3 minutes ago', '6 minutes ago'])
        first.unmount()
        minute()
        expect(times()).toEqual(['7 minutes ago'])
        expect(start).toHaveBeenCalledTimes(started)
        const stopped = stop.mock.calls.length
        second.unmount()
        expect(stop).toHaveBeenCalledTimes(stopped + 1)
        expect(vi.getTimerCount()).toBe(0)
    })
})
