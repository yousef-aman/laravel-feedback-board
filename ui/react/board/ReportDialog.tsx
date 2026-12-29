import { useEffect, useId, useRef, useState } from 'react'
import type { ReactNode, Ref } from 'react'
import { BLANK, isEmpty, setAssignee, setPriority } from '../../core'
import type { BoardScreenConfig, DeveloperReport, OutgoingFile, Priority, Status, Written } from '../../core'
import { Icon } from '../Icon'
import { Avatar } from '../parts/Avatar'
import { Composer } from '../parts/Composer'
import { Dialog } from '../parts/Drawer'
import { EditsProvider } from '../parts/EditText'
import { LightboxProvider, Thumb } from '../parts/Lightbox'
import { LoadFailed } from '../parts/LoadFailed'
import { useScreen } from '../ScreenRoot'
import { Checklists } from './Checklists'
import { Context, Description, Gallery, Headline, PullRequest } from './Facts'
import { Feed, useActivities } from './Feed'
import { AnswerBadge, PRIORITIES, reason, refusalOf, STATUSES } from './labels'
import { Plan } from './Plan'
import { PreparedReply } from './PreparedReply'
import type { Note, Reports } from './useReports'

function CloseButton({ onClose, buttonRef }: { onClose: () => void; buttonRef?: Ref<HTMLButtonElement> }) {
    const { t } = useScreen()

    return (
        <button ref={buttonRef} type="button" className="fb-round-btn" onClick={onClose}>
            <Icon name="x-mark" />
            <span className="fb-sr-only">{t('close')}</span>
        </button>
    )
}

/** What is typed below a report. */
interface Draft extends Note {
    sending: boolean
}

interface OpeningProps {
    reports: Reports
    draft: Draft
    onDraft: (change: Partial<Draft>) => void
    onClose: () => void
}

interface DetailsProps extends OpeningProps {
    report: DeveloperReport
    titleId: string
    closeButton: Ref<HTMLButtonElement>
    /** Stands above the feed. */
    children: ReactNode
}

