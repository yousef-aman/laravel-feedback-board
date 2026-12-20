import { useEffect, useRef, useState } from 'react'
import type { ChangeEvent, ClipboardEvent, DragEvent, FormEvent, ReactElement } from 'react'
import { fill, humanSize, ICONS, isImage, pastedFiles } from '../core'
import type { CreatedReport, FormConfig, FormStrings, IconName, ReportTypeOption, SendState } from '../core'
import { Icon } from './Icon'

export interface PickedFile {
    id: number
    file: File
}

export interface Draft {
    type: string
    title: string
    description: string
    files: readonly PickedFile[]
}

export type Field = 'type' | 'title' | 'description'

interface ReportPanelProps {
    config: FormConfig
    uid: string
    pageUrl: string
    draft: Draft
    notices: readonly string[]
    state: SendState | null
    onField: (field: Field, value: string) => void
    onFiles: (files: readonly File[]) => void
    onRemove: (id: number) => void
    onSubmit: () => void
    onClose: () => void
    onNew: () => void
}

function isIconName(name: string): name is IconName {
    return Object.prototype.hasOwnProperty.call(ICONS, name)
}

function failureText(strings: FormStrings, status: number): string {
    if (status === 419 || status === 401) return strings.error_session
    if (status === 429) return strings.error_rate_limited

    return strings.error_generic
}

function TypeIcon({ type }: { type: ReportTypeOption }): ReactElement {
    return (
        <span className={`fb-type-icon fb-type-icon--${type.value} fb-type-icon--sm`} aria-hidden="true">
            {isIconName(type.icon) && <Icon name={type.icon} />}
        </span>
    )
}

function FieldError({ messages }: { messages: readonly string[] | undefined }): ReactElement | null {
    const message = messages?.[0]

    return message === undefined ? null : <span className="fb-error">{message}</span>
}

function Thumb({ file }: { file: File }): ReactElement {
    const [preview, setPreview] = useState<string | null>(null)
    const [broken, setBroken] = useState(false)

    useEffect(() => {
        if (!isImage(file)) return undefined
        const url = URL.createObjectURL(file)
        setPreview(url)

        return () => URL.revokeObjectURL(url)
    }, [file])

    return (
        <span className="fb-upload__thumb">
            {preview !== null && !broken ? <img src={preview} alt="" onError={() => setBroken(true)} /> : <Icon name="document" />}
        </span>
    )
}

function Sent({ strings, report, failed, onNew }: { strings: FormStrings; report: CreatedReport; failed: readonly string[]; onNew: () => void }): ReactElement {
    const block = useRef<HTMLDivElement>(null)

    useEffect(() => {
        block.current?.focus()
    }, [])

    return (
        <div className="fb-sheet__body">
            <div ref={block} className="fb-sent" role="status" tabIndex={-1}>
                <span className="fb-sent__icon">
                    <Icon name="check-circle" />
                </span>
                <p className="fb-sent__title">{strings.sent_title}</p>
                <p className="fb-sent__body">
                    {strings.sent_ref} <span className="fb-sent__ref" dir="ltr">#{report.id}</span>. {strings.sent_body}
                </p>
                {failed.length > 0 && <p className="fb-notice fb-notice--warning">{fill(strings.attachments_failed_named, { names: failed.join(', ') })}</p>}
                <div className="fb-sent__actions">
                    <a className="fb-btn fb-btn--primary" href={report.url}>
                        {strings.follow}
                    </a>
                    <button type="button" className="fb-btn" onClick={onNew}>
                        {strings.send_another}
                    </button>
                </div>
            </div>
        </div>
    )
}

