import { fireEvent, render, screen } from '@testing-library/react'
import type { UserEvent } from '@testing-library/user-event'
import type { ReactNode } from 'react'
import type { ReportsScreenConfig } from '../../../ui/core/contract'
import type { CreatedReport, FormConfig, ReportsConfig } from '../../../ui/core/types'
import { ReportButton } from '../../../ui/react'
import type { ReportButtonProps } from '../../../ui/react'
import { ScreenRoot } from '../../../ui/react/ScreenRoot'
import { SurfaceContext } from '../../../ui/react/Surface'
import reportsScreen from '../../contract/reports-screen.json'

export function formConfig(overrides: Partial<FormConfig> = {}): FormConfig {
    return {
        v: 1,
        access: 'form',
        theme: 'class',
        dir: 'ltr',
        urls: {
            reports: 'http://localhost/feedback-board/api/v1/reports?guard=web&locale=en&signature=96f7cbda',
            my_reports: 'http://localhost/feedback-board/feedback',
            stylesheet: 'http://localhost/feedback-board/assets/stylesheet?id=9f5b91894dc2',
        },
        attachments: { max_files: 10, max_kb: 10240, extensions: ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'txt', 'log'] },
        types: [
            { value: 'bug', label: 'Bug', hint: "Something doesn't work as it should", icon: 'exclamation-triangle' },
            { value: 'feature', label: 'Feature request', hint: 'An idea to improve the app', icon: 'light-bulb' },
            { value: 'question', label: 'Question', hint: 'How to use something', icon: 'question-mark-circle' },
            { value: 'other', label: 'Other', hint: 'Any other note', icon: 'ellipsis-horizontal-circle' },
        ],
        strings: {
            launcher: 'Report an issue',
            close: 'Close',
            heading: 'Report an issue',
            intro: 'Describe what happened. Your report reaches the support team, and you can follow the reply from “My reports”.',
            type: 'Report type',
            title: 'Title',
            title_placeholder: 'Example: the Save button does nothing on the orders page',
            description: 'Details',
            description_placeholder: 'What were you trying to do, and what happened instead?',
            attachments: 'Attachments',
            drop: 'Drag images or files here, or',
            browse: 'choose from your device',
            submit: 'Send report',
            cancel: 'Cancel',
            view_reports: 'My previous reports',
            sent_title: 'We received your report',
            sent_ref: 'Report number',
            sent_body: "We'll notify you when someone replies, and you can always find it in “My reports”.",
            follow: 'Follow the report',
            send_another: 'New report',
            attachments_hint: 'or paste a screenshot directly · Allowed: JPG, JPEG, PNG, GIF, WEBP, PDF, TXT, LOG · up to 10 MB each · Up to 10 files',
            max_files_reached: 'You can attach up to 10 files.',
            remove_file: 'Remove :name',
            context_note: 'We attach the page you were on and your browser automatically, so we can find the problem faster.',
            sending: 'Sending…',
            error_session: 'Your session has expired. Reload the page and try again.',
            error_rate_limited: 'Too many reports in a short time. Wait a minute and try again.',
            error_generic: 'The report could not be sent. Try again.',
            uploading_files: 'Uploading attachments: :current of :total · :percent%',
            attachments_failed_named: 'These attachments could not be saved: :names',
            file_too_large: ':name is larger than 10 MB.',
            file_type_not_allowed: ':name is not an allowed file type.',
            size_kb: ':size KB',
            size_mb: ':size MB',
            load_failed: 'This could not be loaded.',
        },
        ...overrides,
    }
}

export function reportsConfig(): ReportsConfig {
    return {
        v: 1,
        access: 'reports',
        theme: 'class',
        dir: 'ltr',
        urls: { my_reports: 'http://localhost/feedback-board/feedback', stylesheet: 'http://localhost/feedback-board/assets/stylesheet?id=9f5b91894dc2' },
        strings: { my_reports: 'My reports' },
    }
}

export function createdReport(id = 42): CreatedReport {
    return {
        id,
        url: `http://localhost/feedback-board/feedback/${id}`,
        attachments: { url: `http://localhost/feedback-board/api/v1/reports/${id}/attachments?signature=x`, max_files: 10, open_until: '2026-12-20T05:00:00+00:00' },
    }
}

export function stylesheetLink(): HTMLLinkElement {
    const link = document.head.querySelector<HTMLLinkElement>('link[data-fb-stylesheet]')
    if (link === null) throw new Error('The stylesheet link was not added.')
    return link
}

export function launcher(): HTMLElement {
    return screen.getByRole('button', { name: 'Report an issue' })
}

export async function openForm(user: UserEvent, props: Partial<ReportButtonProps> = {}): Promise<HTMLElement> {
    render(<ReportButton config={formConfig()} {...props} />)
    fireEvent.load(stylesheetLink())
    await user.click(launcher())

    return screen.getByRole('dialog')
}

export function file(name: string, type = 'image/png', size?: number): File {
    const made = new File(['x'], name, { type })
    if (size !== undefined) Object.defineProperty(made, 'size', { value: size })

    return made
}

export function listedNames(): string[] {
    return Array.from(document.querySelectorAll('.fb-upload__name')).map((element) => element.textContent ?? '')
}

export function errorTexts(): string[] {
    return Array.from(document.querySelectorAll('.fb-error')).map((element) => element.textContent ?? '')
}

/** Without the editor, unless a test asks for it. */
export function reportsScreenConfig(overrides: Partial<ReportsScreenConfig> = {}): ReportsScreenConfig {
    const { form, ...config } = reportsScreen as unknown as ReportsScreenConfig

    return { ...config, editor: null, form: form && { ...form, editor: null }, ...overrides }
}

/** Draws parts of a screen as an element does: the stylesheet is there, dialogs go to `overlay`. */
export function InScreen({ children, config = reportsScreenConfig(), overlay = document.body }: { children: ReactNode; config?: ReportsScreenConfig; overlay?: HTMLElement }) {
    return (
        <SurfaceContext.Provider value={{ overlay }}>
            <ScreenRoot config={config}>{children}</ScreenRoot>
        </SurfaceContext.Provider>
    )
}

/** An element of the page with a shadow root, and a place to draw in it. */
export function shadowPlace(): { host: HTMLElement; root: ShadowRoot; place: HTMLElement } {
    const host = document.createElement('div')
    document.body.append(host)
    const root = host.attachShadow({ mode: 'open' })
    const place = document.createElement('div')
    root.append(place)

    return { host, root, place }
}
