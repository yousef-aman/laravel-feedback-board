import { useEffect, useId, useRef, useState } from 'react'
import type { FormEvent } from 'react'
import { useScreen } from '../ScreenRoot'
import { useFocusBack } from '../useFocusBack'

/** "Did this fix the problem?" `onAnswer` gives the text of what went wrong, or null. */
export function Question({ onAnswer }: { onAnswer: (fixed: boolean, note: string) => Promise<string | null> }) {
    const { t } = useScreen()
    const uid = useId()
    const [writing, setWriting] = useState(false)
    const [cancelled, setCancelled] = useState(false)
    const [note, setNote] = useState('')
    const [error, setError] = useState<string | null>(null)
    const [busy, setBusy] = useState(false)
    const pressed = useFocusBack(busy)
    // Known before the next render, so a double click answers once.
    const sending = useRef(false)

    async function answer(fixed: boolean): Promise<void> {
        if (sending.current) return
        sending.current = true
        setBusy(true)
        setError(null)
        const problem = await onAnswer(fixed, note)
        if (problem === null) setNote('')
        setError(problem)
        setBusy(false)
        sending.current = false
    }

    function turn(to: 'note' | 'buttons'): void {
        setWriting(to === 'note')
        setCancelled(to === 'buttons')
        setNote('')
        setError(null)
    }

    function submitted(event: FormEvent<HTMLFormElement>): void {
        event.preventDefault()
        void answer(false)
    }

    const problem = error !== null && (
        <span className="fb-error" role="alert">
            {error}
        </span>
    )

    return (
        <section className="fb-panel fb-section" aria-labelledby={`${uid}-question`}>
            <h3 id={`${uid}-question`} className="fb-section-title fb-question">
                {t('answer.question')}
            </h3>
            {writing ? (
                <form className="fb-field" onSubmit={submitted}>
                    <label className="fb-label" htmlFor={`${uid}-note`}>
                        {t('answer.note')}
                    </label>
                    <textarea
                        id={`${uid}-note`}
                        className="fb-textarea"
                        value={note}
                        onChange={(event) => setNote(event.currentTarget.value)}
                        readOnly={busy}
                        rows={3}
                        dir="auto"
                        autoFocus
                    />
                    {problem}
                    <div className="fb-actions">
                        <button ref={pressed} type="submit" className="fb-btn fb-btn--primary" disabled={busy}>
                            {t('composer.send')}
                        </button>
                        <button type="button" className="fb-btn" disabled={busy} onClick={() => turn('buttons')}>
                            {t('form.cancel')}
                        </button>
                    </div>
                </form>
            ) : (
                <>
                    <div className="fb-actions">
                        <button ref={pressed} type="button" className="fb-btn fb-btn--primary" disabled={busy} onClick={() => void answer(true)}>
                            {t('answer.yes')}
                        </button>
                        <button type="button" className="fb-btn" disabled={busy} autoFocus={cancelled} onClick={() => turn('note')}>
                            {t('answer.not_yet')}
                        </button>
                    </div>
                    {problem}
                </>
            )}
        </section>
    )
}

/** What became of an answer. With `focus` it was given just now, and the button that had the focus is gone. */
export function Outcome({ text, warning = false, focus = true }: { text: string; warning?: boolean; focus?: boolean }) {
    const line = useRef<HTMLParagraphElement>(null)
    useEffect(() => {
        if (focus) line.current?.focus()
    }, [focus])

    return (
        <p ref={line} className={warning ? 'fb-notice fb-notice--warning' : 'fb-notice'} role="status" tabIndex={-1}>
            {text}
        </p>
    )
}
