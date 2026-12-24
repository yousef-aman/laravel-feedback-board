import type { Status } from '../../core'
import { useScreen } from '../ScreenRoot'

export const STATUS_COLORS: Readonly<Record<Status, string>> = {
    new: 'gray',
    in_review: 'info',
    in_progress: 'warning',
    resolved: 'success',
    closed: 'gray',
    declined: 'danger',
}

export function StatusBadge({ status }: { status: Status }) {
    const { t } = useScreen()

    return <span className={`fb-badge fb-badge--${STATUS_COLORS[status]}`}>{t(`status.${status}`)}</span>
}
