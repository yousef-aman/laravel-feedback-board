import { useCallback, useId, useRef, useState } from 'react'
import type { ReactElement } from 'react'
import { checkFile, fill, sendReport } from '../core'
import type { FormConfig, ReportConfig, ReportInput, ReportsConfig, SendState } from '../core'
import { Icon } from './Icon'
import { ReportPanel } from './ReportPanel'
import type { Draft, Field, PickedFile } from './ReportPanel'
import { useDialog } from './useDialog'
import { useStylesheet } from './useStylesheet'

export interface ReportButtonProps {
    config: ReportConfig | null | undefined
    /** url may be relative; it is resolved against window.location.href. */
    page?: { url?: string | undefined; component?: string | undefined } | undefined
}

type Page = ReportButtonProps['page']

function emptyDraft(config: FormConfig): Draft {
    return { type: config.types[0]?.value ?? '', title: '', description: '', files: [] }
}

function pageContext(page: Page): ReportInput['page'] {
    const url = new URL(page?.url ?? window.location.href, window.location.href).href

    return page?.component ? { url, inertia: { component: page.component } } : { url }
}

function ReportsLink({ config }: { config: ReportsConfig }): ReactElement | null {
    const ready = useStylesheet(config.urls.stylesheet)
    if (!ready) return null

    return (
        <div className="fb-scope" data-fb-theme={config.theme} dir={config.dir}>
            <a className="fb-launcher" href={config.urls.my_reports}>
                <Icon name="chat-bubble-left-right" className="fb-launcher__icon" />
                <span className="fb-launcher__label">{config.strings.my_reports}</span>
            </a>
        </div>
    )
}

function FormLauncher({ config, page }: { config: FormConfig; page: Page }): ReactElement | null {
    const ready = useStylesheet(config.urls.stylesheet)
    const uid = useId()
    const launcher = useRef<HTMLButtonElement>(null)
    const panel = useRef<HTMLDivElement>(null)
    const sending = useRef(false)
    // Unlike `sending`, held after 'sent' until a fresh form shows, so a submit queued before that render cannot resend the old draft.
    const sendLock = useRef(false)
    const nextFileId = useRef(0)
    const [open, setOpen] = useState(false)
    const [context, setContext] = useState<ReportInput['page']>({ url: '' })
    const [draft, setDraft] = useState(() => emptyDraft(config))
    const [notices, setNotices] = useState<readonly string[]>([])
    const [sendState, setSendState] = useState<SendState | null>(null)

    // Reads the ref, not the send state, so an Escape pressed before the 'sending' render is ignored too.
    const close = useCallback(() => {
        if (!sending.current) setOpen(false)
    }, [])
    useDialog(open, close, panel, launcher)

    function startOver(): void {
        sendLock.current = false
        setSendState(null)
    }

    function show(): void {
        if (sendState?.step === 'sent') startOver()
        setContext(pageContext(page))
        setOpen(true)
    }

    function setField(field: Field, value: string): void {
        setDraft((current) => ({ ...current, [field]: value }))
    }

    function addFiles(files: readonly File[]): void {
        if (sending.current || sendState?.step === 'sent') return

        const accepted: PickedFile[] = []
        const messages: string[] = []
        let full = false
        for (const file of files) {
            const problem = checkFile(file, config.attachments)
            if (problem !== null) {
                messages.push(fill(problem === 'type' ? config.strings.file_type_not_allowed : config.strings.file_too_large, { name: file.name }))
            } else if (draft.files.length + accepted.length >= config.attachments.max_files) {
                full = true
            } else {
                accepted.push({ id: nextFileId.current++, file })
            }
        }
        if (full) messages.push(config.strings.max_files_reached)

        setNotices(messages)
        if (accepted.length > 0) setDraft((current) => ({ ...current, files: [...current.files, ...accepted] }))
    }

    function removeFile(id: number): void {
        if (sending.current) return
        setDraft((current) => ({ ...current, files: current.files.filter((entry) => entry.id !== id) }))
    }

    function submit(): void {
        if (sendLock.current) return
        sendLock.current = true
        sending.current = true

        const input: ReportInput = { type: draft.type, title: draft.title, description: draft.description, page: context }
        void sendReport(config, input, draft.files.map((entry) => entry.file), (next) => {
            if (next.step === 'sent' || next.step === 'failed') sending.current = false
            if (next.step === 'failed') sendLock.current = false
            if (next.step === 'sent') {
                setDraft(emptyDraft(config))
                setNotices([])
            }
            setSendState(next)
        })
    }

    if (!ready) return null

    return (
        <div className="fb-scope" data-fb-theme={config.theme} dir={config.dir}>
            <button ref={launcher} type="button" className="fb-launcher" onClick={show} aria-haspopup="dialog" aria-expanded={open}>
                <Icon name="chat-bubble-oval-left-ellipsis" className="fb-launcher__icon" />
                <span className="fb-launcher__label">{config.strings.launcher}</span>
            </button>
            {open && (
                <div className="fb-slide-over" id={`${uid}-panel`}>
                    <div className="fb-slide-over__backdrop" onClick={close} />
                    <div ref={panel} className="fb-slide-over__panel" role="dialog" aria-modal="true" aria-labelledby={`${uid}-heading`}>
                        <ReportPanel
                            config={config}
                            uid={uid}
                            pageUrl={context.url}
                            draft={draft}
                            notices={notices}
                            state={sendState}
                            onField={setField}
                            onFiles={addFiles}
                            onRemove={removeFile}
                            onSubmit={submit}
                            onClose={close}
                            onNew={startOver}
                        />
                    </div>
                </div>
            )}
        </div>
    )
}

// Both variants render nothing until useStylesheet's effect has run: nothing on the server or the first client render.
export function ReportButton({ config, page }: ReportButtonProps): ReactElement | null {
    if (!config) return null

    return config.access === 'form' ? <FormLauncher config={config} page={page} /> : <ReportsLink config={config} />
}