function Details({ report, reports, draft, onDraft, titleId, closeButton, onClose, children }: DetailsProps) {
    const screen = useScreen<BoardScreenConfig>()
    const { api, config, t } = screen
    const uid = useId()
    const { id, status, priority, reporter, assignee, answer, cover } = report
    const { internal, sending } = draft
    const [imagesLost, setImagesLost] = useState(false)
    // Below the cover, and below the prepared reply. Both are gone with the next action.
    const [problem, setProblem] = useState<string | null>(null)
    const [notice, setNotice] = useState<string | null>(null)
    const told = problem ?? (reports.problem?.id === id ? reports.problem.text : null)
    const [activities, toggleActivities] = useActivities()
    const assigning = useRef(false)
    const statuses = useRef<HTMLSelectElement>(null)
    useEffect(() => {
        // The button that loaded it again had the focus, and is gone.
        if (document.activeElement === document.body) statuses.current?.focus()
    }, [])

    function begin(): void {
        setProblem(null)
        setNotice(null)
        reports.dismiss(id)
    }

    async function change(run: () => Promise<void>): Promise<boolean> {
        begin()
        try {
            await run()

            return true
        } catch (error) {
            const say = refusalOf(error) === 'busy' ? setNotice : setProblem
            say(reason(screen, error, id, 'outcomes.busy'))

            return false
        }
    }

    async function assign(assignee: 'me' | null): Promise<void> {
        // Known before the next render: the feed gets a line for every request, also for the second click of two.
        if (assigning.current) return
        assigning.current = true
        await change(() => reports.save(() => setAssignee(api, id, assignee)))
        assigning.current = false
    }

    async function send(written: Written, files: readonly OutgoingFile[], onProgress: (percent: number) => void): Promise<string | null> {
        begin()
        // Kept outside this opening: the dialog can be closed and opened again before the answer.
        onDraft({ sending: true })
        try {
            setImagesLost(!(await reports.comment({ written, internal }, files, onProgress)))
            onDraft({ written: BLANK, sending: false })

            return null
        } catch (error) {
            onDraft({ sending: false })

            return reason(screen, error, id)
        }
    }

    return (
        <>
            <div className={cover === null ? 'fb-cover fb-cover--empty' : 'fb-cover'}>
                <div className="fb-cover__bar">
                    <label className="fb-sr-only" htmlFor={`${uid}-status`}>
                        {t('board.status')}
                    </label>
                    <select
                        ref={statuses}
                        id={`${uid}-status`}
                        className="fb-select fb-cover__status"
                        data-status={status}
                        value={status}
                        onChange={(event) => {
                            const chosen = event.currentTarget.value as Status
                            void change(() => reports.changeStatus(chosen, status))
                        }}
                    >
                        {STATUSES.map((one) => (
                            <option key={one} value={one}>
                                {t(`status.${one}`)}
                            </option>
                        ))}
                    </select>
                    {answer !== null && (
                        <span className="fb-cover__answer">
                            <AnswerBadge answer={answer} />
                        </span>
                    )}
                    <CloseButton onClose={onClose} buttonRef={closeButton} />
                </div>
                {cover !== null && <Thumb attachment={cover} />}
            </div>
            {told !== null && (
                <p className="fb-notice fb-notice--warning fb-cover__error" role="alert">
                    {told}
                </p>
            )}

            <div className="fb-dialog__cols">
                <div className="fb-dialog__main">
                    <Headline report={report} titleId={titleId} />
                    <div className="fb-props">
                        <div className="fb-prop">
                            <label className="fb-prop__label" htmlFor={`${uid}-priority`}>
                                {t('board.priority')}
                            </label>
                            <select
                                id={`${uid}-priority`}
                                className="fb-select"
                                value={priority ?? ''}
                                onChange={(event) => {
                                    const chosen = event.currentTarget.value === '' ? null : (event.currentTarget.value as Priority)
                                    void change(() =>
                                        reports.save(
                                            () => setPriority(api, id, chosen),
                                            (now) => ({ ...now, priority: chosen }),
                                        ),
                                    )
                                }}
                            >
                                <option value="">{t('board.no_priority')}</option>
                                {PRIORITIES.map((one) => (
                                    <option key={one} value={one}>
                                        {t(`priority.${one}`)}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="fb-prop">
                            <span className="fb-prop__label">{t('board.assignee')}</span>
                            <div className="fb-prop__who">
                                {assignee === null ? (
                                    <span className="fb-muted">{t('board.unassigned')}</span>
                                ) : (
                                    <>
                                        <Avatar name={assignee} />
                                        <bdi>{assignee}</bdi>
                                    </>
                                )}
                                <button type="button" className="fb-btn fb-btn--sm" onClick={() => void assign(assignee === null ? 'me' : null)}>
                                    {t(assignee === null ? 'board.assign_me' : 'board.unassign')}
                                </button>
                            </div>
                        </div>
                        <div className="fb-prop">
                            <span className="fb-prop__label">{t('detail.reporter')}</span>
                            <div className="fb-prop__who">
                                {reporter === null ? (
                                    <span className="fb-muted">{t('activity.someone')}</span>
                                ) : (
                                    <>
                                        <Avatar name={reporter} />
                                        <bdi>{reporter}</bdi>
                                    </>
                                )}
                            </div>
                        </div>
                        {config.planning === true && <Plan report={report} reports={reports} change={change} />}
                    </div>
                    <Description report={report} />
                    {config.planning === true && <Checklists report={report} reports={reports} change={change} />}
                    <Gallery files={report.attachments} />
                    <Context rows={report.context} />
                    <PullRequest url={report.pull_request} />
                </div>

                <aside className="fb-dialog__side" aria-labelledby={`${uid}-side`}>
                    <div className="fb-side-head">
                        <h3 id={`${uid}-side`} className="fb-side-head__title">
                            <Icon name="chat-bubble-left-right" />
                            {t('detail.side_title')}
                        </h3>
                        <button type="button" className="fb-btn fb-btn--sm" onClick={toggleActivities}>
                            {t(activities ? 'detail.hide_activity' : 'detail.show_activity')}
                        </button>
                    </div>
                    <Composer
                        variant="developer"
                        className={internal ? 'fb-dev-composer--internal' : ''}
                        label={t('detail.comment_label')}
                        placeholder={t('detail.placeholder')}
                        written={draft.written}
                        onWritten={(written) => onDraft({ written })}
                        onSend={send}
                        locked={sending}
                        notice={imagesLost ? t('composer.images_failed') : null}
                        controls={
                            <div className="fb-segmented" role="group" aria-label={t('detail.mode_label')}>
                                <button type="button" className={internal ? 'fb-segmented__btn' : 'fb-segmented__btn fb-tint'} aria-pressed={!internal} onClick={() => onDraft({ internal: false })}>
                                    <Icon name="chat-bubble-left-right" />
                                    {t('detail.mode_reply')}
                                </button>
                                <button type="button" className="fb-segmented__btn fb-segmented__btn--internal" aria-pressed={internal} onClick={() => onDraft({ internal: true })}>
                                    <Icon name="lock-closed" />
                                    {t('detail.mode_internal')}
                                </button>
                            </div>
                        }
                        hint={<span className="fb-hint">{t(internal ? 'detail.hint_internal' : 'detail.hint_reply')}</span>}
                    />
                    <PreparedReply id={id} reply={report.prepared} save={reports.save} notice={notice} onNotice={setNotice} />
                    {children}
                    <Feed report={id} entries={report.feed} activities={activities} />
                </aside>
            </div>
        </>
    )
}

/** One opening of a report. It is there as soon as the report is, or why that could not be loaded. */
function Opening({ id, ...opening }: OpeningProps & { id: number }) {
    const { config } = useScreen<BoardScreenConfig>()
    const { reports, onClose } = opening
    const titleId = useId()
    const closeButton = useRef<HTMLButtonElement>(null)
    const [retried, setRetried] = useState(false)
    const { data, error, reload } = reports.report

    function retry(): void {
        setRetried(true)
        reload()
    }

    const failed = error !== null && <LoadFailed error={error} onRetry={retry} focus={closeButton} />

    return (
        <LightboxProvider>
            <Dialog open={data !== null || error !== null || retried} onClose={onClose} labelledBy={titleId}>
                <div className="fb-scope fb-detail" data-fb-theme={config.theme} dir={config.dir}>
                    {data !== null ? (
                        <Details report={data} titleId={titleId} closeButton={closeButton} {...opening}>
                            {failed}
                        </Details>
                    ) : (
                        <>
                            <div className="fb-cover fb-cover--empty">
                                <div className="fb-cover__bar">
                                    <h2 id={titleId} className="fb-headline__title">
                                        #{id}
                                    </h2>
                                    <CloseButton onClose={onClose} buttonRef={closeButton} />
                                </div>
                            </div>
                            <div className="fb-dialog__main">{failed}</div>
                        </>
                    )}
                </div>
            </Dialog>
        </LightboxProvider>
    )
}

const EMPTY: Draft = { written: BLANK, internal: false, sending: false }

/** The dialog of the open report, if one is open. */
export function ReportDialog({ reports, onClose }: Pick<OpeningProps, 'reports' | 'onClose'>) {
    const { openId } = reports
    // By report, so a text waits there when its dialog is closed, or when it could not be saved after that.
    const [drafts, setDrafts] = useState<Readonly<Record<number, Draft>>>({})
    useEffect(() => {
        if (openId === null) return
        setDrafts((all) => {
            const { written, sending } = all[openId] ?? EMPTY

            // Without a text, the switch starts at the reply again.
            return isEmpty(written) && !sending ? { ...all, [openId]: EMPTY } : all
        })
    }, [openId])

    return (
        <EditsProvider reread={reports.reread} tell={reports.tell}>
            {openId !== null && (
                <Opening
                    key={openId}
                    id={openId}
                    reports={reports}
                    draft={drafts[openId] ?? EMPTY}
                    onDraft={(change) => setDrafts((all) => ({ ...all, [openId]: { ...(all[openId] ?? EMPTY), ...change } }))}
                    onClose={onClose}
                />
            )}
        </EditsProvider>
    )
}
