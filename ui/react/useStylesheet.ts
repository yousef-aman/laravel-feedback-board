import { useEffect, useState } from 'react'

const settled = new WeakSet<HTMLLinkElement>()

function pageNonce(): string {
    for (const element of Array.from(document.querySelectorAll<HTMLElement>('[nonce]'))) {
        const nonce = element.nonce || element.getAttribute('nonce')
        if (nonce) return nonce
    }

    return ''
}

function stylesheetLink(href: string): HTMLLinkElement {
    const absolute = new URL(href, document.baseURI).href
    const existing = Array.from(document.querySelectorAll<HTMLLinkElement>('link[rel="stylesheet"]')).find((link) => link.href === absolute)
    if (existing !== undefined) return existing

    const link = document.createElement('link')
    link.rel = 'stylesheet'
    link.href = href
    link.setAttribute('data-fb-stylesheet', '')
    const nonce = pageNonce()
    if (nonce !== '') {
        link.nonce = nonce
        link.setAttribute('nonce', nonce)
    }
    const settle = () => {
        settled.add(link)
    }
    link.addEventListener('load', settle)
    link.addEventListener('error', settle)
    document.head.appendChild(link)

    return link
}

export function useStylesheet(href: string): boolean {
    const [readyHref, setReadyHref] = useState<string | null>(null)

    useEffect(() => {
        const link = stylesheetLink(href)
        // A link another button (or Strict Mode's second effect run) added may still be loading.
        if (!link.hasAttribute('data-fb-stylesheet') || settled.has(link)) {
            setReadyHref(href)
            return undefined
        }

        const done = () => setReadyHref(href)
        link.addEventListener('load', done)
        link.addEventListener('error', done)

        return () => {
            link.removeEventListener('load', done)
            link.removeEventListener('error', done)
        }
    }, [href])

    return readyHref === href
}
