import { useEffect, useId, useRef, useState } from 'react'
import type { ChangeEvent, DragEvent, FormEvent, ReactNode } from 'react'
import { checkFile, megabytes, pastedFiles } from '../../core'
import { FilePreview } from '../FilePreview'
import { Icon } from '../Icon'
import { useScreen } from '../ScreenRoot'
import { useFocusBack } from '../useFocusBack'
import { usePaste } from '../usePaste'

export interface ComposerProps {
    /** `reporter`: the row at the foot of a sheet, whose text area grows. `developer`: the box with controls above and a hint below. */
    variant: 'reporter' | 'developer'
    /** Read to a screen reader; `placeholder` is what is seen. */
    label: string
    placeholder: string
    /** The text is the screen's, so it can put one in; the images are the composer's own. */
    text: string
    onText: (text: string) => void
    /**
     * Sends, and gives the text of what went wrong or null. A rejected promise is an error too, worded by
     * `errorText`. On success the text and the images are cleared, else both stay.
     */
    onSend: (body: string, files: readonly File[], onProgress: (percent: number) => void) => Promise<string | null>
    /** The text is still on its way from an earlier opening, with its images. */
    locked?: boolean | undefined
    /** A line under the composer that outlives a sent comment, such as `composer.images_failed`. */
    notice?: string | null | undefined
    className?: string | undefined
    /** Above the text area: the switch between a reply and an internal note. */
    controls?: ReactNode
    /** Beside the send button. */
    hint?: ReactNode
}

interface Pending {
    id: number
    file: File
}

export function Composer({ variant, label, placeholder, text, onText, onSend, locked = false, notice, className = '', controls, hint }: ComposerProps) {
    const { config, errorText, t } = useScreen()
    const { images } = config
    const reporter = variant === 'reporter'
    const id = useId()
    const form = useRef<HTMLFormElement>(null)
    const input = useRef<HTMLTextAreaElement>(null)
    const [files, setFiles] = useState<readonly Pending[]>([])
    const [errors, setErrors] = useState<readonly string[]>([])
    const [sends, setSends] = useState(false)
    const busy = sends || locked
    const sendButton = useFocusBack(sends)
    const [percent, setPercent] = useState<number | null>(null)
    // Known before the next render, so a double click or a second Enter sends nothing.
    const sending = useRef(false)
    const nextId = useRef(0)
    const shown = useRef(text)
    useEffect(() => {
        shown.current = text
    }, [text])

    useEffect(() => {
        const area = input.current
        if (!reporter || area === null) return
        area.style.height = 'auto'
        area.style.height = text === '' ? '' : `${area.scrollHeight}px`
    }, [reporter, text])

    function add(chosen: readonly File[]): void {
        if (images === null || locked || sending.current) return

        const accepted: Pending[] = []
        const problems: string[] = []
        let full = false
        for (const file of chosen) {
            const problem = checkFile(file, images)
            if (problem === 'type') problems.push(t('form.file_type_not_allowed', { name: file.name }))
            else if (problem === 'too_large') problems.push(t('form.file_too_large', { name: file.name, size: megabytes(images.max_kb) }))
            else if (files.length + accepted.length >= images.max_files) full = true
            else accepted.push({ id: nextId.current++, file })
        }
        if (full) problems.push(t('form.max_files_reached', { count: images.max_files }))

        setErrors(problems)
        if (accepted.length > 0) setFiles((current) => [...current, ...accepted])
    }

    usePaste(form, (event, target) => {
        const chosen = images === null ? null : pastedFiles(event.clipboardData, target, new Date())
        if (chosen === null) return
        event.preventDefault()
        add(chosen)
    })

    function dropped(event: DragEvent<HTMLFormElement>): void {
        event.preventDefault()
        add(Array.from(event.dataTransfer.files))
    }

    function picked(event: ChangeEvent<HTMLInputElement>): void {
        add(Array.from(event.currentTarget.files ?? []))
        event.currentTarget.value = ''
    }

    async function submitted(event: FormEvent<HTMLFormElement>): Promise<void> {
        event.preventDefault()
        if (locked || sending.current) return
        if (text.trim() === '' && files.length === 0) {
            setErrors([t('composer.empty')])
            return
        }

        sending.current = true
        setSends(true)
        setErrors([])
        setPercent(files.length > 0 ? 0 : null)
        const error = await onSend(text, files.map(({ file }) => file), setPercent).catch((reason: unknown) => errorText(reason, 'write'))
        // Gone meanwhile: the screen's text may belong to another report by now.
        if (input.current === null) return
        if (error === null) {
            // The screen can have put another text in meanwhile.
            if (shown.current === text) onText('')
            setFiles([])
        } else {
            setErrors([error])
        }
        sending.current = false
        setSends(false)
        setPercent(null)
    }

    const attach = images !== null && (
        <label className="fb-icon-btn fb-reply__attach">
            <input type="file" className="fb-file-input" accept="image/*" multiple onChange={picked} />
            <Icon name={reporter ? 'paper-clip' : 'photo'} />
            <span className="fb-sr-only">{t('composer.attach_image')}</span>
        </label>
    )
    const area = (
        <>
            <label className="fb-sr-only" htmlFor={id}>
                {label}
            </label>
            <textarea
                ref={input}
                id={id}
                className={reporter ? 'fb-textarea fb-reply__input' : 'fb-textarea'}
                value={text}
                onChange={(event) => onText(event.currentTarget.value)}
                readOnly={busy}
                rows={reporter ? 2 : 3}
                dir="auto"
                placeholder={placeholder}
            />
        </>
    )
    const pending = files.length > 0 && (
        <div className="fb-pending">
            {files.map(({ id: fileId, file }) => (
                <span key={fileId} className="fb-pending__item">
                    <FilePreview file={file} icon="photo" />
                    <button type="button" className="fb-pending__remove" disabled={busy} onClick={() => setFiles((current) => current.filter((entry) => entry.id !== fileId))}>
                        <Icon name="x-mark" />
                        <span className="fb-sr-only">{t('composer.remove_image')}</span>
                    </button>
                </span>
            ))}
        </div>
    )
    const send = (
        <button ref={sendButton} type="submit" className={reporter ? 'fb-btn fb-btn--primary' : 'fb-btn fb-btn--primary fb-btn--sm'} disabled={busy}>
            {reporter && <Icon name="paper-airplane" />}
            {t('composer.send')}
        </button>
    )

    return (
        <form
            ref={form}
            className={`${reporter ? 'fb-sheet__foot fb-reply' : 'fb-dev-composer'} ${className}`.trim()}
            onSubmit={(event) => void submitted(event)}
            {...(images === null ? {} : { onDragEnter: (event: DragEvent) => event.preventDefault(), onDragOver: (event: DragEvent) => event.preventDefault(), onDrop: dropped })}
        >
            {controls}
            {reporter ? pending : area}
            {!reporter && pending}
            <div className={reporter ? 'fb-reply__row' : 'fb-dev-composer__row'}>
                {attach}
                {reporter && area}
                {hint}
                {send}
            </div>
            {(percent !== null || (locked && !sends)) && (
                <p className="fb-hint">
                    {t('form.uploading')} {percent !== null && <span>{percent}%</span>}
                </p>
            )}
            {errors.map((error, index) => (
                <span key={index} className="fb-error" role="alert">
                    {error}
                </span>
            ))}
            {notice && <p className="fb-error">{notice}</p>}
        </form>
    )
}
