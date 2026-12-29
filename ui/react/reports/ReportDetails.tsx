import { useEffect, useRef, useState } from 'react'
import type { ReactNode } from 'react'
import { answerReport, BLANK, filesBeside, openReport, ReportApiError, replyToReport, sendComment, withBelow } from '../../core'
import type { OutgoingFile, ReporterAnswer, ReporterComment, ReporterReport, Status, Written } from '../../core'
import { Icon } from '../Icon'
import { Composer } from '../parts/Composer'
import { EditableText, EditTools } from '../parts/EditText'
import type { SentText } from '../parts/EditText'
import { Files } from '../parts/Files'
import { LightboxProvider } from '../parts/Lightbox'
import { RelativeTime } from '../parts/RelativeTime'
import { Text } from '../parts/Text'
import { useScreen } from '../ScreenRoot'
import { Outcome, Question } from './Answer'
import { isOpen } from './ReportList'

const STEPS: readonly Status[] = ['new', 'in_review', 'in_progress', 'resolved']

function Progress({ report: { status, closed_at } }: { report: ReporterReport }) {
    const { t } = useScreen()
    if (status === 'closed' || status === 'declined') {
        return (
            <p className={status === 'declined' ? 'fb-notice fb-banner fb-notice--danger' : 'fb-notice fb-banner'}>
                <span>{t(`item.${status}_banner`)}</span> <RelativeTime iso={closed_at} />
            </p>
        )
    }

    const at = STEPS.indexOf(status)

    return (
        <ol className="fb-steps" aria-label={t('item.steps_label')}>
            {STEPS.map((step, index) => {
                const done = index < at || (index === at && step === 'resolved')
                const state = done ? ' fb-step--done' : index === at ? ' fb-step--current' : ''

                return (
                    <li key={step} className={`fb-step${state}`} aria-current={index === at ? 'step' : 'false'}>
                        <span className="fb-step__bar" aria-hidden="true" />
                        {t(`status.${step}`)}
                    </li>
                )
            })}
        </ol>
    )
}

function Message({ comment, report, readBefore, sent }: { comment: ReporterComment; report: number; readBefore: string | null; sent: boolean }) {
    const { t } = useScreen()
    const { id, role, mine, body, format, edited_at, editable, created_at, attachments } = comment
    const text: SentText = { kind: 'comment', id, report, text: body, format, edited_at, editable, files: attachments }
    const isNew = readBefore !== null && role !== 'reporter' && created_at !== null && Date.parse(created_at) > Date.parse(readBefore)
    const message = useRef<HTMLElement>(null)
    useEffect(() => {
        if (sent) message.current?.scrollIntoView({ block: 'nearest' })
    }, [sent])

    return (
        <article ref={message} className={`fb-msg fb-msg--${mine ? 'mine' : 'theirs'}`}>
            <p className="fb-msg__who">
                <span className="fb-msg__author">{mine ? t('item.you') : t(`role.${role}`)}</span> <RelativeTime iso={created_at} />
                {isNew && (
                    <>
                        {' '}
                        <span className="fb-new">{t('item.new')}</span>
                    </>
                )}
                <EditTools sent={text} />
            </p>
            <EditableText sent={text}>
                <div className={mine ? 'fb-msg__bubble' : 'fb-msg__bubble fb-tint'}>
                    {body.trim() !== '' && <Text text={body} format={format} files={attachments} />}
                    <Files files={filesBeside(attachments, body, format)} />
                </div>
            </EditableText>
        </article>
    )
}

export function isLate(error: unknown): boolean {
    return error instanceof ReportApiError && error.code === 'late'
}

/** What became of a write, and whether the drawer was closed before it was known. The page has told why then. */
export interface Saved {
    failure: unknown
    closed: boolean
}

interface ReportDetailsProps {
    report: ReporterReport
    /** What is in the reply box. */
    reply: Written
    onReply: (edit: (written: Written) => Written) => void
    save: (write: () => Promise<ReporterReport>) => Promise<Saved>
    onProblem: (text: string) => void
    /** What stands above the report. */
    children: ReactNode
}

