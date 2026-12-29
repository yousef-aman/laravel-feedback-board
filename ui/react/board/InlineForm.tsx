import { useEffect, useRef } from 'react'
import type { ReactNode, RefObject } from 'react'
import { useScreen } from '../ScreenRoot'

/** Escape closes this, and not the window around it. */
export function useEscape(element: RefObject<HTMLElement | null>, close: () => void): void {
    const latest = useRef(close)
    useEffect(() => {
        latest.current = close
    })

    useEffect(() => {
        const here = element.current
        const pressed = (event: KeyboardEvent) => {
            // It belongs to an input method: it drops the character that is being composed. Safari says so only by the code.
            if (event.key !== 'Escape' || event.isComposing || event.keyCode === 229) return
            event.preventDefault()
            event.stopPropagation()
            latest.current()
        }
        here?.addEventListener('keydown', pressed)

        return () => here?.removeEventListener('keydown', pressed)
    }, [element])
}

interface InlineFormProps {
    className?: string
    onSubmit: () => Promise<void>
    onCancel: () => void
    /** What stands beside "Save" and "Cancel". */
    more?: ReactNode
    children: ReactNode
}

/** A small form in place of what it changes. */
export function InlineForm({ className = 'fb-inline', onSubmit, onCancel, more, children }: InlineFormProps) {
    const { t } = useScreen()
    const form = useRef<HTMLFormElement>(null)
    // Known before the next render, so a double click saves once.
    const busy = useRef(false)
    useEscape(form, onCancel)

    async function submit(): Promise<void> {
        if (busy.current) return
        busy.current = true
        await onSubmit()
        busy.current = false
    }

    return (
        <form
            ref={form}
            className={className}
            onSubmit={(event) => {
                event.preventDefault()
                void submit()
            }}
        >
            {children}
            <div className="fb-actions">
                <button type="submit" className="fb-btn fb-btn--primary fb-btn--sm">
                    {t('outcomes.save')}
                </button>
                <button type="button" className="fb-btn fb-btn--sm" onClick={onCancel}>
                    {t('outcomes.cancel')}
                </button>
                {more}
            </div>
        </form>
    )
}

interface TextFormProps {
    label: string
    text: string
    max: number
    onSave: (text: string) => Promise<void>
    onCancel: () => void
    onDelete?: () => void
}

/** A form of one text. It opens with the cursor behind what is there. */
export function TextForm({ label, text: first, max, onSave, onCancel, onDelete }: TextFormProps) {
    const { t } = useScreen()
    const input = useRef<HTMLInputElement>(null)
    useEffect(() => {
        input.current?.focus()
        input.current?.setSelectionRange(first.length, first.length)
        // Only as it opens.
    }, [])

    return (
        <InlineForm
            onSubmit={() => onSave(input.current?.value ?? '')}
            onCancel={onCancel}
            more={
                onDelete && (
                    <button type="button" className="fb-btn fb-btn--sm fb-btn--danger" onClick={onDelete}>
                        {t('plan.delete')}
                    </button>
                )
            }
        >
            <input ref={input} className="fb-input" aria-label={label} defaultValue={first} required maxLength={max} dir="auto" autoComplete="off" />
        </InlineForm>
    )
}
