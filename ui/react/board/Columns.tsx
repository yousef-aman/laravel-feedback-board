import { Fragment, useLayoutEffect, useRef, useState } from 'react'
import type { DragEvent, KeyboardEvent } from 'react'
import type { BoardCard, CardPlace, Label, Status } from '../../core'
import { STATUS_COLORS } from '../parts/StatusBadge'
import { useScreen } from '../ScreenRoot'
import { Card } from './Card'
import { isOneOf, STATUSES } from './labels'

interface ColumnsProps {
    cards: readonly BoardCard[]
    labels: readonly Label[]
    onOpen: (id: number) => void
    /** A card was put somewhere else; `shown` is the status it had when it was picked up. */
    onMove: (id: number, status: Status, shown: Status, place: CardPlace) => void
}

/** Before which of the other cards of a column. */
interface Spot {
    status: Status
    index: number
}

/** A file, a text or an image of the page can be dragged over the board too. */
function isCard({ dataTransfer }: DragEvent): boolean {
    return dataTransfer.types.includes('id')
}

function cardAt({ target }: { target: EventTarget }): HTMLElement | null {
    return (target as Element).closest<HTMLElement>('[data-report]')
}

/** The column under the pointer; between two of them and below a short one, the nearest. */
function columnAt({ target, clientX, currentTarget }: DragEvent): HTMLElement {
    const beside = (column: Element) => {
        const { left, right } = column.getBoundingClientRect()

        return Math.max(left - clientX, clientX - right)
    }

    return (
        (target as Element).closest<HTMLElement>('[data-status]') ??
        (Array.from(currentTarget.children) as HTMLElement[]).reduce((best, column) => (beside(column) < beside(best) ? column : best))
    )
}

function spotAt(event: DragEvent, id: number | undefined): Spot {
    const column = columnAt(event)
    const others = Array.from(column.querySelectorAll<HTMLElement>('[data-report]')).filter((card) => card.dataset['report'] !== String(id))
    const index = others.findIndex((card) => {
        const { top, height } = card.getBoundingClientRect()

        return event.clientY < top + height / 2
    })

    return { status: column.dataset['status'] as Status, index: index === -1 ? others.length : index }
}

export function Columns({ cards, labels, onOpen, onMove }: ColumnsProps) {
    const { t } = useScreen()
    const root = useRef<HTMLDivElement>(null)
    const [dragged, setDragged] = useState<{ id: number; height: number } | null>(null)
    const [spot, setSpot] = useState<Spot | null>(null)
    const stepped = useRef<number | null>(null)

    useLayoutEffect(() => {
        if (stepped.current === null) return
        // The browser drops the focus of an element that moves.
        root.current?.querySelector<HTMLElement>(`[data-report="${stepped.current}"]`)?.focus()
        stepped.current = null
    }, [cards])

    const inColumn = (status: Status) => cards.filter((card) => card.status === status)

    function put(id: number, { status, index }: Spot, shown: Status): void {
        const column = inColumn(status)
        if (column[index]?.id === id) return
        const others = column.filter((card) => card.id !== id)
        onMove(id, status, shown, { above: others[index - 1]?.id ?? null, below: others[index]?.id ?? null })
    }

    function picked(event: DragEvent): void {
        const card = cardAt(event)
        const id = Number(card?.dataset['report'])
        const shown = cards.find((one) => one.id === id)?.status
        if (card === null || shown === undefined) return
        event.dataTransfer.effectAllowed = 'move'
        event.dataTransfer.setData('id', String(id))
        event.dataTransfer.setData('shown', shown)
        setDragged({ id, height: card.offsetHeight })
    }

    /** Safari asks `dragenter` too, and not only the next `dragover`, whether the card may be dropped here. */
    function over(event: DragEvent): void {
        event.preventDefault()
        if (!isCard(event)) return
        const next = spotAt(event, dragged?.id)
        setSpot((now) => (now?.status === next.status && now.index === next.index ? now : next))
    }

    /** What is inside has this event too, and Safari does not say where the pointer goes. */
    function left({ currentTarget, clientX, clientY }: DragEvent): void {
        const board = currentTarget.getBoundingClientRect()
        if (clientX < board.left || clientX > board.right || clientY < board.top || clientY > board.bottom) setSpot(null)
    }

    function ended(): void {
        setDragged(null)
        setSpot(null)
    }

    function dropped(event: DragEvent): void {
        event.preventDefault()
        ended()
        const id = Number(event.dataTransfer.getData('id'))
        const shown = event.dataTransfer.getData('shown')
        if (isOneOf(STATUSES, shown)) put(id, spotAt(event, id), shown)
    }

    function pressed(event: KeyboardEvent): void {
        if (!event.altKey || (event.key !== 'ArrowUp' && event.key !== 'ArrowDown')) return
        const id = Number(cardAt(event)?.dataset['report'])
        const status = cards.find((card) => card.id === id)?.status
        if (status === undefined) return
        event.preventDefault()
        const column = inColumn(status)
        const index = column.findIndex((card) => card.id === id) + (event.key === 'ArrowUp' ? -1 : 1)
        if (event.repeat || column[index] === undefined) return
        stepped.current = id
        put(id, { status, index }, status)
    }

    return (
        <div
            ref={root}
            className={spot === null ? 'fb-kanban__columns' : 'fb-kanban__columns fb-kanban__columns--dropping'}
            onDragStart={picked}
            onDragEnter={over}
            onDragOver={over}
            onDragLeave={left}
            onDrop={dropped}
            onDragEnd={ended}
            onKeyDown={pressed}
        >
            {STATUSES.map((status) => {
                const own = inColumn(status)
                const others = own.filter((card) => card.id !== dragged?.id)
                const gap = spot?.status === status ? <div className="fb-card-gap" style={{ blockSize: dragged?.height }} /> : null
                const next = others[spot?.index ?? 0]

                return (
                    <section key={status} className="fb-col" data-status={status}>
                        <header className="fb-col__header">
                            <span className={`fb-dot fb-dot--${STATUS_COLORS[status]}`} aria-hidden="true" />
                            <h3 className="fb-col__title">{t(`status.${status}`)}</h3>
                            <span className="fb-col__count">{own.length}</span>
                        </header>
                        <div className="fb-col__body">
                            {own.map((card) => (
                                <Fragment key={card.id}>
                                    {card === next && gap}
                                    <Card card={card} labels={labels} onOpen={onOpen} away={spot !== null && card.id === dragged?.id} />
                                </Fragment>
                            ))}
                            {next === undefined && gap}
                            {own.length === 0 && gap === null && <p className="fb-col__empty">{t('board.empty_column')}</p>}
                        </div>
                    </section>
                )
            })}
        </div>
    )
}