/** One opening of a report: what it shows until it is closed. */
export function ReportDetails({ report, reply, onReply, save, onProblem, children }: ReportDetailsProps) {
    const { ago, api, errorText, t } = useScreen()
    const { id, title, description, format, edited_at, editable, attachments, asked_at, comments } = report
    const text: SentText = { kind: 'report', id, report: id, title, text: description ?? '', format, edited_at, editable, files: attachments }
    // Every answer of the server moves the mark; what was new at the opening stays new.
    const [readBefore] = useState(report.read_before)
    const [sentId, setSentId] = useState<number | null>(null)
    const [notice, setNotice] = useState<string | null>(null)
    const [outcome, setOutcome] = useState<ReporterAnswer | 'late' | null>(null)
    const [lateAnswers, setLateAnswers] = useState(0)

    async function send({ text: body, format }: Written, files: readonly OutgoingFile[], onProgress: (percent: number) => void): Promise<string | null> {
        let lost = false
        const { failure, closed } = await save(async () => {
            const { posted, failed } = await sendComment(api, files, (first, progress) => replyToReport(api, id, { body, format, file: first?.file ?? null, key: first?.key }, progress), onProgress)
            lost = failed.length > 0
            setSentId(posted.comment_id)

            return files.length > 1 ? openReport(api, id).catch(() => posted.report) : posted.report
        })
        if (failure !== null) return errorText(failure, 'write')

        // A late answer can have put its note behind the text meanwhile.
        onReply((written) => {
            if (!`${written.text}\n\n`.startsWith(`${body}\n\n`)) return written
            const rest = written.text.slice(body.length + 2)

            return rest === '' ? BLANK : { ...written, text: rest }
        })
        setNotice(lost ? t('composer.images_failed') : null)
        if (lost && closed) onProblem(t('composer.images_failed'))

        return null
    }

    async function answer(fixed: boolean, note: string): Promise<string | null> {
        const noted = note.trim() !== ''
        const { failure, closed } = await save(() => answerReport(api, id, { fixed, asked_at: asked_at as string, ...(noted ? { note } : {}) }))
        const late = isLate(failure)
        // What was typed is kept, unsent, in the reply box.
        if (noted && (late || (closed && failure !== null))) onReply((written) => withBelow(written, note))
        if (failure !== null && !late) return errorText(failure, 'write')

        setOutcome(late ? 'late' : fixed ? 'fixed' : 'not_fixed')
        if (late) setLateAnswers((count) => count + 1)

        return null
    }

    return (
        <LightboxProvider>
            <div className="fb-sheet__body">
                {children}
                <Progress report={report} />

                {outcome === 'late' && <Outcome key={`late-${lateAnswers}`} text={t('answer.late')} warning />}
                {asked_at !== null && <Question key={asked_at} onAnswer={answer} />}
                {asked_at === null && report.confirmed && <Outcome text={t('answer.thanks')} focus={outcome === 'fixed'} />}
                {asked_at === null && !report.confirmed && outcome === 'not_fixed' && isOpen(report.status) && <Outcome text={t('answer.reopened')} />}

                <div className="fb-meta">
                    <span>
                        <Icon name="clock" />
                        {t('item.sent_at', { time: report.created_at === null ? '' : ago(report.created_at) })}
                    </span>
                    {report.page_url !== null && (
                        <span>
                            <Icon name="link" />
                            <span className="fb-meta__url" dir="ltr">
                                {report.page_url}
                            </span>
                        </span>
                    )}
                </div>

                <section className="fb-section">
                    <div className="fb-section-head">
                        <h3 className="fb-section-title">{t('item.description')}</h3>
                        <EditTools sent={text} />
                    </div>
                    <EditableText sent={text}>
                        <Text text={description ?? t('item.no_description')} format={format} files={attachments} />
                        <Files files={filesBeside(attachments, description, format)} />
                    </EditableText>
                </section>

                <section className="fb-section">
                    <h3 className="fb-section-title">{t('item.conversation')}</h3>
                    {comments.length === 0 ? (
                        <p className="fb-waiting">
                            <Icon name="clock" />
                            {t('item.waiting')}
                        </p>
                    ) : (
                        <div className="fb-chat">
                            {comments.map((comment) => (
                                <Message key={comment.id} comment={comment} report={id} readBefore={readBefore} sent={comment.id === sentId} />
                            ))}
                        </div>
                    )}
                </section>
            </div>

            <Composer
                variant="reporter"
                label={t('composer.reply_label')}
                placeholder={t('composer.placeholder_reporter')}
                written={reply}
                onWritten={(written) => onReply(() => written)}
                onSend={send}
                notice={notice}
            />
        </LightboxProvider>
    )
}
