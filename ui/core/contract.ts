import type { EditorConfig } from './editor'
import type { FormConfig, Theme } from './types'

export type Status = 'new' | 'in_review' | 'in_progress' | 'resolved' | 'closed' | 'declined'
export type ReportType = 'bug' | 'feature' | 'question' | 'other'
export type Priority = 'low' | 'medium' | 'high' | 'urgent'
export type AuthorRole = 'reporter' | 'developer' | 'ai'
export type ReporterAnswer = 'fixed' | 'not_fixed'
export type TextFormat = 'plain' | 'markdown'
export type AgentLevel = 'notes' | 'drafts' | 'send'
export type LabelColor = 'gray' | 'red' | 'orange' | 'yellow' | 'green' | 'blue' | 'purple' | 'pink'

export interface Attachment {
    id: number
    name: string
    url: string
    /** An allow-listed image, served inline; anything else downloads. */
    image: boolean
    size: number | null
    /** Names an image from a text beside it: `![name](image:KEY)`. */
    key: string | null
    created_at: string | null
}

/** How a text was written, when its author last changed it, and whether the reader may change it. */
export interface TextState {
    format: TextFormat
    edited_at: string | null
    editable: boolean
}

export type StringTree = { readonly [key: string]: string | StringTree }

export type TimeUnit = 'year' | 'month' | 'week' | 'day' | 'hour' | 'minute' | 'second'

/** Patterns with `:n` for the count, and per count from 1 the index of its pattern; later counts use the last digit. */
export interface TimePatterns {
    p: readonly string[]
    i: string
}

export interface TimeTable {
    ago: Readonly<Record<TimeUnit, TimePatterns>>
    span: Readonly<Record<TimeUnit, TimePatterns>>
}

export interface ImageLimits {
    max_files: number
    max_kb: number
    extensions: readonly string[]
}

interface ScreenConfig {
    v: number
    theme: Theme
    dir: 'ltr' | 'rtl'
    /** A BCP 47 tag. */
    locale: string
    app: { name: string; url: string }
    /** `query` is opaque and goes on every request. */
    api: { url: string; query: string }
    urls: { stylesheet: string }
    /** What the comment composers accept; null when they take no image. */
    images: ImageLimits | null
    /** Absent or null: texts are written in plain text fields. */
    editor?: EditorConfig | null | undefined
    time: TimeTable | null
    strings: StringTree
}

export interface ReportsScreenConfig extends ScreenConfig {
    /** Null for a user who may follow earlier reports but not send new ones. */
    form: FormConfig | null
}

export interface BoardScreenConfig extends ScreenConfig {
    /** Null when agents cannot connect. */
    agents: { levels: readonly AgentLevel[] } | null
    /** Whether the server stores labels, due dates, members and checklists. */
    planning?: boolean | undefined
}

export interface Label {
    id: number
    name: string
    color: LabelColor
}

/** A developer, by a key that means nothing outside this screen. */
export interface Person {
    key: string
    name: string
}

export interface Task {
    id: number
    text: string
    done: boolean
}

export interface Checklist {
    id: number
    title: string
    tasks: readonly Task[]
}

export interface ReportRow {
    id: number
    type: ReportType
    title: string
    status: Status
    activity_at: string | null
    replies: number
    unread: number
}

export interface ReporterComment extends TextState {
    id: number
    role: AuthorRole
    mine: boolean
    body: string
    created_at: string | null
    attachments: readonly Attachment[]
}

export interface ReporterReport extends TextState {
    id: number
    type: ReportType
    title: string
    description: string | null
    status: Status
    created_at: string | null
    page_url: string | null
    /** When a closed or declined report reached that status. */
    closed_at: string | null
    /** The report's own files; a comment's are on the comment. */
    attachments: readonly Attachment[]
    /** Oldest first. */
    comments: readonly ReporterComment[]
    /** Set while "Did this fix the problem?" is open; sent back with the answer. */
    asked_at: string | null
    confirmed: boolean
    /** The reader's mark before this request: team comments after it are new. */
    read_before: string | null
}

