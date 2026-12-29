import { memo, useState } from 'react'
import type { KeyboardEvent } from 'react'
import { day, serverNow, today } from '../../core'
import type { BoardCard, IconName, Label, Status } from '../../core'
import { Icon } from '../Icon'
import { Avatar } from '../parts/Avatar'
import { TYPE_ICONS } from '../parts/TypeIcon'
import { useScreen } from '../ScreenRoot'
import { AnswerBadge, PRIORITY_COLORS, Tag } from './labels'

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

const MOST_MEMBERS = 3

/** Without the assignee, who stands beside them. */
function Members({ names }: { names: readonly string[] }) {
    const { t } = useScreen()

    return names.length === 0 ? null : (
        <>
            {names.slice(0, MOST_MEMBERS).map((name, index) => (
                <Avatar key={index} name={name} />
            ))}
            {names.length > MOST_MEMBERS && (
                <span className="fb-card__more" aria-hidden="true">
                    +{names.length - MOST_MEMBERS}
                </span>
            )}
            <span className="fb-sr-only">
                {t('plan.members')}: {names.join(', ')}
            </span>
        </>
    )
}

/** The day has passed, and the work has not ended. */
export function isOverdue({ due_on, status }: { due_on: string | null; status: Status }): boolean {
    return due_on !== null && !['resolved', 'closed', 'declined'].includes(status) && due_on < today(serverNow())
}

/** The day work is due. Red says that it has passed, and a word does. */
export function Due({ on, late, className = '' }: { on: string; late: boolean; className?: string }) {
    const { config, t } = useScreen()

    return (
        <span className={`${late ? 'fb-due fb-due--late' : 'fb-due'} ${className}`.trim()}>
            <Icon name="calendar" />
            <span className="fb-sr-only">{t(late ? 'plan.overdue' : 'plan.due')}: </span>
            <time dateTime={on}>{day(on, config.locale)}</time>
        </span>
    )
}

function Tasks({ done, total }: { done: number; total: number }) {
    const { t } = useScreen()

    return (
        <span className={done === total ? 'fb-card__stat fb-card__stat--done' : 'fb-card__stat'}>
            <Icon name="check-circle" />
            <span aria-hidden="true" dir="ltr">
                {done}/{total}
            </span>
            <span className="fb-sr-only">{t('plan.progress', { done, total })}</span>
        </span>
    )
}

interface CardProps {
    card: BoardCard
    /** Every label of the board. */
    labels: readonly Label[]
    onOpen: (id: number) => void
    away: boolean
}

/** There can be hundreds, and a drag draws the columns again at every step. */
export const Card = memo(function Card({ card, labels, onOpen, away }: CardProps) {
    const { t } = useScreen()
    const { id, type, title, priority, reporter, assignee, cover, replies, internal, attachments, news, answer, prepared, due_on, members, tasks } = card
    const own = labels.filter((label) => card.labels.includes(label.id))

    function pressed(event: KeyboardEvent): void {
        if (event.key !== 'Enter' && event.key !== ' ') return
        event.preventDefault()
        onOpen(id)
    }

    return (
        <div
            className={away ? 'fb-card fb-card--away' : 'fb-card'}
            data-report={id}
            role="button"
            tabIndex={0}
            aria-keyshortcuts="Alt+ArrowUp Alt+ArrowDown"
            draggable
            onClick={() => onOpen(id)}
            onKeyDown={pressed}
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
                {own.length > 0 && (
                    <div className="fb-tags">
                        {own.map((label) => (
                            <Tag key={label.id} label={label} />
                        ))}
                    </div>
                )}
                <p className="fb-card__title" dir="auto">
                    {title}
                </p>
                <div className="fb-card__foot">
                    <span className="fb-card__ref">#{id}</span>
                    {due_on !== null && <Due on={due_on} late={isOverdue(card)} />}
                    {tasks !== null && <Tasks {...tasks} />}
                    <Stat name="comments" icon="chat-bubble-oval-left-ellipsis" count={replies} />
                    <Stat name="attachments" icon="paper-clip" count={attachments} />
                    <Stat name="internal" icon="lock-closed" count={internal} />
                    <span className="fb-card__people">
                        <Person role="reporter" name={reporter} />
                        <Person role="assignee" name={assignee} />
                        <Members names={members.filter((name) => name !== assignee)} />
                    </span>
                </div>
            </div>
        </div>
    )
})
