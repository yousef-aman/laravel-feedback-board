import { addressEnd, BREAK, encoded, joined, labelKey, matchAt, parseInline, TAG, trimmed, unescaped, type ImageSource, type Target } from './inline'

export type MarkdownNode = string | MarkdownElement

/** `props` are named as React names them. */
export interface MarkdownElement {
    tag: string
    props: Readonly<Record<string, string | number | boolean>>
    children: readonly MarkdownNode[]
}

type Kind =
    | { kind: 'root' | 'quote' | 'paragraph' | 'rule' }
    | { kind: 'list'; mark: string; start: number | null }
    | { kind: 'item'; indent: number }
    | { kind: 'heading'; level: number }
    | { kind: 'code'; fence: string; indent: number; language: string }
    | { kind: 'html'; end: RegExp | null }
    | { kind: 'table'; aligns: readonly (string | null)[] }

type Block = Kind & { first: number; last: number; children: Block[]; lines: string[] }

// Longer text is shown plain, as the server does.
const MAX_CHARS = 20_000
const MAX_DEPTH = 20
const MAX_ADDED_CELLS = 10_000

const RULE = /^([*_-])(?:[ \t]*\1){2,}[ \t]*$/
const FENCE = /^(`{3,}(?=[^`]*$)|~{3,})(.*)$/
const FENCE_END = /^(`{3,}|~{3,})[ \t]*$/
const LIST_MARK = /^(?:([*+-])|(\d{1,9})([.)]))(?=[ \t]|$)/
const HTML_BLOCKS: readonly (readonly [start: RegExp, end: RegExp | null])[] = [
    [/^<(?:script|pre|textarea|style)(?:[\t-\r ]|>|$)/i, /<\/(?:script|pre|textarea|style)>/i],
    [/^<!--/, /-->/],
    [/^<\?/, /\?>/],
    [/^<![a-z]/i, />/],
    [/^<!\[CDATA\[/i, /\]\]>/],
    [
        /^<\/?(?:address|article|aside|base|basefont|blockquote|body|caption|center|col|colgroup|dd|details|dialog|dir|div|dl|dt|fieldset|figcaption|figure|footer|form|frame|frameset|h[1-6]|head|header|hr|html|iframe|legend|li|link|main|menu|menuitem|nav|noframes|ol|optgroup|option|p|param|section|source|summary|table|tbody|td|tfoot|th|thead|title|tr|track|ul)(?:[\t-\r ]|\/?>|$)/i,
        null,
    ],
]
const HTML_TAG = new RegExp(String.raw`^${TAG}[\t-\r ]*$`)
const DEFINITION =
    /\[((?:[^\\[\]]|\\[^])+)\]:[ \t]*\n?[ \t]*(<(?:[^<>\n\\]|\\.)*>|[^\t-\r <][^\t-\r ]*)(?:(?:[ \t]+\n?|\n)[ \t]*("(?:[^"\\]|\\[^])*"|'(?:[^'\\]|\\[^])*'|\((?:[^()\\]|\\[^])*\)))?[ \t]*(?:\n|$)/y
const RTL = /^[\u0590-\u08ff\ufb1d-\ufdff\ufe70-\ufefc\u{10800}-\u{10fff}\u{1e800}-\u{1efff}]/u

/** A line read from left to right. A tab reaches the next multiple of four columns and can be used up in parts. */
class Line {
    readonly text: string
    private at = 0
    private column = 0
    private inTab = false

    constructor(text: string) {
        this.text = text
    }

    /** The columns of white space ahead. */
    get indent(): number {
        let column = this.column
        for (let at = this.at; ; at++) {
            if (this.text[at] === ' ') column++
            else if (this.text[at] === '\t') column += 4 - (column % 4)
            else return column - this.column
        }
    }

    /** The rest without the white space in front of it. */
    get ahead(): string {
        return this.text.slice(this.at).replace(/^[ \t]+/, '')
    }

    get blank(): boolean {
        return this.ahead === ''
    }

    /** The rest. What is left of a tab in use is spaces. */
    get rest(): string {
        return this.inTab ? ' '.repeat(4 - (this.column % 4)) + this.text.slice(this.at + 1) : this.text.slice(this.at)
    }

    /** Uses up white space, at most so many columns. */
    skip(columns = Infinity): void {
        while (columns > 0) {
            const char = this.text[this.at]
            const width = char === '\t' ? 4 - (this.column % 4) : char === ' ' ? 1 : 0
            if (width === 0) return
            this.inTab = width > columns
            this.column += Math.min(width, columns)
            if (!this.inTab) this.at++
            columns -= width
        }
    }

    /** Uses up white space and so many characters after it. */
    take(characters: number): void {
        this.skip()
        this.at += characters
        this.column += characters
    }
}

function holds(parent: Block, child: Kind): boolean {
    if (parent.kind === 'list') return child.kind === 'item'

    return (parent.kind === 'root' || parent.kind === 'quote' || parent.kind === 'item') && child.kind !== 'item'
}

/** Whether an open block goes on in a line; `ended` when the line is its closing fence. */
function goesOn(block: Block, line: Line): boolean | 'ended' {
    switch (block.kind) {
        case 'quote':
            if (line.indent > 3 || !line.ahead.startsWith('>')) return false
            line.take(1)
            line.skip(1)

            return true
        case 'list':
            return true
        case 'item':
            if (line.blank) {
                line.skip()

                return block.children.length > 0
            }
            if (line.indent < block.indent) return false
            line.skip(block.indent)

            return true
        case 'code':
            if (block.fence !== '') return line.indent < 4 && FENCE_END.exec(line.ahead)?.[1]?.startsWith(block.fence) ? 'ended' : true
            if (line.indent < 4 && !line.blank) return false
            line.skip(4)

            return true
        case 'html':
            return block.end !== null || !line.blank
        case 'paragraph':
            return !line.blank
        default:
            return false
    }
}

/** The text of a heading without the number signs that may close it. */
function headingText(text: string): string {
    const blank = (at: number) => at < 0 || ' \t'.includes(text.charAt(at))
    let end = text.length
    while (end > 0 && blank(end - 1)) end--
    let marks = end
    while (text[marks - 1] === '#') marks--

    return text.slice(0, blank(marks - 1) ? marks : end)
}

function cells(line: string): string[] {
    const found = [...trimmed(line).replace(/^\|/, '').matchAll(/((?:[^\\|]|\\\|?)*)(?:\||$)/g)].map((match) => (match[1] ?? '').replace(/\\\|/g, '|'))
    if (found[found.length - 1] === '') found.pop()

    return found
}

/** The alignments a table's second line gives its columns; null when it is not such a line. */
function alignments(line: string): (string | null)[] | null {
    if (!/^[|:-]/.test(line) || !line.includes('|')) return null
    const columns = trimmed(line).replace(/^\|/, '').replace(/\|$/, '').split('|').map((column) => /^[ \t]*(:?)-+(:?)[ \t]*$/.exec(column))
    if (columns.includes(null)) return null

    return columns.map((column) => (column?.[1] ? (column[2] ? 'center' : 'left') : column?.[2] ? 'right' : null))
}

function parseBlocks(text: string): { root: Block; references: ReadonlyMap<string, Target> } {
    const references = new Map<string, Target>()
    const root: Block = { kind: 'root', first: 0, last: 0, children: [], lines: [] }
    const open: Block[] = [root]
    let number = 0

    const openAt = (index: number) => open[index] ?? root

    /** Takes the link addresses out of the start of a paragraph and tells whether text is left. */
    function takeReferences(paragraph: Block): boolean {
        const all = paragraph.lines.join('\n')
        let at = 0
        while (all[at] === '[') {
            const match = matchAt(DEFINITION, all, at)
            const [, label = '', address = '', title = ''] = match ?? []
            const key = labelKey(label)
            if (match === null || key === '' || label.length > 999 || (!address.startsWith('<') && addressEnd(address, 0) !== address.length)) break
            if (!references.has(key)) {
                references.set(key, { url: encoded(unescaped(address.startsWith('<') ? address.slice(1, -1) : address)), title: unescaped(title.slice(1, -1)) })
            }
            at += match[0].length
        }
        if (at > 0) paragraph.lines = at < all.length ? all.slice(at).split('\n') : []

        return paragraph.lines.length > 0
    }

    function close(count: number, last: number): void {
        for (; count > 0; count--) {
            const block = open.pop() ?? root
            block.last = last
            if (block.kind === 'paragraph') takeReferences(block)
            if (block.kind === 'list' || block.kind === 'item') block.last = block.children[block.children.length - 1]?.last ?? block.first
            if (block.kind === 'code' && block.fence === '') {
                while (/^[ \t]*$/.test(block.lines[block.lines.length - 1] ?? 'x')) block.lines.pop()
                block.last = block.first + block.lines.length - 1
            }
        }
    }

    function add(kind: Kind, lines: string[] = [], first = number): void {
        while (!holds(openAt(open.length - 1), kind)) close(1, first - 1)
        const block: Block = { ...kind, first, last: first, children: [], lines }
        openAt(open.length - 1).children.push(block)
        open.push(block)
    }

    /** Puts a heading or a table in the place of the paragraph whose text it takes. */
    function replace(paragraph: Block, kept: string[], kind: Kind, lines: string[]): void {
        open.pop()
        openAt(open.length - 1).children.pop()
        if (kept.length > 0) add({ kind: 'paragraph' }, kept, paragraph.first)
        add(kind, lines, paragraph.first)
    }

    /** Whether a line that starts no block is more of the open paragraph, for which it needs no marks of the quote or the list around it, or of the open table. */
    function isMore(line: Line, kept: number): boolean {
        const last = openAt(open.length - 1).kind

        return last === 'paragraph' || (last === 'table' && kept === open.length - 1 && trimmed(line.ahead) !== '|')
    }

    /** Opens what a line starts after the first `kept` open blocks: `line` when that uses up the whole line. */
    function start(line: Line, kept: number): 'block' | 'line' | null {
        const { ahead, indent } = line
        const inside = openAt(kept - 1)
        const paragraph = inside.kind === 'paragraph' ? inside : null
        const begin = (kind: Kind, lines?: string[]) => {
            close(open.length - kept, number - 1)
            add(kind, lines)
        }

        if (indent < 4) {
            if (ahead.startsWith('>')) {
                line.take(1)
                line.skip(1)
                begin({ kind: 'quote' })

                return 'block'
            }

            const level = /^#{1,6}(?=[ \t]|$)/.exec(ahead)?.[0].length
            if (level !== undefined) {
                begin({ kind: 'heading', level }, [headingText(ahead.slice(level))])

                return 'line'
            }
            if (paragraph !== null && /^(?:=+|-+)[ \t]*$/.test(ahead) && takeReferences(paragraph)) {
                replace(paragraph, [], { kind: 'heading', level: ahead.startsWith('=') ? 1 : 2 }, paragraph.lines)

                return 'line'
            }

            const [, fence, info = ''] = FENCE.exec(ahead) ?? []
            if (fence !== undefined) {
                begin({ kind: 'code', fence, indent, language: unescaped(trimmed(info)).split(/[\t-\r ]/)[0] ?? '' })

                return 'line'
            }

            const html = HTML_BLOCKS.find(([opens]) => opens.test(ahead))
            if (html !== undefined || (!isMore(line, kept) && HTML_TAG.test(ahead))) {
                begin({ kind: 'html', end: html?.[1] ?? null })

                return 'block'
            }

            if (RULE.test(ahead)) {
                begin({ kind: 'rule' })

                return 'line'
            }

            const [mark = '', bullet, digits, delimiter] = LIST_MARK.exec(ahead) ?? []
            const empty = /^[ \t]*$/.test(ahead.slice(mark.length))
            // Inside a paragraph only a list that starts with 1 and has text.
            if (mark !== '' && (paragraph === null || (!empty && Number(digits ?? 1) === 1))) {
                line.take(mark.length)
                const padding = empty || line.indent > 4 ? 1 : line.indent
                line.skip(padding)
                close(open.length - kept, number - 1)
                const kind = bullet ?? delimiter ?? ''
                const list = openAt(open.length - 1)
                if (list.kind !== 'list' || list.mark !== kind) add({ kind: 'list', mark: kind, start: digits === undefined ? null : Number(digits) })
                add({ kind: 'item', indent: indent + mark.length + padding })

                return 'block'
            }

            const aligns = paragraph === null ? null : alignments(ahead)
            const header = paragraph?.lines[paragraph.lines.length - 1] ?? ''
            if (paragraph !== null && aligns !== null && cells(header).length === aligns.length && takeReferences(paragraph)) {
                replace(paragraph, paragraph.lines.slice(0, -1), { kind: 'table', aligns }, [header])

                return 'line'
            }

            return null
        }
        if (openAt(open.length - 1).kind === 'paragraph') return null

        line.skip(4)
        begin({ kind: 'code', fence: '', indent: 0, language: '' })

        return 'block'
    }

    function read(line: Line): void {
        let kept = 1
        for (; kept < open.length; kept++) {
            const goes = goesOn(openAt(kept), line)
            if (goes === 'ended') return close(open.length - kept, number)
            if (!goes) break
        }

        let started = false
        while (!line.blank && kept <= MAX_DEPTH && !['code', 'html'].includes(openAt(kept - 1).kind)) {
            const found = start(line, kept)
            if (found === 'line') return
            if (found === null) break
            started = true
            kept = open.length
        }

        if (!started && !line.blank && isMore(line, kept)) {
            openAt(open.length - 1).lines.push(line.ahead)

            return
        }

        close(open.length - kept, number - 1)
        const block = openAt(kept - 1)
        if (block.kind === 'code') {
            line.skip(block.indent)
            block.lines.push(line.rest)
        } else if (block.kind === 'html') {
            block.lines.push(line.rest)
            if (block.end?.test(line.rest)) close(1, number)
        } else if (!line.blank) {
            add({ kind: 'paragraph' }, [line.ahead])
        }
    }

    const lines = text.split(/\r\n|\n|\r/)
    if (lines[lines.length - 1] === '') lines.pop()
    for (const line of lines) {
        number++
        read(new Line(line))
    }
    close(open.length, number)

    return { root, references }
}

type Inline = (source: string, inItem?: boolean) => MarkdownNode[]

/** The direction of the first letter in some nodes; null when they have none. */
function direction(nodes: readonly MarkdownNode[]): 'rtl' | 'ltr' | null {
    for (const node of nodes) {
        const letter = typeof node === 'string' ? /\p{L}/u.exec(node)?.[0] : undefined
        const found = typeof node === 'string' ? (letter === undefined ? null : RTL.test(letter) ? 'rtl' : 'ltr') : direction(node.children)
        if (found !== null) return found
    }

    return null
}

function drawTable(block: Block & { kind: 'table' }, inline: Inline): MarkdownElement {
    const row = (texts: readonly string[], tag: 'th' | 'td'): MarkdownElement => ({
        tag: 'tr',
        props: {},
        children: block.aligns.map((align, index) => ({
            tag,
            props: { dir: 'auto', ...(align === null ? {} : { align }) },
            children: inline(texts[index] ?? ''),
        })),
    })

    const [head = '', ...lines] = block.lines
    const rows: MarkdownElement[] = []
    let added = 0
    for (const line of lines) {
        const texts = cells(line)
        added += Math.max(0, block.aligns.length - texts.length)
        if (added > MAX_ADDED_CELLS) break
        rows.push(row(texts, 'td'))
    }
    const children: MarkdownElement[] = [{ tag: 'thead', props: {}, children: [row(cells(head), 'th')] }]
    if (rows.length > 0) children.push({ tag: 'tbody', props: {}, children: rows })
    const dir = direction(children)

    return { tag: 'table', props: dir === null ? {} : { dir }, children }
}

/** A list is tight, so its paragraphs are drawn as plain text, when no blank line parts its items or what is in them. */
function isTight(list: Block): boolean {
    const together = (blocks: readonly Block[]) => blocks.every((block, index) => index === 0 || blocks[index - 1]?.last === block.first - 1)

    return together(list.children) && list.children.every((item) => together(item.children))
}

/** Each block takes its direction from its own text; a paragraph in an item or a quote leaves that to it. */
function draw(block: Block, inline: Inline, parent: Block | null = null, tight = false): MarkdownNode[] {
    const text = () => inline(block.lines.join('\n'), block.kind === 'paragraph' && parent?.kind === 'item')
    const inside = (loose = true) =>
        joined(
            block.children.flatMap((child, index) => {
                const nodes = draw(child, inline, block, !loose)

                return index > 0 && (child.kind === 'html' || (child.kind === 'paragraph' && !loose)) ? ['\n', ...nodes] : nodes
            }),
        )

    switch (block.kind) {
        case 'root':
            return inside()
        case 'quote':
            return [{ tag: 'blockquote', props: { dir: 'auto' }, children: inside() }]
        case 'list': {
            const start: MarkdownElement['props'] = block.start === null || block.start === 1 ? {} : { start: block.start }

            return [{ tag: block.start === null ? 'ul' : 'ol', props: start, children: inside(!isTight(block)) }]
        }
        case 'item': {
            const children = inside(!tight)
            const first = children[0]
            const lead = typeof first === 'object' && first.tag === 'p' ? first.children[0] : first
            const task = typeof lead === 'object' && lead.tag === 'input'

            return [{ tag: 'li', props: { dir: 'auto', ...(task ? { className: 'fb-md__task' } : {}) }, children }]
        }
        case 'paragraph': {
            if (block.lines.length === 0) return []
            if (tight) return text()

            return [{ tag: 'p', props: parent?.kind === 'root' ? { dir: 'auto' } : {}, children: text() }]
        }
        case 'heading':
            return [{ tag: `h${block.level}`, props: { dir: 'auto' }, children: text() }]
        case 'code': {
            const language = block.language === '' || block.language.startsWith('language-') ? block.language : `language-${block.language}`
            const children = block.lines.map((line) => `${line}\n`).join('')

            return [{ tag: 'pre', props: { dir: 'ltr' }, children: [{ tag: 'code', props: language === '' ? {} : { className: language }, children: [children] }] }]
        }
        case 'html':
            return [block.lines.join('\n')]
        case 'table':
            return [drawTable(block, inline)]
        case 'rule':
            return [{ tag: 'hr', props: {}, children: [] }]
    }
}

/**
 * Reads Markdown by the same rules as the server: raw HTML is text, only http, https and mailto links
 * stay links, an image that `imageSource` does not know is its alternative text.
 */
export function parseMarkdown(markdown: string, imageSource: ImageSource = () => null): MarkdownNode[] {
    const text = markdown.replace(/[\ud800-\udfff]/gu, '\ufffd')
    if (text.length > 2 * MAX_CHARS || (text.length > MAX_CHARS && [...text].length > MAX_CHARS)) {
        const lines = text.split(/\r\n|\n|\r/)

        return [{ tag: 'p', props: { dir: 'auto' }, children: lines.flatMap((line, index) => (index === 0 ? [line] : [BREAK, line])) }]
    }

    const { root, references } = parseBlocks(text.replace(/^\ufeff/, '').replace(/\0/g, '\ufffd'))

    return draw(root, (source, inItem) => parseInline(source, references, imageSource, inItem))
}
