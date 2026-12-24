import { useState } from 'react'
import type { ReportRow, Status } from '../../core'
import { Icon } from '../Icon'
import { LoadFailed } from '../parts/LoadFailed'
import { RelativeTime } from '../parts/RelativeTime'
import { StatusBadge } from '../parts/StatusBadge'
import { TypeIcon } from '../parts/TypeIcon'
import { useScreen } from '../ScreenRoot'
import type { Loaded } from '../useLoad'

const FILTERS = ['all', 'open', 'done'] as const
type Filter = (typeof FILTERS)[number]

const NOTHING: Readonly<Record<Filter, string>> = { all: 'board.empty_reports', open: 'reports.empty_open', done: 'reports.empty_done' }
const COLUMNS = ['report', 'status', 'updated', 'replies'] as const
const OPEN: readonly Status[] = ['new', 'in_review', 'in_progress']

export function isOpen(status: Status): boolean {
    return OPEN.includes(status)
}

function Row({ row, onOpen }: { row: ReportRow; onOpen: (id: number, opener: HTMLElement) => void }) {
    const { t } = useScreen()
    const unread = row.unread > 0

    return (
        <button type="button" className="fb-row" onClick={(event) => onOpen(row.id, event.currentTarget)}>
            <span className="fb-row__main">
                <TypeIcon type={row.type} />
                <span className="fb-row__text">
                    <span className="fb-row__title" dir="auto">
                        {row.title}
                    </span>
                    {/* One text: VoiceOver stops at every piece. */}
                    <span className="fb-row__ref">{`#${row.id} · ${t(`type.${row.type}`)}`}</span>
                </span>
            </span>
            <StatusBadge status={row.status} />
            {row.activity_at === null ? <span className="fb-row__time" /> : <RelativeTime iso={row.activity_at} className="fb-row__time" />}
            <span className={unread ? 'fb-row__replies fb-row__replies--new' : 'fb-row__replies'}>
                <Icon name="chat-bubble-left-right" />
                <span className="fb-row__count">{row.replies}</span>
                {unread && (
                    <>
                        <span className="fb-unread" aria-hidden="true" />
                        <span className="fb-sr-only">{t('reports.new_reply')}</span>
                    </>
                )}
            </span>
        </button>
    )
}

export function ReportList({ list, onOpen }: { list: Loaded<readonly ReportRow[]>; onOpen: (id: number, opener: HTMLElement) => void }) {
    const { t } = useScreen()
    const [filter, setFilter] = useState<Filter>('all')
    const under = (option: Filter) => (list.data ?? []).filter(({ status }) => option === 'all' || isOpen(status) === (option === 'open'))
    const rows = under(filter)

    return (
        <>
            <div className="fb-segmented" role="group" aria-label={t('reports.filter_label')}>
                {FILTERS.map((option) => (
                    <button
                        key={option}
                        type="button"
                        className={option === filter ? 'fb-segmented__btn fb-tint' : 'fb-segmented__btn'}
                        aria-pressed={option === filter}
                        onClick={() => setFilter(option)}
                    >
                        {t(`reports.filter.${option}`)}
                        {list.data !== null && (
                            <>
                                {' '}
                                <span className="fb-count">{under(option).length}</span>
                            </>
                        )}
                    </button>
                ))}
            </div>

            <div className="fb-rows">
                <div className="fb-rows__head" aria-hidden="true">
                    {COLUMNS.map((column) => (
                        <span key={column}>{t(`reports.columns.${column}`)}</span>
                    ))}
                </div>
                {list.error !== null && <LoadFailed error={list.error} onRetry={list.reload} />}
                {rows.map((row) => (
                    <Row key={row.id} row={row} onOpen={onOpen} />
                ))}
                {list.data !== null && list.error === null && rows.length === 0 && <p className="fb-empty">{t(NOTHING[filter])}</p>}
            </div>
        </>
    )
}
