import type {
    AgentKey,
    AgentLevel,
    Attachment,
    BoardDocument,
    CardPlace,
    CommentText,
    DeveloperReport,
    IssuedAgentKey,
    PostedComment,
    Priority,
    ReporterReport,
    ReportRow,
    ReportText,
    Status,
    TextFormat,
} from './contract'
import { once } from './once'
import { request } from './request'
import type { ReportConfig } from './types'
import { fileForm, type Progress, upload } from './upload'

export interface Api {
    url: string
    query: string
}

/** A comment with its first file; `key` when that stands in the text. */
export interface OutgoingText {
    body: string
    format?: TextFormat | undefined
    file: File | null
    key?: string | undefined
}

function address(api: Api, path: string): string {
    return api.query === '' ? `${api.url}/${path}` : `${api.url}/${path}?${api.query}`
}

function read<T>(api: Api, path: string): Promise<T> {
    return request(address(api, path))
}

function write<T>(api: Api, path: string, body: object): Promise<T> {
    return request(address(api, path), { body })
}

function comment<T>(api: Api, path: string, fields: Readonly<Record<string, string | boolean>>, { file, key }: OutgoingText, onProgress?: Progress): Promise<T> {
    const url = address(api, path)
    if (file === null) return once([url, fields], null, (headers) => request(url, { body: fields, headers }))

    return once([url, fields], file, (headers) => upload(url, fileForm(file, key, fields), onProgress, headers))
}

/** A plain text goes without its format, which is what a text without one is. */
function textFields({ body, format }: OutgoingText): Readonly<Record<string, string>> {
    return format === 'markdown' ? { body, format } : { body }
}

/** `GET config`: null for someone who may not use the button. */
export function loadButtonConfig(url: string): Promise<ReportConfig | null> {
    return request(url, { nullable: true })
}

export function listReports(api: Api): Promise<readonly ReportRow[]> {
    return read(api, 'reports')
}

export function openReport(api: Api, id: number): Promise<ReporterReport> {
    return read(api, `reports/${id}`)
}

export function replyToReport(api: Api, id: number, reply: OutgoingText, onProgress?: Progress): Promise<PostedComment<ReporterReport>> {
    return comment(api, `reports/${id}/replies`, textFields(reply), reply, onProgress)
}

export function answerReport(api: Api, id: number, answer: { fixed: boolean; asked_at: string; note?: string }): Promise<ReporterReport> {
    return write(api, `reports/${id}/answer`, answer)
}

export function attachToComment(api: Api, commentId: number, file: File, onProgress: Progress, key?: string): Promise<Attachment> {
    return upload(address(api, `comments/${commentId}/attachments`), fileForm(file, key), onProgress)
}

export function attachToReport(api: Api, id: number, file: File, onProgress: Progress, key?: string): Promise<Attachment> {
    return upload(address(api, `reports/${id}/attachments`), fileForm(file, key), onProgress)
}

/** `edited_at` is that of the text the author started from. */
export function editReport(api: Api, id: number, text: { title: string; description: string; format: TextFormat; edited_at: string | null }): Promise<ReportText> {
    return write(api, `reports/${id}/edit`, text)
}

export function editComment(api: Api, id: number, text: { body: string; format: TextFormat; edited_at: string | null }): Promise<CommentText> {
    return write(api, `comments/${id}/edit`, text)
}

export function loadBoard(api: Api): Promise<BoardDocument> {
    return read(api, 'board')
}

export function moveCard(api: Api, move: { report: number; status: Status; shown: Status } & Partial<CardPlace>): Promise<BoardDocument> {
    return write(api, 'board/moves', move)
}

export function openBoardReport(api: Api, id: number): Promise<DeveloperReport> {
    return read(api, `board/reports/${id}`)
}

export function setStatus(api: Api, id: number, change: { status: Status; shown: Status }): Promise<DeveloperReport> {
    return write(api, `board/reports/${id}/status`, change)
}

export function setPriority(api: Api, id: number, priority: Priority | null): Promise<DeveloperReport> {
    return write(api, `board/reports/${id}/priority`, { priority })
}

export function setAssignee(api: Api, id: number, assignee: 'me' | null): Promise<DeveloperReport> {
    return write(api, `board/reports/${id}/assignee`, { assignee })
}

export function postComment(
    api: Api,
    id: number,
    { internal, ...text }: OutgoingText & { internal: boolean },
    onProgress?: Progress,
): Promise<PostedComment<DeveloperReport>> {
    return comment(api, `board/reports/${id}/comments`, { ...textFields(text), internal }, text, onProgress)
}

export function prepared(
    api: Api,
    id: number,
    action: 'send' | 'approve' | 'edit' | 'discard',
    reply: { fingerprint: string; body?: string },
): Promise<DeveloperReport> {
    return write(api, `board/reports/${id}/prepared/${action}`, reply)
}

export function listAgentKeys(api: Api): Promise<readonly AgentKey[]> {
    return read(api, 'agent-keys')
}

export function createAgentKey(api: Api, key: { name: string; level: AgentLevel }): Promise<IssuedAgentKey> {
    return write(api, 'agent-keys', key)
}

export function revokeAgentKey(api: Api, id: number): Promise<readonly AgentKey[]> {
    return write(api, `agent-keys/${id}/revoke`, {})
}
