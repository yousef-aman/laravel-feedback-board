import { createElement } from 'react'
import type { ReactNode } from 'react'

export interface FeedbackScreen {
    /** The address of `screens.js`. */
    script: string
    /** Null for a user who may not open the screen. */
    config: object | null
}

function screen(element: string) {
    return ({ script, config }: FeedbackScreen): ReactNode => {
        if (config === null) return null

        // As text, "</script>" would end the script on a page that the server renders.
        const json = JSON.stringify(config).replace(/</g, '\\u003c')

        return (
            <>
                <script async type="module" src={script} />
                {/* A page of a panel always has a heading. */}
                {createElement(element, { class: 'fb-scope', 'no-heading': '' }, <script type="application/json" dangerouslySetInnerHTML={{ __html: json }} />)}
            </>
        )
    }
}

/** By the `type` of the component on the server. */
export const components = {
    'feedback-board-kanban': screen('feedback-board-kanban'),
    'feedback-board-reports': screen('feedback-board-reports'),
}
