import { createRoot } from 'react-dom/client'
import { ReportSheet } from '../react/ReportSheet'
import type { ReportSheetProps } from '../react/ReportSheet'

export interface MountedForm {
    render: (props: ReportSheetProps) => void
    unmount: () => void
}

/** What the button asks of this file. The draft stays between two openings, but not for another user. */
export function mountForm(place: HTMLElement): MountedForm {
    const root = createRoot(place)

    return {
        render: (props) => root.render(<ReportSheet key={props.config.urls.reports} {...props} />),
        unmount: () => root.unmount(),
    }
}
