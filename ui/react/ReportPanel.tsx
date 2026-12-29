import { useEffect, useRef, useState } from 'react'
import type { ChangeEvent, DragEvent, FormEvent, MouseEvent, ReactElement } from 'react'
import { fill, humanSize, ICONS, pastedFiles } from '../core'
import type { CreatedReport, FormConfig, FormStrings, IconName, ReportTypeOption, SendState, Written } from '../core'
import { FilePreview } from './FilePreview'
import { Icon } from './Icon'
import { TextField } from './parts/TextField'
import type { TextFieldHandle } from './parts/TextField'
import { focusInto } from './useDialog'
import { useFocusBack } from './useFocusBack'
import { usePaste } from './usePaste'

export interface PickedFile {
    id: number
    file: File
}

export interface Draft {
    type: string
    title: string
    description: Written
    files: readonly PickedFile[]
}

const FIELDS = ['type', 'title', 'description'] as const

export type Field = (typeof FIELDS)[number]

interface ReportPanelProps {
    config: FormConfig
    uid: string
    pageUrl: string
    draft: Draft
    notices: readonly string[]
    state: SendState | null
    onField: (field: Exclude<Field, 'description'>, value: string) => void
    onDescription: (description: Written) => void
    onFiles: (files: readonly File[]) => void
    /** Gives those that go into the description. */
    onFilesInText: (files: readonly File[]) => readonly File[]
    onRemove: (id: number) => void
    onSubmit: () => void
    onClose: () => void
    onNew: () => void
    onFollow?: ((report: CreatedReport) => void) | undefined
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

function FieldError({ id, message }: { id: string; message: string | undefined }): ReactElement | null {
    return message === undefined ? null : (
        <span id={id} className="fb-error">
            {message}
        </span>
    )
}

function Sent({ strings, report, failed, onNew, onFollow }: { strings: FormStrings; report: CreatedReport; failed: readonly string[] } & Pick<ReportPanelProps, 'onNew' | 'onFollow'>): ReactElement {
    const block = useRef<HTMLDivElement>(null)

    useEffect(() => {
        block.current?.focus()
    }, [])

    function followed(event: MouseEvent): void {
        // Such a click asks for a new tab or window.
        if (onFollow === undefined || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return
        event.preventDefault()
        onFollow(report)
    }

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
                    <a className="fb-btn fb-btn--primary" href={report.url} onClick={followed}>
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

export function ReportPanel({ config, uid, pageUrl, draft, notices, state, onField, onDescription, onFiles, onFilesInText, onRemove, onSubmit, onClose, onNew, onFollow }: ReportPanelProps): ReactElement {
    const strings = config.strings
    const [dragging, setDragging] = useState(false)
    const busy = state?.step === 'sending' || state?.step === 'uploading'
    const sendButton = useFocusBack(busy)
    const failure = state?.step === 'failed' ? state : null
    const refused = failure?.status === 422 ? failure.errors : {}
    const wrong = FIELDS.find((field) => refused[field]?.[0] !== undefined)
    const sendError = failure !== null && wrong === undefined ? (Object.values(refused).flat()[0] ?? failureText(strings, failure.status)) : null
    let hint: string | null = null
    if (state?.step === 'sending') hint = strings.sending
    if (state?.step === 'uploading') hint = fill(strings.uploading_files, { current: state.current, total: state.total, percent: state.percent })
    const hinting = hint !== null
    const sent = state?.step === 'sent'
    const panel = useRef<HTMLDivElement>(null)
    const form = useRef<HTMLFormElement>(null)
    const details = useRef<TextFieldHandle>(null)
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

    useEffect(() => {
        if (failure === null || wrong === undefined) return
        const find = (selector: string) => form.current?.querySelector<HTMLElement>(selector)
        const field = wrong === 'type' ? (find('input:checked') ?? find('input')) : find('[aria-invalid="true"]')
        field?.focus({ preventScroll: true })
        field?.closest('.fb-field, .fb-fieldset')?.scrollIntoView({ block: 'nearest' })
    }, [failure, wrong])

    // The button for another report goes away with the thanks, and the focus with it.
    useEffect(() => {
        if (!sent) return undefined

        return () => {
            if (panel.current !== null) focusInto(panel.current)
        }
    }, [sent])

    /** Ties a field to its message. */
    const invalid = (field: Field) => (refused[field]?.[0] === undefined ? {} : { 'aria-invalid': true, 'aria-describedby': `${uid}-${field}-error` })
    const typeMessage = invalid('type')['aria-describedby']

    usePaste(panel, (event, target) => {
        const files = pastedFiles(event.clipboardData, target, new Date())
        if (files === null) return
        event.preventDefault()
        onFiles(files)
    })

    function dropped(event: DragEvent<HTMLDivElement>): void {
        setDragging(false)
        // The description has taken it.
        if (event.defaultPrevented) return
        event.preventDefault()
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
        <div ref={panel} className="fb-scope fb-form fb-sheet" data-fb-theme={config.theme} dir={config.dir} onDragEnter={(event) => event.preventDefault()} onDragOver={(event) => event.preventDefault()} onDrop={dropped}>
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
                <Sent strings={strings} report={state.report} failed={state.failed} onNew={onNew} onFollow={onFollow} />
            ) : (
                <form ref={form} className="fb-sheet" onSubmit={submitted}>
                    <div className="fb-sheet__body">
                        <fieldset className="fb-fieldset" aria-describedby={typeMessage}>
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
                                            disabled={busy}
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
                            <FieldError id={`${uid}-type-error`} message={refused['type']?.[0]} />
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
                                readOnly={busy}
                                maxLength={255}
                                aria-required="true"
                                dir="auto"
                                placeholder={strings.title_placeholder}
                                {...invalid('title')}
                            />
                            <FieldError id={`${uid}-title-error`} message={refused['title']?.[0]} />
                        </div>

                        <div className="fb-field">
                            <label id={`${uid}-description-label`} className="fb-label" htmlFor={`${uid}-description`} onClick={() => details.current?.focus()}>
                                {strings.description}
                            </label>
                            <TextField
                                control={details}
                                editor={config.editor}
                                dir={config.dir}
                                id={`${uid}-description`}
                                labelledBy={`${uid}-description-label`}
                                value={draft.description}
                                onChange={onDescription}
                                onFiles={onFilesInText}
                                pickImages={config.attachments.max_files > 0}
                                readOnly={busy}
                                rows={4}
                                placeholder={strings.description_placeholder}
                                describedBy={invalid('description')['aria-describedby']}
                                invalid={refused['description']?.[0] !== undefined}
                            />
                            <FieldError id={`${uid}-description-error`} message={refused['description']?.[0]} />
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
                                            <span className="fb-upload__thumb">
                                                <FilePreview file={file} icon="document" />
                                            </span>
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
                        <button ref={sendButton} type="submit" className="fb-btn fb-btn--primary fb-btn--lg" disabled={busy}>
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
