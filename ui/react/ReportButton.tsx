import { useCallback, useRef, useState } from 'react'
import type { ReactElement } from 'react'
import type { CreatedReport, FormConfig, ReportConfig, ReportsConfig } from '../core'
import { Icon } from './Icon'
import { ReportSheet } from './ReportSheet'
import type { ReportPage } from './ReportSheet'
import { useStylesheet } from './useStylesheet'

export interface ReportButtonProps {
    config: ReportConfig | null | undefined
    /** url may be relative; it is resolved against window.location.href. */
    page?: ReportPage | undefined
}

function ReportsLink({ config }: { config: ReportsConfig }): ReactElement | null {
    const ready = useStylesheet(config.urls.stylesheet)
    if (!ready) return null

    return (
        <div className="fb-scope" data-fb-theme={config.theme} dir={config.dir}>
            <a className="fb-launcher" href={config.urls.my_reports}>
                <Icon name="chat-bubble-left-right" className="fb-launcher__icon" />
                <span className="fb-launcher__label">{config.strings.my_reports}</span>
            </a>
        </div>
    )
}

/** For the list of reports, when it is on the same page. */
function announce({ id }: CreatedReport): void {
    document.dispatchEvent(new CustomEvent('feedback-board:sent', { detail: { id } }))
}

function FormLauncher({ config, page }: { config: FormConfig; page: ReportPage | undefined }): ReactElement | null {
    const ready = useStylesheet(config.urls.stylesheet)
    const launcher = useRef<HTMLButtonElement>(null)
    const [open, setOpen] = useState(false)
    const close = useCallback(() => setOpen(false), [])

    if (!ready) return null

    return (
        <div className="fb-scope" data-fb-theme={config.theme} dir={config.dir}>
            <button ref={launcher} type="button" className="fb-launcher" onClick={() => setOpen(true)} aria-haspopup="dialog" aria-expanded={open}>
                <Icon name="chat-bubble-oval-left-ellipsis" className="fb-launcher__icon" />
                <span className="fb-launcher__label">{config.strings.launcher}</span>
            </button>
            <ReportSheet open={open} config={config} page={page} onClose={close} opener={launcher} onSent={announce} />
        </div>
    )
}

// Both variants render nothing until useStylesheet's effect has run: nothing on the server or the first client render.
export function ReportButton({ config, page }: ReportButtonProps): ReactElement | null {
    if (!config) return null

    // Another user starts with an empty form.
    return config.access === 'form' ? <FormLauncher key={config.urls.reports} config={config} page={page} /> : <ReportsLink config={config} />
}
