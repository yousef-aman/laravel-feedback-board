import { useCallback, useEffect, useId, useRef, useState } from 'react'
import type { RefObject } from 'react'
import { BLANK, checkFile, fill, imagesIn, isImage, sendReport } from '../core'
import type { CreatedReport, FormConfig, ReportInput, SendState, Written } from '../core'
import { Drawer } from './parts/Drawer'
import { ReportPanel } from './ReportPanel'
import type { Draft, Field, PickedFile } from './ReportPanel'

/** The page a report is about. A relative url is resolved against the address in the browser, which is also the default. */
export interface ReportPage {
    url?: string | undefined
    component?: string | undefined
}

export interface ReportSheetProps {
    open: boolean
    config: FormConfig
    /** Read when the sheet opens. */
    page?: ReportPage | undefined
    /** Not called while a report is on its way: the sheet stays open then. */
    onClose: () => void
    /** What opened it, and gets the focus back. */
    opener?: RefObject<HTMLElement | null> | undefined
    /** Called once a report is sent, with its files. The sheet stays open with its thanks. */
    onSent?: ((report: CreatedReport) => void) | undefined
    /** Opens the sent report where the sheet is; without it "Follow the report" leads to its page. */
    onFollow?: ((report: CreatedReport) => void) | undefined
}

function emptyDraft(config: FormConfig): Draft {
    return { type: config.types[0]?.value ?? '', title: '', description: BLANK, files: [] }
}

function pageContext(page: ReportPage | undefined): ReportInput['page'] {
    const url = new URL(page?.url ?? window.location.href, window.location.href).href

    return page?.component ? { url, inertia: { component: page.component } } : { url }
}

/** The report form in a drawer. Keep it mounted while it is closed: it holds the draft. */
export function ReportSheet({ open, config, page, onClose, opener, onSent, onFollow }: ReportSheetProps) {
    const uid = useId()
    const sending = useRef(false)
    // Unlike `sending`, held after 'sent' until a fresh form shows, so a submit or a file queued before that render is ignored.
    const sendLock = useRef(false)
    const nextFileId = useRef(0)
    const [shown, setShown] = useState(false)
    const [context, setContext] = useState<ReportInput['page']>({ url: '' })
    const [draft, setDraft] = useState(() => emptyDraft(config))
    const [notices, setNotices] = useState<readonly string[]>([])
    const [sendState, setSendState] = useState<SendState | null>(null)

    if (open !== shown) {
        setShown(open)
        if (open) setContext(pageContext(page))
        if (open && sendState?.step === 'sent') setSendState(null)
    }
    useEffect(() => {
        if (sendState === null) sendLock.current = false
    }, [sendState])

    // Reads the ref, not the send state, so an Escape pressed before the 'sending' render is ignored too.
    const close = useCallback(() => {
        if (!sending.current) onClose()
    }, [onClose])

    function setField(field: Exclude<Field, 'description'>, value: string): void {
        setDraft((current) => ({ ...current, [field]: value }))
    }

    /** Those that may go with the report. The form says why for the others. */
    function accept(files: readonly File[]): readonly File[] {
        if (sendLock.current) return []

        const accepted: File[] = []
        const has = draft.files.length + imagesIn(draft.description).length
        const messages: string[] = []
        let full = false
        for (const file of files) {
            const problem = checkFile(file, config.attachments)
            if (problem !== null) {
                messages.push(fill(problem === 'type' ? config.strings.file_type_not_allowed : config.strings.file_too_large, { name: file.name }))
            } else if (has + accepted.length >= config.attachments.max_files) {
                full = true
            } else {
                accepted.push(file)
            }
        }
        if (full) messages.push(config.strings.max_files_reached)

        setNotices(messages)

        return accepted
    }

    function addFiles(files: readonly File[]): void {
        const added: PickedFile[] = files.map((file) => ({ id: nextFileId.current++, file }))
        if (added.length > 0) setDraft((current) => ({ ...current, files: [...current.files, ...added] }))
    }

    /** Images go between the lines of the description, other files beside it. */
    function acceptInText(files: readonly File[]): readonly File[] {
        const accepted = accept(files)
        addFiles(accepted.filter((file) => !isImage(file)))

        return accepted.filter(isImage)
    }

    function removeFile(id: number): void {
        if (sending.current) return
        setDraft((current) => ({ ...current, files: current.files.filter((entry) => entry.id !== id) }))
    }

    function submit(): void {
        if (sendLock.current) return
        sendLock.current = true
        sending.current = true

        const { type, title, description, files } = draft
        const input: ReportInput = { type, title, description: description.text, ...(description.format === 'markdown' ? { format: 'markdown' } : {}), page: context }
        void sendReport(config, input, [...imagesIn(description), ...files], (next) => {
            if (next.step === 'sent' || next.step === 'failed') sending.current = false
            if (next.step === 'failed') sendLock.current = false
            if (next.step === 'sent') {
                setDraft(emptyDraft(config))
                setNotices([])
            }
            setSendState(next)
            if (next.step === 'sent') onSent?.(next.report)
        })
    }

    return (
        <Drawer open={open} onClose={close} labelledBy={`${uid}-heading`} opener={opener} id={`${uid}-panel`}>
            <ReportPanel
                config={config}
                uid={uid}
                pageUrl={context.url}
                draft={draft}
                notices={notices}
                state={sendState}
                onField={setField}
                onDescription={(description: Written) => setDraft((current) => ({ ...current, description }))}
                onFiles={(files) => addFiles(accept(files))}
                onFilesInText={acceptInText}
                onRemove={removeFile}
                onSubmit={submit}
                onClose={close}
                onNew={() => setSendState(null)}
                onFollow={onFollow}
            />
        </Drawer>
    )
}
