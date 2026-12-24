import { createContext, useContext, useMemo, useRef } from 'react'
import type { ReactNode } from 'react'
import { ago, errorText, serverNow, span, t } from '../core'
import type { Api, BoardScreenConfig, ReportsScreenConfig } from '../core'
import { RootContext, SurfaceContext } from './Surface'
import { useMinute } from './useMinute'
import { useStylesheet } from './useStylesheet'

type AnyConfig = ReportsScreenConfig | BoardScreenConfig

export interface Screen<Config extends AnyConfig = AnyConfig> {
    config: Config
    api: Api
    t: (key: string, replace?: Readonly<Record<string, string | number>>) => string
    /** Changes every minute, so the text it gives stays true wherever it is drawn. */
    ago: (iso: string) => string
    span: (seconds: number) => string
    errorText: (error: unknown, during: 'read' | 'write') => string
}

const ScreenContext = createContext<Screen | null>(null)

export function useScreen<Config extends AnyConfig = AnyConfig>(): Screen<Config> {
    const screen = useContext(ScreenContext)
    if (screen === null) throw new Error('useScreen() needs a <ScreenRoot> around it.')

    return screen as Screen<Config>
}

/** Draws nothing before the stylesheet is there. Inside a surface that is the element's work, `.fb-scope` too. */
export function ScreenRoot({ config, className = '', children }: { config: AnyConfig; className?: string | undefined; children: ReactNode }) {
    const surface = useContext(SurfaceContext)
    const ready = useStylesheet(surface === null ? config.urls.stylesheet : null)
    const root = useRef<HTMLDivElement>(null)
    const minute = useMinute()
    const screen = useMemo<Screen>(() => {
        const { api, locale, strings, time } = config

        return {
            config,
            api,
            t: (key, replace) => t(strings, key, replace),
            ago: (iso) => ago(iso, serverNow(), time, locale),
            span: (seconds) => span(seconds, time, strings, locale),
            errorText: (error, during) => errorText(error, strings, during),
        }
        // A new object each minute draws every text with a time in it again.
    }, [config, minute])

    if (!ready) return null

    return (
        <ScreenContext.Provider value={screen}>
            <RootContext.Provider value={root}>
                <div ref={root} className={surface === null ? `fb-scope ${className}`.trim() : className} data-fb-theme={config.theme} dir={config.dir}>
                    {children}
                </div>
            </RootContext.Provider>
        </ScreenContext.Provider>
    )
}
