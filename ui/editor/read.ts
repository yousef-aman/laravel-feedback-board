import { Fragment } from 'prosemirror-model'
import type { Mark, Node } from 'prosemirror-model'
import { imageKey } from '../core/images'
import { parseMarkdown } from '../core/markdown'
import type { MarkdownElement, MarkdownNode } from '../core/markdown'
import { standsAlone } from './links'
import { schema } from './schema'

const { nodes, marks } = schema
const MARKS = { strong: marks.strong, em: marks.em, del: marks.strike, code: marks.code } as const

/** Thrown for a text that would lose something here, such as a table. */
class Unreadable extends Error {}

function isBlock(node: MarkdownNode): node is MarkdownElement {
    return typeof node === 'object' && /^(p|h[1-6]|ul|ol|blockquote|pre|hr|table)$/.test(node.tag)
}

function textOf(nodes: readonly MarkdownNode[]): string {
    return nodes.map((node) => (typeof node === 'string' ? node : textOf(node.children))).join('')
}

/** The content of a line. An address that readers make a link of by themselves is plain text here, so that changing it changes the link. */
function inline(content: readonly MarkdownNode[]): Node[] {
    const out: Node[] = []
    collect(content, [], out)
    const line = out.map((node) => ({ text: node.text ?? '\n', marks: node.marks }))

    return out.map((node, at) => (standsAlone(line, at) ? node.mark(node.marks.filter(({ type }) => type !== marks.link)) : node))
}

function collect(content: readonly MarkdownNode[], active: readonly Mark[], out: Node[]): void {
    for (const node of content) {
        if (typeof node === 'string') {
            const text = node.replace(/\n/g, ' ')
            if (text !== '') out.push(schema.text(text, active))
        } else if (node.tag === 'br') {
            out.push(nodes.hard_break.create())
        } else if (node.tag === 'a' && node.props['className'] === undefined) {
            const { href, title = '' } = node.props
            const link = marks.link.create({ href, title })
            collect(node.children, [...active, link], out)
        } else if (node.tag in MARKS) {
            collect(node.children, [...active, MARKS[node.tag as keyof typeof MARKS].create()], out)
        } else {
            throw new Unreadable(node.tag)
        }
    }
}

/** A line of a text, and the images in it, which stand between the lines here. */
function paragraphs(content: readonly MarkdownNode[]): Node[] {
    const out: Node[] = []
    let line: MarkdownNode[] = []
    const finish = () => {
        const into = inline(line)
        while (into[0]?.type === nodes.hard_break) into.shift()
        while (into[into.length - 1]?.type === nodes.hard_break) into.pop()
        if (into.some((node) => !node.isText || node.text?.trim() !== '')) out.push(nodes.paragraph.create(null, into))
        line = []
    }
    for (const node of content) {
        const picture = typeof node === 'object' && node.props['className'] === 'fb-md__zoom' ? node.children[0] : undefined
        if (typeof picture !== 'object') {
            line.push(node)
            continue
        }
        finish()
        out.push(nodes.image.create({ key: imageKey(String(picture.props['src'])), name: picture.props['alt'] }))
    }
    finish()

    return out
}

function block(node: MarkdownElement): Node[] {
    const { tag, children, props } = node
    if (tag === 'p') return paragraphs(children)
    if (tag === 'hr') return [nodes.horizontal_rule.create()]
    if (tag === 'blockquote') return [nodes.blockquote.create(null, filled(blocks(children)))]
    if (tag === 'ul') return [nodes.bullet_list.create(null, children.map(item))]
    if (tag === 'ol') return [nodes.ordered_list.create({ start: props['start'] ?? 1 }, children.map(item))]
    if (tag === 'pre') {
        const code = children[0] as MarkdownElement
        const text = textOf(code.children).replace(/\n$/, '')

        return [nodes.code_block.create({ language: String(code.props['className'] ?? '').replace(/^language-/, '') }, text === '' ? null : schema.text(text))]
    }
    if (/^h[1-6]$/.test(tag)) {
        return [nodes.heading.create({ level: Number(tag[1]) }, inline(children).map((child) => (child.isText ? child : schema.text(' '))))]
    }
    throw new Unreadable(tag)
}

function filled(content: Node[]): Node[] {
    return content.length === 0 ? [nodes.paragraph.create()] : content
}

function item(node: MarkdownNode): Node {
    if (typeof node === 'string' || node.props['className'] !== undefined) throw new Unreadable('task')
    const content = blocks(node.children)

    return nodes.list_item.create(null, content[0]?.type === nodes.paragraph ? content : [nodes.paragraph.create(), ...content])
}

/** Blocks, and the lines of a tight list between them. */
function blocks(content: readonly MarkdownNode[]): Node[] {
    const out: Node[] = []
    let line: MarkdownNode[] = []
    const finish = () => {
        out.push(...paragraphs(line))
        line = []
    }
    for (const node of content) {
        if (isBlock(node)) {
            finish()
            out.push(...block(node))
        } else {
            line.push(node)
        }
    }
    finish()

    return out
}

/** A plain text: a blank line parts its paragraphs, and its lines stay. */
export function fromPlain(text: string): Node {
    const parts = text.replace(/\r\n?/g, '\n').split(/\n(?:[ \t]*\n)+/).filter((part) => part.trim() !== '')

    return nodes.doc.create(
        null,
        filled(
            parts.map((part) => {
                const lines = part.replace(/^\n+|\s*\n\s*$/g, '').split('\n')
                const line = (one: string) => (one === '' ? [] : [schema.text(one)])

                return nodes.paragraph.create(null, Fragment.from(lines.flatMap((one, index) => (index === 0 ? line(one) : [nodes.hard_break.create(), ...line(one)]))))
            }),
        ),
    )
}

/** A Markdown text, or null when it holds something that could not be written back: a table, a task, or a foreign image. */
export function fromMarkdown(text: string): Node | null {
    let foreign = false
    try {
        const doc = nodes.doc.create(
            null,
            filled(
                blocks(
                    parseMarkdown(text, (address) => {
                        if (imageKey(address) === null) foreign = true

                        return address
                    }),
                ),
            ),
        )
        if (foreign) return null
        doc.check()

        return doc
    } catch (error) {
        if (error instanceof Unreadable || error instanceof RangeError) return null
        throw error
    }
}