export interface BoardCard {
    id: number
    type: ReportType
    title: string
    status: Status
    priority: Priority | null
    created_at: string | null
    reporter: string | null
    assignee: string | null
    cover: Attachment | null
    replies: number
    internal: number
    attachments: number
    news: { new: boolean; unread: number } | null
    answer: ReporterAnswer | null
    /** A reply an agent wrote waits for a person. */
    prepared: boolean
    /** Ids of the board's labels. */
    labels: readonly number[]
    /** A day: `2026-06-20`. */
    due_on: string | null
    members: readonly string[]
    /** Of every checklist together; null without a task. */
    tasks: { done: number; total: number } | null
}

/** The cards right above and right below the place a card is put at. */
export interface CardPlace {
    above: number | null
    below: number | null
}

export interface BoardNumbers {
    /** Seconds. */
    median: number | null
    resolved: number
    by_agent: number | null
    confirmed: number
    not_yet: number
}

export interface BoardDocument {
    /** Every report: the newest first, except those a developer has put elsewhere in their column. */
    reports: readonly BoardCard[]
    labels: readonly Label[]
    numbers: BoardNumbers
}

export type ContextField = 'page_url' | 'browser' | 'locale' | 'route' | 'code' | 'frontend_file' | 'app_version'

export interface ContextRow {
    field: ContextField
    value: string
    href: string | null
}

export interface AgentAuthor {
    name: string | null
    key: string
}

export interface FeedComment extends TextState {
    kind: 'comment'
    id: number
    role: AuthorRole
    /** Null: the screen shows the role instead. */
    name: string | null
    internal: boolean
    body: string
    created_at: string | null
    attachments: readonly Attachment[]
    written_by: AgentAuthor | null
}

export type ActivityAction =
    | 'created'
    | 'status_changed'
    | 'assigned'
    | 'unassigned'
    | 'priority_changed'
    | 'type_changed'
    | 'reporter_confirmed'
    | 'reporter_reopened'
    | 'due_changed'
    | 'member_added'
    | 'member_removed'

export interface FeedActivity {
    kind: 'activity'
    id: number
    action: ActivityAction
    actor: string | null
    from: Status | null
    /** A status, priority or type value or a day, by the action; null for one that was cleared. */
    to: string | null
    /** The person who was assigned, added or removed. */
    assignee: string | null
    created_at: string | null
}

export type FeedEntry = FeedComment | FeedActivity

export interface PreparedReply {
    state: 'draft' | 'approved'
    outcome: Status
    body: string
    image_url: string | null
    written_by: AgentAuthor
    approved_by: string | null
    /** Sent back with every action on this reply. */
    fingerprint: string
}

export interface DeveloperReport extends TextState {
    id: number
    type: ReportType
    title: string
    description: string | null
    status: Status
    priority: Priority | null
    created_at: string | null
    reporter: string | null
    assignee: string | null
    answer: ReporterAnswer | null
    cover: Attachment | null
    /** Every file, comments' and internal notes' included. */
    attachments: readonly Attachment[]
    context: readonly ContextRow[]
    pull_request: string | null
    /** Newest first. */
    feed: readonly FeedEntry[]
    prepared: PreparedReply | null
    labels: readonly number[]
    due_on: string | null
    members: readonly Person[]
    checklists: readonly Checklist[]
}

/** A report's own text after an edit. */
export interface ReportText {
    id: number
    title: string
    description: string | null
    format: TextFormat
    edited_at: string | null
    attachments: readonly Attachment[]
}

/** A comment's text after an edit. */
export interface CommentText {
    id: number
    body: string
    format: TextFormat
    edited_at: string | null
    attachments: readonly Attachment[]
}

export interface PostedComment<Report> {
    comment_id: number
    report: Report
}

export interface AgentKey {
    id: number
    name: string
    level: AgentLevel
    created_at: string | null
    last_used_at: string | null
}

export interface IssuedAgentKey {
    key: AgentKey
    /** Shown once. */
    plain: string
    command: string
    json: string
}

export type RefusalCode = 'late' | 'reopened' | 'gone' | 'changed' | 'approver_gone' | 'busy' | 'limit' | 'expired' | 'closed'
