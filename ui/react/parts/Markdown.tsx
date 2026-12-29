import { createElement, useMemo, type MouseEvent, type ReactNode } from 'react'
import { imageKey, imageUrls, parseMarkdown, type Attachment, type MarkdownNode } from '../../core'
import { useLightbox } from './Lightbox'

const NONE: readonly Attachment[] = []

function draw(node: MarkdownNode): ReactNode {
    return typeof node === 'string' ? node : createElement(node.tag, node.props, ...node.children.map(draw))
}

export function Markdown({ text, files = NONE }: { text: string; files?: readonly Attachment[] }) {
    const enlarge = useLightbox()
    const nodes = useMemo(() => {
        const urls = imageUrls(files)

        return parseMarkdown(text, (address) => urls.get(imageKey(address) ?? '') ?? null)
    }, [text, files])

    function pressed(event: MouseEvent): void {
        const link = (event.target as Element).closest<HTMLAnchorElement>('.fb-md__zoom')
        // Such a click asks for a new tab or window.
        if (link === null || enlarge === null || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return
        event.preventDefault()
        enlarge({ name: link.querySelector('img')?.alt ?? '', url: link.href }, link)
    }

    return createElement('div', { className: 'fb-md', onClick: pressed }, ...nodes.map(draw))
}
