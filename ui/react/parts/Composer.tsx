import { useEffect, useRef, useState } from 'react'
import type { ChangeEvent, DragEvent, FormEvent, ReactNode } from 'react'
import { BLANK, imagesIn, isEmpty, pastedFiles } from '../../core'
import type { OutgoingFile, Written } from '../../core'
import { FilePreview } from '../FilePreview'
import { Icon } from '../Icon'
import { useScreen } from '../ScreenRoot'
import { useFocusBack } from '../useFocusBack'
import { usePaste } from '../usePaste'
import { TextField } from './TextField'
import type { TextFieldHandle } from './TextField'
import { useImageCheck } from './useImageCheck'

export interface ComposerProps {
    /** `reporter`: the row at the foot of a sheet, whose text area grows. `developer`: the box with controls above and a hint below. */
    variant: 'reporter' | 'developer'
    /** Read to a screen reader; `placeholder` is what is seen. */
    label: string
    placeholder: string
    /** The screen's, so it can put a text in; images beside the text are the composer's own. */
    written: Written
    onWritten: (written: Written) => void
    /**
     * Sends, and gives the text of what went wrong or null. A rejected promise is an error too, worded by
     * `errorText`. On success the text and the images are cleared, else both stay.
     */
    onSend: (written: Written, files: readonly OutgoingFile[], onProgress: (percent: number) => void) => Promise<string | null>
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

export function Composer({ variant, label, placeholder, written, onWritten, onSend, locked = false, notice, className = '', controls, hint }: ComposerProps) {
    const { config, errorText, t } = useScreen()
    const { images, editor, dir } = config
    const { text } = written
    const check = useImageCheck()
    const reporter = variant === 'reporter'
    const form = useRef<HTMLFormElement>(null)
    const field = useRef<TextFieldHandle>(null)
    const bar = useRef<HTMLDivElement>(null)
    // At the foot of a sheet the buttons come with the first focus, and stay, so that nothing moves while writing.
    const [opened, setOpened] = useState(false)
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
        const area = form.current?.querySelector('textarea')
        if (!reporter || !area) return
        area.style.height = 'auto'
        area.style.height = text === '' ? '' : `${area.scrollHeight}px`
    }, [reporter, text])

    function accept(chosen: readonly File[]): readonly File[] {
        if (locked || sending.current) return []

        const { accepted, problems } = check(chosen, files.length + imagesIn(written).length)
        setErrors(problems)

        return accepted
    }

    function add(chosen: readonly File[]): void {
        const accepted = accept(chosen)
        if (accepted.length === 0 || field.current?.insert(accepted)) return
        setFiles((current) => [...current, ...accepted.map((file) => ({ id: nextId.current++, file }))])
    }

    usePaste(form, (event, target) => {
        const chosen = images === null ? null : pastedFiles(event.clipboardData, target, new Date())
        if (chosen === null) return
        event.preventDefault()
        add(chosen)
    })

    function dropped(event: DragEvent<HTMLFormElement>): void {
        // The text has taken it.
        if (event.defaultPrevented) return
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
        if (isEmpty(written) && files.length === 0) {
            setErrors([t('composer.empty')])
            return
        }

        sending.current = true
        setSends(true)
        setErrors([])
        const outgoing = [...imagesIn(written), ...files.map(({ file }) => ({ file }))]
        setPercent(outgoing.length > 0 ? 0 : null)
        const error = await onSend(written, outgoing, setPercent).catch((reason: unknown) => errorText(reason, 'write'))
        // Gone meanwhile: the screen's text may belong to another report by now.
        if (form.current === null) return
        if (error === null) {
            // The screen can have put another text in meanwhile.
            if (shown.current === text) onWritten(BLANK)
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
        <TextField
            control={field}
            editor={editor}
            dir={dir}
            value={written}
            onChange={onWritten}
            onFiles={accept}
            label={label}
            placeholder={placeholder}
            readOnly={busy}
            rows={reporter ? 2 : 3}
            className={reporter ? 'fb-reply__input' : ''}
            {...(reporter ? { bar } : {})}
        />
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
            className={`${reporter ? `fb-sheet__foot fb-reply${editor && opened ? ' fb-reply--open' : ''}` : 'fb-dev-composer'} ${className}`.trim()}
            onSubmit={(event) => void submitted(event)}
            onFocus={() => setOpened(true)}
            {...(images === null ? {} : { onDragEnter: (event: DragEvent) => event.preventDefault(), onDragOver: (event: DragEvent) => event.preventDefault(), onDrop: dropped })}
        >
            {controls}
            {reporter && editor && <div ref={bar} hidden={!opened} />}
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
