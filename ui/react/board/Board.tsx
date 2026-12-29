import { useContext, useState } from 'react'
import { labelInAddress, setInAddress, typeInAddress } from '../../core'
import type { BoardCard, BoardScreenConfig, Label, ReportType } from '../../core'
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

interface LabelFilterProps {
    labels: readonly Label[]
    /** The one whose cards are shown; undefined for all. */
    label: Label | undefined
    onLabel: (id: number | null) => void
}

function LabelFilter({ labels, label, onLabel }: LabelFilterProps) {
    const { t } = useScreen()

    return labels.length === 0 ? null : (
        <select
            className="fb-select fb-kanban__label"
            aria-label={t('plan.filter_label')}
            value={label?.id ?? ''}
            onChange={({ currentTarget: { value } }) => onLabel(value === '' ? null : Number(value))}
        >
            <option value="">{t('plan.all_labels')}</option>
            {labels.map(({ id, name }) => (
                <option key={id} value={id}>
                    {name}
                </option>
            ))}
        </select>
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
    const [labelId, setLabelId] = useState(labelInAddress)
    if (data === null) return error === null ? null : <LoadFailed error={error} onRetry={reload} />

    function filter(next: ReportType | null): void {
        reports.dismiss()
        setInAddress('type', next)
        setType(next)
    }

    function filterLabel(next: number | null): void {
        reports.dismiss()
        setInAddress('label', next)
        setLabelId(next)
    }

    // One that somebody deleted hides nothing.
    const label = data.labels.find(({ id }) => id === labelId)
    const cards = label === undefined ? data.reports : data.reports.filter((card) => card.labels.includes(label.id))

    function close(): void {
        // Not the card that was pressed: a new status draws another one in its column.
        root?.current?.querySelector<HTMLElement>(`[data-report="${openId}"]`)?.focus()
        reports.close()
    }

    return (
        <>
            <div className="fb-kanban__bar">
                <Filters cards={cards} type={type} onType={filter} />
                <LabelFilter labels={data.labels} label={label} onLabel={filterLabel} />
                {agents !== null && <AgentKeys levels={agents.levels} />}
            </div>
            <Numbers numbers={data.numbers} />
            {error !== null && <LoadFailed error={error} onRetry={reload} />}
            {reports.problem !== null && reports.problem.id !== openId && (
                <p className="fb-notice fb-notice--warning" role="alert">
                    {reports.problem.text}
                </p>
            )}
            <Columns cards={type === null ? cards : cards.filter((card) => card.type === type)} labels={data.labels} onOpen={reports.open} onMove={reports.move} />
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
