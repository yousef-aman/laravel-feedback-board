import type { TextFormat } from './contract'
import type { EditorConfig } from './editor'

export type Theme = 'class' | 'system' | 'light' | 'dark'

export interface ReportTypeOption {
    value: string
    label: string
    hint: string
    icon: string
}

export interface FormStrings {
    launcher: string
    close: string
    heading: string
    intro: string
    type: string
    title: string
    title_placeholder: string
    description: string
    description_placeholder: string
    attachments: string
    drop: string
    browse: string
    submit: string
    cancel: string
    view_reports: string
    sent_title: string
    sent_ref: string
    sent_body: string
    follow: string
    send_another: string
    attachments_hint: string
    max_files_reached: string
    remove_file: string
    context_note: string
    sending: string
    error_session: string
    error_rate_limited: string
    error_generic: string
    uploading_files: string
    attachments_failed_named: string
    file_too_large: string
    file_type_not_allowed: string
    size_kb: string
    size_mb: string
    load_failed: string
}

export interface FormConfig {
    v: number
    access: 'form'
    theme: Theme
    dir: 'ltr' | 'rtl'
    urls: { reports: string; my_reports: string; stylesheet: string }
    attachments: { max_files: number; max_kb: number; extensions: readonly string[] }
    types: readonly ReportTypeOption[]
    /** Absent or null: the details are a plain text field. */
    editor?: EditorConfig | null | undefined
    strings: FormStrings
}

export interface ReportsConfig {
    v: number
    access: 'reports'
    theme: Theme
    dir: 'ltr' | 'rtl'
    urls: { my_reports: string; stylesheet: string }
    strings: { my_reports: string }
}

export type ReportConfig = FormConfig | ReportsConfig

export interface ReportInput {
    type: string
    title: string
    description: string
    format?: TextFormat | undefined
    page: { url: string; inertia?: { component: string } }
}

export interface CreatedReport {
    id: number
    url: string
    attachments: { url: string; max_files: number; open_until: string }
}
