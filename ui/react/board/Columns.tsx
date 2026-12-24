import { useState } from 'react'
import type { DragEvent } from 'react'
import type { BoardCard, Status } from '../../core'
import { STATUS_COLORS } from '../parts/StatusBadge'
import { useScreen } from '../ScreenRoot'
import { Card } from './Card'
import { isOneOf, STATUSES } from './labels'

interface ColumnsProps {
    cards: readonly BoardCard[]
    onOpen: (id: number) => void
    /** A card was dropped on a column; `shown` is the status it had when it was picked up. */
    onMove: (id: number, status: Status, shown: Status) => void
}

/** A file, a text or an image of the page can be dragged over the board too. */
function isCard({ dataTransfer }: DragEvent): boolean {
    return dataTransfer.types.includes('id')
}

export function Columns({ cards, onOpen, onMove }: ColumnsProps) {
    const { t } = useScreen()
    // What is inside a column has these events too, so they are counted.
    const [over, setOver] = useState<{ status: Status; depth: number } | null>(null)

    function entered(event: DragEvent, status: Status): void {
        // Safari asks this event too, and not only the next `dragover`, whether the card may be dropped here.
        event.preventDefault()
        if (isCard(event)) setOver((now) => ({ status, depth: now?.status === status ? now.depth + 1 : 1 }))
    }

    function left(event: DragEvent, status: Status): void {
        if (isCard(event)) setOver((now) => (now?.status !== status ? now : now.depth === 1 ? null : { status, depth: now.depth - 1 }))
    }

    function dropped(event: DragEvent, status: Status): void {
        event.preventDefault()
        setOver(null)
        const shown = event.dataTransfer.getData('shown')
        if (isOneOf(STATUSES, shown)) onMove(Number(event.dataTransfer.getData('id')), status, shown)
    }

    return (
        <div className="fb-kanban__columns" onDragEnd={() => setOver(null)}>
            {STATUSES.map((status) => {
                const own = cards.filter((card) => card.status === status)

                return (
                    <section
                        key={status}
                        className={over?.status === status ? 'fb-col fb-col--over' : 'fb-col'}
                        data-status={status}
                        onDragEnter={(event) => entered(event, status)}
                        onDragLeave={(event) => left(event, status)}
                        onDragOver={(event) => event.preventDefault()}
                        onDrop={(event) => dropped(event, status)}
                    >
                        <header className="fb-col__header">
                            <span className={`fb-dot fb-dot--${STATUS_COLORS[status]}`} aria-hidden="true" />
                            <h3 className="fb-col__title">{t(`status.${status}`)}</h3>
                            <span className="fb-col__count">{own.length}</span>
                        </header>
                        <div className="fb-col__body">
                            {own.length === 0 ? <p className="fb-col__empty">{t('board.empty_column')}</p> : own.map((card) => <Card key={card.id} card={card} onOpen={onOpen} />)}
                        </div>
                    </section>
                )
            })}
        </div>
    )
}
