import { useCallback, useId, useRef, useState } from 'react'
import { prepared } from '../../core'
import type { BoardScreenConfig, PreparedReply as Reply } from '../../core'
import { StatusBadge } from '../parts/StatusBadge'
import { useScreen } from '../ScreenRoot'
import { writtenBy } from './Feed'
import { isolate, reason, refusalOf } from './labels'
import type { Reports } from './useReports'

interface PreparedReplyProps {
    id: number
    reply: Reply | null
    save: Reports['save']
    /** Why the last action was not done, also when the reply is gone. */
    notice: string | null
    onNotice: (text: string | null) => void
}

/** What an agent wrote for the reporter, and what the developer does with it. */
export function PreparedReply({ id, reply, save, notice, onNotice }: PreparedReplyProps) {
    const screen = useScreen<BoardScreenConfig>()
    const { api, t } = screen
    const uid = useId()
    // An edit keeps the reply it began on: its field hides what came since.
    const [edit, setEdit] = useState<{ fingerprint: string; body: string } | null>(null)
    const [invalid, setInvalid] = useState<string | null>(null)
    const acting = useRef(false)
    const pressed = useRef(false)
    const takeFocus = useCallback((element: HTMLElement | null) => {
        if (element === null || !pressed.current) return
        pressed.current = false
        const { activeElement } = element.getRootNode() as Document | ShadowRoot
        if (activeElement !== null && activeElement !== document.body) return
        element.focus()
        // A browser would put the cursor before the text.
        if (element instanceof HTMLTextAreaElement) element.setSelectionRange(element.value.length, element.value.length)
    }, [])

    /** The pressed button goes away, and the focus goes on to what comes instead. */
    function turn(to: typeof edit): void {
        pressed.current = true
        setEdit(to)
        setInvalid(null)
    }

    function begin({ fingerprint, body }: Reply): void {
        if (acting.current) return
        onNotice(null)
        turn({ fingerprint, body })
    }

    /** `seen` has the fingerprint of the reply that was on the screen, so nobody sends what they have not read. */
    async function act(action: Parameters<typeof prepared>[2], seen: { fingerprint: string; body?: string }, question?: string): Promise<void> {
        if (acting.current || (question !== undefined && !window.confirm(question))) return
        acting.current = true
        onNotice(null)
        setInvalid(null)
        try {
            await save(() => prepared(api, id, action, seen))
            if (action === 'edit') turn(null)
        } catch (error) {
            const code = refusalOf(error)
            const text = reason(screen, error, id, 'outcomes.busy')
            if (action === 'edit' && code === null) setInvalid(text)
            else onNotice(text)
            if (code !== null && code !== 'busy') turn(null)
        }
        acting.current = false
    }

    const approved = reply?.state === 'approved'

    return (
        <>
            {reply !== null && (
                <section className="fb-panel fb-section">
                    <p>
                        <strong>{t('outcomes.ready')}</strong>
                        {' · '}
                        <span className="fb-muted">{t(approved ? 'outcomes.waiting' : 'outcomes.not_reviewed')}</span> <StatusBadge status={reply.outcome} />
                    </p>
                    <p className="fb-hint">
                        {writtenBy(screen, reply.written_by)}
                        {approved && reply.approved_by !== null && ` · ${t('outcomes.approved_by', { name: isolate(reply.approved_by) })}`}
                    </p>
                    {edit !== null ? (
                        <>
                            <label className="fb-sr-only" htmlFor={`${uid}-prepared`}>
                                {t('outcomes.edit')}
                            </label>
                            <textarea
                                ref={takeFocus}
                                id={`${uid}-prepared`}
                                className="fb-textarea"
                                value={edit.body}
                                onChange={(event) => setEdit({ ...edit, body: event.currentTarget.value })}
                                rows={5}
                                dir="auto"
                            />
                            {invalid !== null && (
                                <span className="fb-error" role="alert">
                                    {invalid}
                                </span>
                            )}
                            <div className="fb-actions">
                                <button type="button" className="fb-btn fb-btn--primary fb-btn--sm" onClick={() => void act('edit', edit)}>
                                    {t('outcomes.save')}
                                </button>
                                <button type="button" className="fb-btn fb-btn--sm" onClick={() => turn(null)}>
                                    {t('outcomes.cancel')}
                                </button>
                            </div>
                        </>
                    ) : (
                        <>
                            <p className="fb-prose" dir="auto">
                                {reply.body}
                            </p>
                            {reply.image_url !== null && (
                                <img loading="lazy" src={reply.image_url} alt={t('outcomes.image_alt')} style={{ maxWidth: '12rem', maxHeight: '9rem', borderRadius: '.375rem' }} />
                            )}
                            <div className="fb-actions">
                                <button
                                    type="button"
                                    className="fb-btn fb-btn--primary fb-btn--sm"
                                    onClick={() => void act('send', { fingerprint: reply.fingerprint }, t('outcomes.send_confirm', { outcome: t(`status.${reply.outcome}`) }))}
                                >
                                    {t(approved ? 'outcomes.live_send' : 'outcomes.send_now')}
                                </button>
                                {!approved && reply.outcome === 'resolved' && (
                                    <button type="button" className="fb-btn fb-btn--sm" onClick={() => void act('approve', { fingerprint: reply.fingerprint })}>
                                        {t('outcomes.approve')}
                                    </button>
                                )}
                                <button ref={takeFocus} type="button" className="fb-btn fb-btn--sm" onClick={() => begin(reply)}>
                                    {t('outcomes.edit')}
                                </button>
                                <button
                                    type="button"
                                    className="fb-btn fb-btn--sm"
                                    onClick={() => void act('discard', { fingerprint: reply.fingerprint }, t('outcomes.discard_confirm'))}
                                >
                                    {t('outcomes.discard')}
                                </button>
                            </div>
                        </>
                    )}
                </section>
            )}
            {notice !== null && (
                <p className="fb-notice fb-notice--warning" role="alert">
                    {notice}
                </p>
            )}
        </>
    )
}
