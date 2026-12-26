import { createElement, useMemo, type ReactNode } from 'react'
import { parseMarkdown, type MarkdownNode } from '../../core'

function draw(node: MarkdownNode): ReactNode {
    return typeof node === 'string' ? node : createElement(node.tag, node.props, ...node.children.map(draw))
}

export function Markdown({ text }: { text: string }) {
    const nodes = useMemo(() => parseMarkdown(text), [text])

    return createElement('div', { className: 'fb-md' }, ...nodes.map(draw))
}
