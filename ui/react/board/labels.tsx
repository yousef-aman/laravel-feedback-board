import { ReportApiError } from '../../core'
import type { Label, LabelColor, Priority, RefusalCode, ReporterAnswer, ReportType, Status } from '../../core'
import { STATUS_COLORS } from '../parts/StatusBadge'
import { TYPE_ICONS } from '../parts/TypeIcon'
import { useScreen } from '../ScreenRoot'
import type { Screen } from '../ScreenRoot'

export const PRIORITY_COLORS: Readonly<Record<Priority, string>> = { low: 'gray', medium: 'info', high: 'warning', urgent: 'danger' }

// In the order the screen shows them.
export const STATUSES = Object.keys(STATUS_COLORS) as Status[]
export const TYPES = Object.keys(TYPE_ICONS) as ReportType[]
export const PRIORITIES = Object.keys(PRIORITY_COLORS) as Priority[]
export const LABEL_COLORS: readonly LabelColor[] = ['gray', 'red', 'orange', 'yellow', 'green', 'blue', 'purple', 'pink']

export function isOneOf<T extends string>(values: readonly T[], value: string | null): value is T {
    return (values as readonly (string | null)[]).includes(value)
}

/** U+2068 and U+2069 are <bdi> as text: a Latin name keeps its order inside an Arabic sentence. */
export function isolate(text: string): string {
    return `\u2068${text}\u2069`
}

export function refusalOf(error: unknown): RefusalCode | null {
    return error instanceof ReportApiError ? error.code : null
}

/** Why a change of report `id` was not made. */
export function reason({ t, errorText }: Pick<Screen, 't' | 'errorText'>, error: unknown, id: number, busy: 'agents.busy' | 'outcomes.busy' = 'agents.busy'): string {
    const code = refusalOf(error)
    if (code === 'reopened') return t('answer.move_refused', { id })
    if (code === 'busy') return t(busy)
    // Only the server knows what it was: a prepared reply, or a label, a person or a task.
    if (code === 'gone') return (error as ReportApiError).message
    if (code === 'changed' || code === 'approver_gone') return t(`outcomes.${code}`)

    return errorText(error, 'write')
}

export function Tag({ label: { name, color } }: { label: Label }) {
    return (
        <span className={`fb-tag fb-tag--${color}`} dir="auto">
            {name}
        </span>
    )
}

/** What the reporter said to "Did this fix the problem?". */
export function AnswerBadge({ answer, className = '' }: { answer: ReporterAnswer; className?: string }) {
    const { t } = useScreen()

    return <span className={`fb-badge fb-badge--${answer === 'fixed' ? 'success' : 'warning'} ${className}`.trim()}>{t(`answer.badge_${answer}`)}</span>
}
