// @vitest-environment-options {"url": "http://localhost/"}
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { addStylesheet } from '../../../ui/core/stylesheet'

const HREF = 'http://localhost/feedback-board/assets/stylesheet?id=9f5b91894dc2'

function links(root: Document | ShadowRoot): HTMLLinkElement[] {
    return Array.from(root.querySelectorAll<HTMLLinkElement>('link[rel="stylesheet"]'))
}

function shadow(): ShadowRoot {
    const host = document.createElement('div')
    document.body.append(host)
    const root = host.attachShadow({ mode: 'open' })
    root.innerHTML = '<div class="fb-root"></div>'

    return root
}

beforeEach(() => {
    document.head.innerHTML = ''
    document.body.innerHTML = ''
})

afterEach(() => vi.restoreAllMocks())

describe('addStylesheet', () => {
    it('adds the link once and tells everyone who waits for it', () => {
        const first = vi.fn()
        const second = vi.fn()
        addStylesheet(document, HREF, first)
        addStylesheet(document, HREF, second)

        const [link, ...others] = links(document)
        expect(others).toEqual([])
        expect(link?.parentElement).toBe(document.head)
        expect(link?.href).toBe(HREF)
        expect(first).not.toHaveBeenCalled()

        link?.dispatchEvent(new Event('load'))
        expect(first).toHaveBeenCalledTimes(1)
        expect(second).toHaveBeenCalledTimes(1)
    })

    it.each(['load', 'error'])('is ready at once when the link has settled already with "%s"', (event) => {
        addStylesheet(document, HREF, () => undefined)
        links(document)[0]?.dispatchEvent(new Event(event))

        const late = vi.fn()
        addStylesheet(document, HREF, late)

        expect(late).toHaveBeenCalledTimes(1)
        expect(links(document)).toHaveLength(1)
    })

    it('goes on without styles when the file fails to load', () => {
        const ready = vi.fn()
        addStylesheet(document, HREF, ready)
        links(document)[0]?.dispatchEvent(new Event('error'))

        expect(ready).toHaveBeenCalledTimes(1)
    })

    it('takes a link the page already has as loaded', () => {
        document.head.innerHTML = '<link rel="stylesheet" href="/feedback-board/assets/stylesheet?id=9f5b91894dc2">'
        const ready = vi.fn()
        addStylesheet(document, HREF, ready)

        expect(ready).toHaveBeenCalledTimes(1)
        expect(links(document)).toHaveLength(1)
    })

    it('says nothing any more to one who left', () => {
        const ready = vi.fn()
        const leave = addStylesheet(document, HREF, ready)
        leave()
        for (const event of ['load', 'error']) links(document)[0]?.dispatchEvent(new Event(event))

        expect(ready).not.toHaveBeenCalled()
    })

    it('puts the link first in a shadow root, whatever the page has', () => {
        document.head.innerHTML = `<link rel="stylesheet" href="${HREF}">`
        const root = shadow()
        const ready = vi.fn()
        addStylesheet(root, HREF, ready)
        addStylesheet(root, HREF, ready)

        expect(links(root)).toHaveLength(1)
        expect(root.firstElementChild).toBe(links(root)[0])
        expect(ready).not.toHaveBeenCalled()

        links(root)[0]?.dispatchEvent(new Event('load'))
        expect(ready).toHaveBeenCalledTimes(2)
    })

    it('carries the nonce of the page into a document and a shadow root', () => {
        document.head.innerHTML = '<script nonce="n0nce"></script>'
        const root = shadow()
        addStylesheet(document, HREF, () => undefined)
        addStylesheet(root, HREF, () => undefined)

        for (const link of [...links(document), ...links(root)]) {
            expect(link.nonce).toBe('n0nce')
            expect(link.getAttribute('nonce')).toBe('n0nce')
        }
    })
})
