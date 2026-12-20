import type { ReactElement } from 'react'
import { ICONS } from '../core'
import type { IconName } from '../core'

export function Icon({ name, className }: { name: IconName; className?: string | undefined }): ReactElement {
    return (
        <svg
            className={className === undefined ? 'fb-icon' : `fb-icon ${className}`}
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            strokeWidth="1.5"
            strokeLinecap="round"
            strokeLinejoin="round"
            aria-hidden="true"
        >
            <path d={ICONS[name]} />
        </svg>
    )
}
