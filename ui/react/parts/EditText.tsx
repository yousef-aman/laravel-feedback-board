import { createContext, useCallback, useContext, useId, useRef, useState } from 'react'
import type { FormEvent, ReactNode } from 'react'
import { attachAll, attachToComment, attachToReport, BLANK, editComment, editReport, filesBeside, imagesIn, ReportApiError } from '../../core'
import type { Attachment, CommentText, ReportText, TextState, Written } from '../../core'
import { useScreen } from '../ScreenRoot'
import { isFocusFree } from '../useFocusBack'
import { TextField } from './TextField'
import { useImageCheck } from './useImageCheck'

/** A text its author has sent already. */
export interface SentText extends TextState {
    kind: 'report' | 'comment'
    id: number
    /** The report it is, or belongs to. */
    report: number
    /** A report's title is changed together with its text. */
    title?: string | undefined
    text: string
    /** Its own files. */
    files: readonly Attachment[]
}

interface Edit {
    title: string | undefined
    written: Written
    /** Of the text that this one replaces. */
    edited_at: string | null
    saving: boolean
    percent: number | null
    problems: readonly string[]
}

interface Edits {
    all: Readonly<Record<string, Edit>>
    put: (key: string, edit: Edit | null) => void
    change: (key: string, change: Partial<Edit>) => void
    /** Reads the report again, and never rejects. */
    reread: (report: number) => Promise<void>
    /** For what went wrong after the window of the report was closed. */
    tell: (report: number, problem: string) => void
}

const EditsContext = createContext<Edits | null>(null)

/** Above the windows of the reports, so an edit waits there when its window is closed. */
export function EditsProvider({ reread, tell, children }: Pick<Edits, 'reread' | 'tell'> & { children: ReactNode }) {
    const [all, setAll] = useState<Edits['all']>({})

    function put(key: string, edit: Edit | null): void {
        setAll((now) => {
            const { [key]: _, ...others } = now

            return edit === null ? others : { ...others, [key]: edit }
        })
    }

    function change(key: string, change: Partial<Edit>): void {
        setAll((now) => (now[key] === undefined ? now : { ...now, [key]: { ...now[key], ...change } }))
    }

    return <EditsContext.Provider value={{ all, put, change, reread, tell }}>{children}</EditsContext.Provider>
}

function useEdits(): Edits {
    const edits = useContext(EditsContext)
    if (edits === null) throw new Error('useEdits() needs an <EditsProvider> around it.')

    return edits
}

function keyOf({ kind, id }: SentText): string {
    return `${kind}-${id}`
}

/** Says that a text was edited, and lets its author do that. */
export function EditTools({ sent }: { sent: SentText }) {
    const { ago, t } = useScreen()
    const { all, put } = useEdits()
    const { title, text, format, edited_at, editable } = sent
    const editing = all[keyOf(sent)] !== undefined
    const wasEditing = useRef(editing)
    const takeFocus = useCallback((button: HTMLButtonElement | null) => {
        // It is back in the place of the form that had the focus.
        if (button !== null && wasEditing.current && isFocusFree(button)) button.focus({ preventScroll: true })
        wasEditing.current = button === null
    }, [])

    return (
        <>
            {edited_at !== null && (
                <span className="fb-edited" title={ago(edited_at)}>
                    {t('edit.edited')}
                </span>
            )}
            {editable && !editing && (
                <button
                    ref={takeFocus}
                    type="button"
                    className="fb-text-btn"
                    onClick={() => put(keyOf(sent), { title, written: { ...BLANK, text, format }, edited_at, saving: false, percent: null, problems: [] })}
                >
                    {t('outcomes.edit')}
                </button>
            )}
        </>
    )
}