export function ReportPanel({ config, uid, pageUrl, draft, notices, state, onField, onFiles, onRemove, onSubmit, onClose, onNew }: ReportPanelProps): ReactElement {
    const strings = config.strings
    const [dragging, setDragging] = useState(false)
    const busy = state?.step === 'sending' || state?.step === 'uploading'
    const failure = state?.step === 'failed' ? state : null
    const fieldErrors: Readonly<Record<string, readonly string[]>> = failure?.status === 422 ? failure.errors : {}
    const sendError = failure !== null && failure.status !== 422 ? failureText(strings, failure.status) : null
    let hint: string | null = null
    if (state?.step === 'sending') hint = strings.sending
    if (state?.step === 'uploading') hint = fill(strings.uploading_files, { current: state.current, total: state.total, percent: state.percent })
    const hinting = hint !== null
    const hintLine = useRef<HTMLParagraphElement>(null)
    const errorLine = useRef<HTMLParagraphElement>(null)
    const lastNotice = useRef<HTMLSpanElement>(null)

    // The body scrolls while Send stays in the footer, so a line added at the body's end can be out of view.
    useEffect(() => {
        if (hinting) hintLine.current?.scrollIntoView({ block: 'nearest' })
    }, [hinting])
    useEffect(() => {
        if (sendError !== null) errorLine.current?.scrollIntoView({ block: 'nearest' })
    }, [sendError])
    useEffect(() => {
        if (notices.length > 0) lastNotice.current?.scrollIntoView({ block: 'nearest' })
    }, [notices])

    function pasted(event: ClipboardEvent<HTMLDivElement>): void {
        const files = pastedFiles(event.clipboardData, event.target, new Date())
        if (files === null) return
        event.preventDefault()
        onFiles(files)
    }

    function dropped(event: DragEvent<HTMLDivElement>): void {
        event.preventDefault()
        setDragging(false)
        onFiles(Array.from(event.dataTransfer.files))
    }

    function picked(event: ChangeEvent<HTMLInputElement>): void {
        onFiles(Array.from(event.currentTarget.files ?? []))
        event.currentTarget.value = ''
    }

    function submitted(event: FormEvent<HTMLFormElement>): void {
        event.preventDefault()
        onSubmit()
    }

    return (
        <div className="fb-scope fb-form fb-sheet" data-fb-theme={config.theme} dir={config.dir} onPaste={pasted} onDragOver={(event) => event.preventDefault()} onDrop={dropped}>
            <div className="fb-slide-over__head">
                <div className="fb-slide-over__titles">
                    <h2 id={`${uid}-heading`} className="fb-slide-over__title">
                        {strings.heading}
                    </h2>
                    <p className="fb-slide-over__sub">{strings.intro}</p>
                </div>
                <button type="button" className="fb-icon-btn" onClick={onClose} aria-label={strings.close}>
                    <Icon name="x-mark" />
                </button>
            </div>
            {state?.step === 'sent' ? (
                <Sent strings={strings} report={state.report} failed={state.failed} onNew={onNew} />
            ) : (
                <form className="fb-sheet" onSubmit={submitted}>
                    <div className="fb-sheet__body">
                        <fieldset className="fb-fieldset">
                            <legend className="fb-label fb-legend">{strings.type}</legend>
                            <div className="fb-types">
                                {config.types.map((type) => (
                                    <label key={type.value} className="fb-type">
                                        <input
                                            type="radio"
                                            className="fb-type__input"
                                            name={`${uid}-type`}
                                            value={type.value}
                                            checked={draft.type === type.value}
                                            onChange={() => onField('type', type.value)}
                                        />
                                        <span className="fb-type__card">
                                            <TypeIcon type={type} />
                                            <span className="fb-type__text">
                                                <span className="fb-type__label">{type.label}</span>
                                                <span className="fb-type__hint">{type.hint}</span>
                                            </span>
                                        </span>
                                    </label>
                                ))}
                            </div>
                            <FieldError messages={fieldErrors['type']} />
                        </fieldset>

                        <div className="fb-field">
                            <label className="fb-label" htmlFor={`${uid}-title`}>
                                {strings.title} <span className="fb-required" aria-hidden="true">*</span>
                            </label>
                            <input
                                type="text"
                                id={`${uid}-title`}
                                className="fb-input"
                                value={draft.title}
                                onChange={(event) => onField('title', event.currentTarget.value)}
                                maxLength={255}
                                aria-required="true"
                                dir="auto"
                                placeholder={strings.title_placeholder}
                            />
                            <FieldError messages={fieldErrors['title']} />
                        </div>

                        <div className="fb-field">
                            <label className="fb-label" htmlFor={`${uid}-description`}>
                                {strings.description}
                            </label>
                            <textarea
                                id={`${uid}-description`}
                                className="fb-textarea"
                                value={draft.description}
                                onChange={(event) => onField('description', event.currentTarget.value)}
                                rows={4}
                                dir="auto"
                                placeholder={strings.description_placeholder}
                            />
                            <FieldError messages={fieldErrors['description']} />
                        </div>

                        <div className="fb-field">
                            <span className="fb-label">{strings.attachments}</span>
                            <label
                                className={dragging ? 'fb-dropzone fb-dropzone--over' : 'fb-dropzone'}
                                onDragOver={() => setDragging(true)}
                                onDragLeave={() => setDragging(false)}
                            >
                                <input type="file" className="fb-file-input" multiple onChange={picked} />
                                <Icon name="arrow-up-tray" className="fb-dropzone__icon" />
                                <span className="fb-dropzone__title">
                                    {strings.drop} <span className="fb-dropzone__browse">{strings.browse}</span>
                                </span>
                                <span className="fb-dropzone__hint">{strings.attachments_hint}</span>
                            </label>
                            {draft.files.length > 0 && (
                                <ul className="fb-uploads">
                                    {draft.files.map(({ id, file }) => (
                                        <li key={id} className="fb-upload">
                                            <Thumb file={file} />
                                            <span className="fb-upload__meta">
                                                <span className="fb-upload__name" dir="auto">
                                                    {file.name}
                                                </span>
                                                <span className="fb-upload__size">{humanSize(file.size, strings)}</span>
                                            </span>
                                            <button type="button" className="fb-icon-btn" onClick={() => onRemove(id)} disabled={busy}>
                                                <Icon name="x-mark" />
                                                <span className="fb-sr-only">{fill(strings.remove_file, { name: file.name })}</span>
                                            </button>
                                        </li>
                                    ))}
                                </ul>
                            )}
                            {notices.map((notice, index) => (
                                <span key={index} ref={index === notices.length - 1 ? lastNotice : undefined} className="fb-error">
                                    {notice}
                                </span>
                            ))}
                        </div>

                        <div className="fb-context-note">
                            <Icon name="information-circle" />
                            <p>
                                {strings.context_note}{' '}
                                <span className="fb-context-note__url" dir="ltr">
                                    {pageUrl}
                                </span>
                            </p>
                        </div>

                        {hint !== null && (
                            <p ref={hintLine} className="fb-hint">
                                {hint}
                            </p>
                        )}
                        {sendError !== null && (
                            <p ref={errorLine} className="fb-error" role="alert">
                                {sendError}
                            </p>
                        )}
                    </div>

                    <div className="fb-sheet__foot">
                        <button type="submit" className="fb-btn fb-btn--primary fb-btn--lg" disabled={busy}>
                            <Icon name="paper-airplane" />
                            {strings.submit}
                        </button>
                        <button type="button" className="fb-btn fb-btn--lg" onClick={onClose}>
                            {strings.cancel}
                        </button>
                        <a className="fb-link fb-sheet__link" href={config.urls.my_reports}>
                            {strings.view_reports}
                        </a>
                    </div>
                </form>
            )}
        </div>
    )
}
