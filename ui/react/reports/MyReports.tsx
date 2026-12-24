import { useCallback, useEffect, useRef, useState } from 'react'
import { isSignedOut, listReports, reportInAddress, setInAddress } from '../../core'
import type { ReportsScreenConfig } from '../../core'
import { Icon } from '../Icon'
import { Appbar } from '../parts/Appbar'
import { ReportSheet } from '../ReportSheet'
import { ScreenRoot, useScreen } from '../ScreenRoot'
import { useLoad } from '../useLoad'
import { ReportDrawer } from './ReportDrawer'
import { ReportList } from './ReportList'

export interface MyReportsProps {
    config: ReportsScreenConfig
    /** Draws a whole page: the app's bar, and `main` around the screen. */
    standalone?: boolean | undefined
    /** False on a page that has a heading of its own. */
    heading?: boolean | undefined
}

/** What went wrong where no drawer is open any more. */
function Problem({ text }: { text: string }) {
    const line = useRef<HTMLParagraphElement>(null)
    // The pressed row can be far below.
    useEffect(() => {
        line.current?.scrollIntoView({ block: 'nearest' })
    }, [text])

    return (
        <p ref={line} className="fb-notice fb-notice--warning" role="alert">
            {text}
        </p>
    )
}

function Reports({ heading }: { heading: boolean }) {
    const { api, config, t } = useScreen<ReportsScreenConfig>()
    const list = useLoad('reports', () => listReports(api))
    const { reload } = list
    const [openId, setOpenId] = useState<number | null>(null)
    const [problem, setProblem] = useState<string | null>(null)
    const [writing, setWriting] = useState(false)
    const opener = useRef<HTMLElement | null>(null)
    const newReport = useRef<HTMLButtonElement>(null)
    // What was typed goes with the person who typed it.
    const form = isSignedOut(list.error) ? null : config.form
    if (form === null && writing) setWriting(false)

    useEffect(() => {
        const follow = () => {
            opener.current = null
            setProblem(null)
            setOpenId(reportInAddress())
        }
        follow()
        window.addEventListener('popstate', follow)

        return () => window.removeEventListener('popstate', follow)
    }, [])

    // The page's own button sends reports too.
    useEffect(() => {
        document.addEventListener('feedback-board:sent', reload)

        return () => document.removeEventListener('feedback-board:sent', reload)
    }, [reload])

    function open(id: number, from: HTMLElement | null): void {
        opener.current = from
        setProblem(null)
        setInAddress('report', id)
        setOpenId(id)
    }

    const close = useCallback(() => {
        setInAddress('report', null)
        setOpenId(null)
        reload()
    }, [reload])

    return (
        <>
            <header className="fb-head">
                <div className="fb-head__titles">
                    {heading && <h1 className="fb-head__title">{t('board.my_reports')}</h1>}
                    <p className="fb-head__sub">{t('reports.subheading')}</p>
                </div>
                {form !== null && (
                    <button ref={newReport} type="button" className="fb-btn fb-btn--primary" onClick={() => setWriting(true)}>
                        <Icon name="plus" />
                        {t('board.new_report')}
                    </button>
                )}
            </header>
            {problem !== null && <Problem text={problem} />}
            <ReportList list={list} onOpen={open} />
            {form !== null && (
                <ReportSheet
                    open={writing}
                    config={form}
                    onClose={() => setWriting(false)}
                    opener={newReport}
                    onSent={reload}
                    onFollow={({ id }) => {
                        setWriting(false)
                        open(id, newReport.current)
                    }}
                />
            )}
            <ReportDrawer id={openId} list={list} opener={opener} onClose={close} onProblem={setProblem} />
        </>
    )
}

/** The reports of the signed-in user: the list, a report with its conversation, and the form for a new one. */
export function MyReports({ config, standalone = false, heading = true }: MyReportsProps) {
    // The page of another user starts afresh.
    const reports = <Reports key={config.api.query} heading={heading} />
    if (!standalone) {
        return (
            <ScreenRoot config={config} className="fb-reports">
                {reports}
            </ScreenRoot>
        )
    }

    return (
        <ScreenRoot config={config} className="fb-standalone">
            <Appbar />
            <main className="fb-standalone__main">
                <div className="fb-reports" data-fb-theme={config.theme}>
                    {reports}
                </div>
            </main>
        </ScreenRoot>
    )
}
