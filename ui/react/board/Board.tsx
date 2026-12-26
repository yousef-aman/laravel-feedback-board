import { useContext, useState } from 'react'
import { setInAddress, typeInAddress } from '../../core'
import type { BoardCard, BoardScreenConfig, ReportType } from '../../core'
import { Icon } from '../Icon'
import { Appbar } from '../parts/Appbar'
import { LoadFailed } from '../parts/LoadFailed'
import { TYPE_ICONS } from '../parts/TypeIcon'
import { ScreenRoot, useScreen } from '../ScreenRoot'
import { RootContext } from '../Surface'
import { AgentKeys } from './AgentKeys'
import { Columns } from './Columns'
import { isOneOf, TYPES } from './labels'
import { Numbers } from './Numbers'
import { ReportDialog } from './ReportDialog'
import { useReports } from './useReports'

export interface BoardProps {
    config: BoardScreenConfig
    /** Draws a whole page: the app's bar, `main` around the screen, and the heading. */
    standalone?: boolean | undefined
}

interface FiltersProps {
    cards: readonly BoardCard[]
    /** The type that is shown; null for all. */
    type: ReportType | null
    onType: (type: ReportType | null) => void
}

function Filters({ cards, type, onType }: FiltersProps) {
    const { t } = useScreen()

    return (
        <div className="fb-filters" role="group" aria-label={t('kanban.filter_label')}>
            {[null, ...TYPES].map((one) => (
                <button key={one ?? 'all'} type="button" className={one === type ? 'fb-filter fb-tint' : 'fb-filter'} aria-pressed={one === type} onClick={() => onType(one)}>
                    {one !== null && <Icon name={TYPE_ICONS[one]} />}
                    {t(one === null ? 'kanban.all' : `type.${one}`)}{' '}
                    <span className="fb-count">{one === null ? cards.length : cards.filter((card) => card.type === one).length}</span>
                </button>
            ))}
        </div>
    )
}

function Kanban() {
    const { agents } = useScreen<BoardScreenConfig>().config
    const reports = useReports()
    const { openId } = reports
    const { data, error, reload } = reports.board
    const root = useContext(RootContext)
    const [type, setType] = useState(() => {
        const asked = typeInAddress()

        return isOneOf(TYPES, asked) ? asked : null
    })
    if (data === null) return error === null ? null : <LoadFailed error={error} onRetry={reload} />

    function filter(next: ReportType | null): void {
        reports.dismiss()
        setInAddress('type', next)
        setType(next)
    }

    function close(): void {
        // Not the card that was pressed: a new status draws another one in its column.
        root?.current?.querySelector<HTMLElement>(`[data-report="${openId}"]`)?.focus()
        reports.close()
    }

    return (
        <>
            <div className="fb-kanban__bar">
                <Filters cards={data.reports} type={type} onType={filter} />
                {agents !== null && <AgentKeys levels={agents.levels} />}
            </div>
            <Numbers numbers={data.numbers} />
            {error !== null && <LoadFailed error={error} onRetry={reload} />}
            {reports.problem !== null && reports.problem.id !== openId && (
                <p className="fb-notice fb-notice--warning" role="alert">
                    {reports.problem.text}
                </p>
            )}
            <Columns cards={type === null ? data.reports : data.reports.filter((card) => card.type === type)} onOpen={reports.open} onMove={reports.move} />
            <ReportDialog reports={reports} onClose={close} />
        </>
    )
}

function Heading() {
    const { t } = useScreen()

    return (
        <header className="fb-head">
            <div className="fb-head__titles">
                <h1 className="fb-head__title">{t('board.title')}</h1>
                <p className="fb-head__sub">{t('kanban.subheading')}</p>
            </div>
        </header>
    )
}

/** The developers' screen: every report as a card in the column of its status, and a dialog to work on one. */
export function Board({ config, standalone = false }: BoardProps) {
    // The page of another user starts afresh.
    const kanban = <Kanban key={config.api.query} />
    if (!standalone) {
        return (
            <ScreenRoot config={config} className="fb-kanban">
                {kanban}
            </ScreenRoot>
        )
    }

    return (
        <ScreenRoot config={config} className="fb-standalone">
            <Appbar wide />
            <main className="fb-standalone__main fb-standalone__main--wide">
                <Heading />
                <div className="fb-kanban" data-fb-theme={config.theme}>
                    {kanban}
                </div>
            </main>
        </ScreenRoot>
    )
}
