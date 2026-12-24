import { memo, useState } from 'react'
import type { DragEvent, KeyboardEvent } from 'react'
import type { BoardCard, IconName } from '../../core'
import { Icon } from '../Icon'
import { Avatar } from '../parts/Avatar'
import { TYPE_ICONS } from '../parts/TypeIcon'
import { useScreen } from '../ScreenRoot'
import { AnswerBadge, PRIORITY_COLORS } from './labels'

function News({ news }: { news: NonNullable<BoardCard['news']> }) {
    const { t } = useScreen()
    if (news.new) {
        return (
            <span className="fb-card__news fb-card__news--new">
                <span aria-hidden="true">{t('kanban.new')}</span>
                <span className="fb-sr-only">{t('kanban.new_report')}</span>
            </span>
        )
    }

    return news.unread === 0 ? null : (
        <span className="fb-card__news">
            <Icon name="bell" />
            <span aria-hidden="true">{news.unread >= 100 ? '99+' : news.unread}</span>
            <span className="fb-sr-only">{t('kanban.unread', { count: news.unread })}</span>
        </span>
    )
}

/** Decorative, since the title follows; so nothing is better than a broken image. */
function Cover({ url }: { url: string }) {
    const [broken, setBroken] = useState(false)

    return broken ? null : (
        <img className="fb-card__cover" loading="lazy" decoding="async" src={url} alt="" draggable={false} onError={() => setBroken(true)} />
    )
}

function Stat({ name, icon, count }: { name: 'comments' | 'attachments' | 'internal'; icon: IconName; count: number }) {
    const { t } = useScreen()

    return count === 0 ? null : (
        <span className={name === 'internal' ? 'fb-card__stat fb-card__stat--internal' : 'fb-card__stat'}>
            <Icon name={icon} />
            <span aria-hidden="true">{count}</span>
            <span className="fb-sr-only">{t(`kanban.${name}`, { count })}</span>
        </span>
    )
}

function Person({ role, name }: { role: 'reporter' | 'assignee'; name: string | null }) {
    const { t } = useScreen()

    return name === null ? null : (
        <>
            <Avatar name={name} />
            <span className="fb-sr-only">{t(`kanban.${role}`, { name })}</span>
        </>
    )
}

/** There can be hundreds, and a drag draws the columns again at every step. */
export const Card = memo(function Card({ card, onOpen }: { card: BoardCard; onOpen: (id: number) => void }) {
    const { t } = useScreen()
    const [dragging, setDragging] = useState(false)
    const { id, type, title, status, priority, reporter, assignee, cover, replies, internal, attachments, news, answer, prepared } = card

    function picked({ dataTransfer }: DragEvent): void {
        setDragging(true)
        dataTransfer.effectAllowed = 'move'
        dataTransfer.setData('id', String(id))
        dataTransfer.setData('shown', status)
    }

    function pressed(event: KeyboardEvent): void {
        if (event.key !== 'Enter' && event.key !== ' ') return
        event.preventDefault()
        onOpen(id)
    }

    return (
        <div
            className={dragging ? 'fb-card fb-card--dragging' : 'fb-card'}
            data-report={id}
            role="button"
            tabIndex={0}
            draggable
            onClick={() => onOpen(id)}
            onKeyDown={pressed}
            onDragStart={picked}
            onDragEnd={() => setDragging(false)}
        >
            {news !== null && <News news={news} />}
            {cover !== null && <Cover key={cover.url} url={cover.url} />}
            <div className="fb-card__body">
                <div className="fb-card__chips">
                    {priority !== null && <span className={`fb-badge fb-badge--${PRIORITY_COLORS[priority]} fb-card__prio`}>{t(`priority.${priority}`)}</span>}
                    <span className="fb-card__type">
                        <Icon name={TYPE_ICONS[type]} />
                        {t(`type.${type}`)}
                    </span>
                    {answer !== null && <AnswerBadge answer={answer} className="fb-card__prio" />}
                    {prepared && <span className="fb-badge fb-badge--info fb-card__prio">{t('outcomes.ready')}</span>}
                </div>
                <p className="fb-card__title" dir="auto">
                    {title}
                </p>
                <div className="fb-card__foot">
                    <span className="fb-card__ref">#{id}</span>
                    <Stat name="comments" icon="chat-bubble-oval-left-ellipsis" count={replies} />
                    <Stat name="attachments" icon="paper-clip" count={attachments} />
                    <Stat name="internal" icon="lock-closed" count={internal} />
                    <span className="fb-card__people">
                        <Person role="reporter" name={reporter} />
                        <Person role="assignee" name={assignee} />
                    </span>
                </div>
            </div>
        </div>
    )
})
