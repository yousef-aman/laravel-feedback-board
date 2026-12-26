import { useEffect, useState } from 'react'
import { addStylesheet } from '../core'

/** Whether a stylesheet has loaded or failed; at once when there is none to add. A new address does not take away what is on the page. */
export function useStylesheet(href: string | null): boolean {
    const [ready, setReady] = useState(false)

    useEffect(() => (href === null ? undefined : addStylesheet(document, href, () => setReady(true))), [href])

    return href === null || ready
}
