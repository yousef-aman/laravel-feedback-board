import { useState } from 'react'
import { day, filesBeside } from '../../core'
import type { AgentAuthor, FeedActivity, FeedComment, FeedEntry, ReportType } from '../../core'
import { Icon } from '../Icon'
import { Avatar } from '../parts/Avatar'
import { EditableText, EditTools } from '../parts/EditText'
import type { SentText } from '../parts/EditText'
import { Files } from '../parts/Files'
import { RelativeTime } from '../parts/RelativeTime'
import { Text } from '../parts/Text'
import { useScreen } from '../ScreenRoot'
import type { Screen } from '../ScreenRoot'
import { isolate, isOneOf, PRIORITIES, TYPES } from './labels'

const HIDDEN = 'feedback-board.activity-hidden'

/** Whether the feed shows activities, and the switch for it. A browser can refuse to remember. */
export function useActivities(): [shown: boolean, toggle: () => void] {
    const [shown, setShown] = useState(() => {
        try {
            return localStorage.getItem(HIDDEN) !== '1'
        } catch {
            return true
        }
    })

    function toggle(): void {
        setShown(!shown)
        try {
            localStorage.setItem(HIDDEN, shown ? '1' : '0')
        } catch {
            // It works for this opening.
        }
    }

    return [shown, toggle]
}

function person({ t }: Pick<Screen, 't'>, name: string | null): string {
    return name === null || name.trim() === '' ? t('activity.someone') : isolate(name)
}

/** Whose agent wrote a reply, and with which key. */
export function writtenBy(screen: Pick<Screen, 't'>, { name, key }: AgentAuthor): string {
    return screen.t('outcomes.written_by', { name: person(screen, name), key: isolate(key) })
}

function sentence(screen: Screen, { action, actor: name, from, to, assignee }: FeedActivity): string {
    const say = (key: string, values: Readonly<Record<string, string>> = {}) => screen.t(`activity.sentence.${key}`, { actor: person(screen, name), ...values })
    const label = (group: string, value: string | null) => (value === null ? '' : screen.t(`${group}.${value}`))

    switch (action) {
        case 'status_changed':
            return from === null ? say('status_set', { to: label('status', to) }) : say('status_changed', { from: label('status', from), to: label('status', to) })
        case 'assigned':
            return say('assigned', { assignee: person(screen, assignee) })
        case 'priority_changed':
            return isOneOf(PRIORITIES, to) ? say('priority_changed', { to: label('priority', to) }) : say('priority_cleared')
        case 'type_changed':
            return say('type_changed', { to: isOneOf<ReportType>(TYPES, to) ? label('type', to) : (to ?? '') })
        case 'due_changed':
            return to === null ? say('due_cleared') : say('due_set', { day: day(to, screen.config.locale) })
        case 'member_added':
        case 'member_removed':
            return say(action, { member: person(screen, assignee) })
        default:
            return say(action)
    }
}

function Comment({ comment, report }: { comment: FeedComment; report: number }) {
    const screen = useScreen()
    const { t } = screen
    const { id, role, internal, body, format, edited_at, editable, created_at, attachments, written_by } = comment
    const text: SentText = { kind: 'comment', id, report, text: body, format, edited_at, editable, files: attachments }
    const name = comment.name ?? t(`role.${role}`)

    return (
        <article className={internal ? 'fb-entry fb-entry--internal' : 'fb-entry'}>
            <Avatar name={name} size="lg" />
            <div className="fb-entry__body">
                <p className="fb-entry__head">
                    <bdi className="fb-entry__name">{name}</bdi>
                    <span className={role === 'reporter' ? 'fb-role' : 'fb-role fb-role--team fb-tint'}>{t(`role.${role}`)}</span>
                    <RelativeTime iso={created_at} />
                    {written_by !== null && <span className="fb-muted">{writtenBy(screen, written_by)}</span>}
                    {internal && (
                        <span className="fb-lock-tag">
                            <Icon name="lock-closed" />
                            {t('detail.internal_tag')}
                        </span>
                    )}
                    <EditTools sent={text} />
                </p>
                <EditableText sent={text}>
                    <div className="fb-entry__text">
                        {body.trim() !== '' && <Text text={body} format={format} files={attachments} />}
                        <Files files={filesBeside(attachments, body, format)} />
                    </div>
                </EditableText>
            </div>
        </article>
    )
}

function Activity({ activity }: { activity: FeedActivity }) {
    const screen = useScreen()

    return (
        <p className="fb-entry fb-entry--activity">
            <span className="fb-entry__dot" aria-hidden="true" />
            <span>
                <span className="fb-entry__sentence">{sentence(screen, activity)}</span>
                {activity.created_at !== null && (
                    <>
                        {' · '}
                        <RelativeTime iso={activity.created_at} />
                    </>
                )}
            </span>
        </p>
    )
}

/** Comments, internal notes and what was done, the newest first. */
export function Feed({ report, entries, activities }: { report: number; entries: readonly FeedEntry[]; activities: boolean }) {
    const { t } = useScreen()

    return (
        <div className="fb-feed">
            {entries.length === 0 && <p className="fb-muted">{t('detail.empty_feed')}</p>}
            {entries.map((entry) => {
                if (entry.kind === 'comment') return <Comment key={`comment-${entry.id}`} comment={entry} report={report} />

                return activities && <Activity key={`activity-${entry.id}`} activity={entry} />
            })}
        </div>
    )
}