function Form({ sent, edit }: { sent: SentText; edit: Edit }) {
    const { api, config, errorText, t } = useScreen()
    const { put, change: changeAny, reread, tell } = useEdits()
    const check = useImageCheck()
    const uid = useId()
    const { kind, id, report, files } = sent
    const { title, written, edited_at, saving, percent, problems } = edit
    const key = keyOf(sent)
    const change = (change: Partial<Edit>) => changeAny(key, change)
    // Known before the next render, so a double click saves once.
    const busy = useRef(false)

    function accept(chosen: readonly File[]): readonly File[] {
        if (saving || busy.current) return []
        const drawn = files.length - filesBeside(files, written.text, written.format).length
        const beside = files.filter((file) => file.key === null).length
        const { accepted, problems } = check(chosen, beside + drawn + imagesIn(written).length)
        change({ problems })

        return accepted
    }

    function write(): Promise<ReportText | CommentText> {
        const { text, format } = written

        return kind === 'report'
            ? editReport(api, id, { title: title ?? '', description: text, format, edited_at })
            : editComment(api, id, { body: text, format, edited_at })
    }

    async function save(event: FormEvent): Promise<void> {
        event.preventDefault()
        if (saving || busy.current) return
        busy.current = true
        const images = imagesIn(written)
        change({ saving: true, problems: [], percent: images.length > 0 ? 0 : null })

        const problem = (text: string, more: Partial<Edit>) => {
            change({ ...more, saving: false, percent: null, problems: [text] })
            tell(report, text)
        }
        try {
            const saved = await write()
            const failed = await attachAll(
                images,
                ({ file, key }, progress) => (kind === 'report' ? attachToReport : attachToComment)(api, id, file, progress, key),
                (percent) => change({ percent }),
            )
            await reread(report)
            // What is left goes up when it is saved again.
            if (failed.length > 0) problem(t('composer.images_failed'), { edited_at: saved.edited_at, written: { ...written, images: images.filter((image) => failed.includes(image)) } })
            else put(key, null)
        } catch (error) {
            const code = error instanceof ReportApiError ? error.code : null
            if (code === 'changed') problem(t('edit.changed'), { edited_at: ((error as ReportApiError).data as ReportText | CommentText).edited_at })
            else problem(code === 'closed' ? t('edit.closed') : errorText(error, 'write'), {})
            if (code !== null) void reread(report)
        }
        busy.current = false
    }

    return (
        <form className="fb-edit" onSubmit={(event) => void save(event)}>
            {title !== undefined && (
                <>
                    <label className="fb-sr-only" htmlFor={`${uid}-title`}>
                        {t('form.title')}
                    </label>
                    <input
                        id={`${uid}-title`}
                        className="fb-input"
                        value={title}
                        onChange={(event) => change({ title: event.currentTarget.value })}
                        maxLength={255}
                        readOnly={saving}
                        dir="auto"
                    />
                </>
            )}
            <TextField
                editor={config.editor}
                dir={config.dir}
                value={written}
                onChange={(written) => change({ written })}
                onFiles={accept}
                files={files}
                label={t(kind === 'report' ? 'item.description' : 'outcomes.edit')}
                pickImages={config.images !== null}
                readOnly={saving}
                rows={5}
                autoFocus
            />
            {percent !== null && (
                <p className="fb-hint">
                    {t('form.uploading')} <span>{percent}%</span>
                </p>
            )}
            {problems.map((problem, index) => (
                <span key={index} className="fb-error" role="alert">
                    {problem}
                </span>
            ))}
            <div className="fb-actions">
                <button type="submit" className="fb-btn fb-btn--primary fb-btn--sm" disabled={saving}>
                    {t('outcomes.save')}
                </button>
                <button type="button" className="fb-btn fb-btn--sm" disabled={saving} onClick={() => put(key, null)}>
                    {t('outcomes.cancel')}
                </button>
            </div>
        </form>
    )
}

/** The text as it is shown, or what changes it. */
export function EditableText({ sent, children }: { sent: SentText; children: ReactNode }) {
    const edit = useEdits().all[keyOf(sent)]

    return edit === undefined ? children : <Form sent={sent} edit={edit} />
}
