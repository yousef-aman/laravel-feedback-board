import type { IconName, ReportType } from '../../core'
import { Icon } from '../Icon'

export const TYPE_ICONS: Readonly<Record<ReportType, IconName>> = {
    bug: 'exclamation-triangle',
    feature: 'light-bulb',
    question: 'question-mark-circle',
    other: 'ellipsis-horizontal-circle',
}

export function TypeIcon({ type, size }: { type: ReportType; size?: 'sm' }) {
    return (
        <span className={`fb-type-icon fb-type-icon--${type}${size === 'sm' ? ' fb-type-icon--sm' : ''}`} aria-hidden="true">
            <Icon name={TYPE_ICONS[type]} />
        </span>
    )
}
