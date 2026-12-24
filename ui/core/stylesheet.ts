const MARK = 'data-fb-stylesheet'

function pageNonce(): string {
    for (const element of Array.from(document.querySelectorAll<HTMLElement>('[nonce]'))) {
        const nonce = element.nonce || element.getAttribute('nonce')
        if (nonce) return nonce
    }

    return ''
}

function linkIn(root: Document | ShadowRoot, href: string): HTMLLinkElement {
    const absolute = new URL(href, document.baseURI).href
    const existing = Array.from(root.querySelectorAll<HTMLLinkElement>('link[rel="stylesheet"]')).find((link) => link.href === absolute)
    if (existing !== undefined) return existing

    const link = document.createElement('link')
    link.rel = 'stylesheet'
    link.href = href
    link.setAttribute(MARK, '')
    const nonce = pageNonce()
    if (nonce !== '') {
        link.nonce = nonce
        link.setAttribute('nonce', nonce)
    }
    const settle = () => link.setAttribute(MARK, 'ready')
    link.addEventListener('load', settle)
    link.addEventListener('error', settle)
    if (root instanceof ShadowRoot) root.prepend(link)
    else root.head.append(link)

    return link
}

/** Adds the stylesheet once and calls back when it has loaded or failed; at once when that is over. */
export function addStylesheet(root: Document | ShadowRoot, href: string, onReady: () => void): () => void {
    const link = linkIn(root, href)
    // Empty while a link of ours loads; a link the page brought itself has no mark.
    if (link.getAttribute(MARK) !== '') {
        onReady()

        return () => undefined
    }

    const done = () => onReady()
    link.addEventListener('load', done)
    link.addEventListener('error', done)

    return () => {
        link.removeEventListener('load', done)
        link.removeEventListener('error', done)
    }
}
