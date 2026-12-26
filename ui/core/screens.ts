import type {
    AgentKey,
    AgentLevel,
    Attachment,
    BoardDocument,
    CardPlace,
    DeveloperReport,
    IssuedAgentKey,
    PostedComment,
    Priority,
    ReporterReport,
    ReportRow,
    Status,
} from './contract'
import { once } from './once'
import { request } from './request'
import type { ReportConfig } from './types'
import { type Progress, upload } from './upload'

export interface Api {
    url: string
    query: string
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

function comment<T>(api: Api, path: string, fields: Readonly<Record<string, string | boolean>>, file: File | null, onProgress?: Progress): Promise<T> {
    const url = address(api, path)
    if (file === null) return once([url, fields], null, (headers) => request(url, { body: fields, headers }))

    const form = new FormData()
    for (const [name, value] of Object.entries(fields)) form.append(name, typeof value === 'boolean' ? String(Number(value)) : value)
    form.append('file', file, file.name)

    return once([url, fields], file, (headers) => upload(url, form, onProgress, headers))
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

export function replyToReport(api: Api, id: number, { body, file }: { body: string; file: File | null }, onProgress?: Progress): Promise<PostedComment<ReporterReport>> {
    return comment(api, `reports/${id}/replies`, { body }, file, onProgress)
}

export function answerReport(api: Api, id: number, answer: { fixed: boolean; asked_at: string; note?: string }): Promise<ReporterReport> {
    return write(api, `reports/${id}/answer`, answer)
}

export function attachToComment(api: Api, commentId: number, file: File, onProgress: Progress): Promise<Attachment> {
    const form = new FormData()
    form.append('file', file, file.name)

    return upload(address(api, `comments/${commentId}/attachments`), form, onProgress)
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
    { body, internal, file }: { body: string; internal: boolean; file: File | null },
    onProgress?: Progress,
): Promise<PostedComment<DeveloperReport>> {
    return comment(api, `board/reports/${id}/comments`, { body, internal }, file, onProgress)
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
