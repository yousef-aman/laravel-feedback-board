import { usePage } from '@inertiajs/react'
import type { ReactElement } from 'react'
import type { ReportConfig } from '../core'
import { ReportButton as Button } from '../react/ReportButton'

type SharedProps = { feedbackBoard?: ReportConfig | null }

export function ReportButton(): ReactElement | null {
    const page = usePage<SharedProps>()

    return <Button config={page.props.feedbackBoard} page={{ url: page.url, component: page.component }} />
}
