import { useEffect, useId, useRef, useState } from 'react'
import type { RefObject } from 'react'
import { BLANK, openReport, ReportApiError } from '../../core'
import type { ReporterReport, ReportRow, ReportsScreenConfig, Written } from '../../core'
import { Icon } from '../Icon'
import { Drawer } from '../parts/Drawer'
import { EditsProvider } from '../parts/EditText'
import { LoadFailed } from '../parts/LoadFailed'
import { StatusBadge } from '../parts/StatusBadge'
import { TypeIcon } from '../parts/TypeIcon'
import { useScreen } from '../ScreenRoot'
import { useLoad } from '../useLoad'
import type { Loaded } from '../useLoad'
import { isLate, ReportDetails } from './ReportDetails'
import type { Saved } from './ReportDetails'

interface ReportDrawerProps {
    /** The open report, or null. */
    id: number | null
    list: Loaded<readonly ReportRow[]>
    opener: RefObject<HTMLElement | null>
    onClose: () => void
    /** What the page has to say, because there is no drawer to say it in. */
    onProblem: (text: string) => void
}

function isRefused(error: unknown): boolean {
    return error instanceof ReportApiError && (error.status === 403 || error.status === 404)
}

export function ReportDrawer({ id, list, opener, onClose, onProblem }: ReportDrawerProps) {
    const { api, config, errorText, t } = useScreen<ReportsScreenConfig>()
    const uid = useId()
    const { data, error, reload, change } = useLoad(id, () => openReport(api, id as number))
    // By report, so it waits there when the drawer is closed or a reply could not be saved after that.
    const [replies, setReplies] = useState<Readonly<Record<number, Written>>>({})
    const closeButton = useRef<HTMLButtonElement>(null)
    const opening = useRef({ id })
    useEffect(() => {
        opening.current = { id }
    }, [id])
    const row = list.data?.find((one) => one.id === id)
    // The list knows enough for the head while the report loads.
    const head = data ?? row
    const nothing = data === null && error !== null && (isRefused(error) || (list.data !== null && row === undefined))

    useEffect(() => {
        if (!nothing) return
        onProblem(errorText(error, 'read'))
        onClose()
    }, [nothing, error, errorText, onClose, onProblem])

    async function save(write: () => Promise<ReporterReport>): Promise<Saved> {
        const mine = opening.current
        const failure = await change(write).then((): unknown => null, (reason: unknown) => reason)
        const closed = opening.current !== mine
        if (closed && failure !== null) onProblem(isLate(failure) ? t('answer.late') : errorText(failure, 'write'))
        if (failure === null || isLate(failure)) {
            list.reload()
            if (closed && opening.current.id === mine.id) reload()
        }

        return { failure, closed }
    }

    async function reread(edited: number): Promise<void> {
        list.reload()
        if (opening.current.id === edited) await change(() => openReport(api, edited)).catch(reload)
    }

    const setRows = list.set
    useEffect(() => {
        if (data === null || row === undefined) return
        const now = { status: data.status, replies: data.comments.length, unread: 0 }
        if (row.status === now.status && row.replies === now.replies && row.unread === 0) return
        setRows((rows) => rows.map((one) => (one.id === data.id ? { ...one, ...now } : one)))
    }, [data, row, setRows])

    const failed = error !== null && <LoadFailed error={error} onRetry={reload} focus={closeButton} />

    return (
        <EditsProvider reread={reread} tell={(edited, text) => opening.current.id !== edited && onProblem(text)}>
            <Drawer open={head !== undefined} onClose={onClose} labelledBy={`${uid}-title`} opener={opener} id={`${uid}-report`} wide>
                {head !== undefined && (
                    <div className="fb-scope fb-item fb-sheet" data-fb-theme={config.theme} dir={config.dir}>
                        <div className="fb-slide-over__head">
                            <TypeIcon type={head.type} />
                            <div className="fb-slide-over__titles">
                                <h2 id={`${uid}-title`} className="fb-slide-over__title" dir="auto">
                                    {head.title}
                                </h2>
                                <p className="fb-slide-over__sub">
                                    <span>{`#${head.id} · ${t(`type.${head.type}`)}`}</span>
                                    <StatusBadge status={head.status} />
                                </p>
                            </div>
                            <button ref={closeButton} type="button" className="fb-icon-btn" onClick={onClose} aria-label={t('close')}>
                                <Icon name="x-mark" />
                            </button>
                        </div>
                        {data === null ? (
                            <div className="fb-sheet__body">{failed}</div>
                        ) : (
                            <ReportDetails
                                key={data.id}
                                report={data}
                                reply={replies[data.id] ?? BLANK}
                                onReply={(edit) => setReplies((all) => ({ ...all, [data.id]: edit(all[data.id] ?? BLANK) }))}
                                save={save}
                                onProblem={onProblem}
                            >
                                {failed}
                            </ReportDetails>
                        )}
                    </div>
                )}
            </Drawer>
        </EditsProvider>
    )
}
