import type { Mark, Node } from 'prosemirror-model'
import { escapeInline, escapeLine } from '../core/escape'
import { bareAddress, encoded, SPACE } from '../core/inline'
import { standsAlone } from './links'
import { schema } from './schema'

const { nodes, marks } = schema

/** A stretch of letters or of spaces; `line` is a line break. */
interface Piece {
    text: string
    marks: readonly Mark[]
    space: boolean
    line: boolean
}

type Token = { kind: 'text' | 'raw'; text: string } | { kind: 'open' | 'close'; mark: 'strong' | 'em' | 'strike'; pair: number }

const ORDER = [marks.link, marks.strong, marks.em, marks.strike, marks.code]
// Older readers do not count a symbol such as an emoji as punctuation, newer ones do.
const SURELY_PUNCTUATION = /[\p{P}$+<=>^`|~]/u
const PUNCTUATION = /[\p{P}\p{S}]/u
const MAIL_AT_START = /^[a-z0-9.\-_+]+@[a-z0-9-]+\.[a-z0-9\-.]*[a-z0-9](?!_)/i
const MAIL_AT_END = /(?<![\\<a-z0-9.\-_+])[a-z0-9.\-_+]+@[a-z0-9-]+\.[a-z0-9\-.]*[a-z0-9]$/i

/** The lines of a paragraph, in groups between blank ones: a blank line would end the paragraph. */
function pieces(block: Node): Piece[][] {
    const groups: Piece[][] = [[]]
    let last: readonly Mark[] = []
    block.forEach((node) => {
        const group = groups[groups.length - 1] as Piece[]
        if (node.type === nodes.hard_break) {
            if (group.some(({ space }) => !space) && lineIsBlank(group)) groups.push([])
            else group.push({ text: '\n', marks: last, space: true, line: true })
            return
        }
        for (const [text] of (node.text ?? '').matchAll(/[\p{Z}\t\n\v\f\r]+|[^\p{Z}\t\n\v\f\r]+/gu)) {
            const space = SPACE.test(text)
            group.push({ text: space ? text.replace(/[\n\v\f\r]/g, ' ') : text, marks: node.marks, space, line: false })
        }
        last = node.marks
    })

    return groups.map((group) => trimmed(group)).filter((group) => group.length > 0)
}

function lineIsBlank(group: readonly Piece[]): boolean {
    for (let index = group.length - 1; index >= 0; index--) {
        const piece = group[index] as Piece
        if (!piece.space) return false
        if (piece.line) return true
    }

    return true
}

/** Without the empty lines around it; how far its first line stands in stays. */
function trimmed(group: readonly Piece[]): Piece[] {
    let start = group.findIndex(({ space }) => !space)
    if (start === -1) return []
    while (start > 0 && group[start - 1]?.line === false) start--
    let end = group.length
    while (group[end - 1]?.space) end--

    return group.slice(start, end)
}

/**
 * Spaces at the start of a line show nothing in Markdown, except those that do not break. One alone is a slip.
 * The last is a common one, since readers look for an address only after that.
 */
function indent(spaces: string): string {
    return spaces.length < 2 ? '' : `${'\u00a0'.repeat(spaces.length - 1)} `
}

function sameMark(piece: Piece | undefined, mark: Mark): boolean {
    return piece !== undefined && piece.marks.some((one) => one.eq(mark))
}

function codeSpan(text: string): string {
    const longest = Math.max(0, ...[...text.matchAll(/`+/g)].map(([run]) => run.length))
    const fence = '`'.repeat(longest + 1)
    const pad = text.startsWith('`') || text.endsWith('`') ? ' ' : ''

    return `${fence}${pad}${text}${pad}${fence}`
}

function linkEnd({ attrs }: Mark): string {
    const plain = (text: string) => text.replace(/[()"\\]/g, '\\$&').replace(/&(?=[#a-z0-9]+;)/gi, '&amp;')
    const title = String(attrs['title'])

    return `](${plain(encoded(String(attrs['href'])))}${title === '' ? '' : ` "${plain(title)}"`})`
}

class Line {
    readonly tokens: Token[] = []
    #pairs = 0

    /** Marks stand inside each other in one order, so no two of them ever cross. */
    add(group: readonly Piece[], rank = 0): void {
        const type = ORDER[rank]
        if (type === undefined) {
            for (const piece of group) this.tokens.push({ kind: piece.line ? 'raw' : 'text', text: piece.text })
            return
        }

        let at = 0
        while (at < group.length) {
            const mark = type.isInSet((group[at] as Piece).marks)
            let end = at + 1
            if (mark === undefined || (group[at] as Piece).space) {
                while (end < group.length && ((group[end] as Piece).space || type.isInSet((group[end] as Piece).marks) === undefined)) end++
                this.add(group.slice(at, end), rank + 1)
            } else {
                while (end < group.length && sameMark(group[end], mark) && !(type === marks.code && group[end]?.line)) end++
                while (group[end - 1]?.space) end--
                this.wrap(mark, group.slice(at, end), rank)
            }
            at = end
        }
    }

    wrap(mark: Mark, group: readonly Piece[], rank: number): void {
        if (mark.type === marks.code) {
            this.tokens.push({ kind: 'raw', text: codeSpan(group.map(({ text }) => text).join('')) })
        } else if (mark.type === marks.link) {
            this.tokens.push({ kind: 'raw', text: '[' })
            this.add(group, rank + 1)
            this.tokens.push({ kind: 'raw', text: linkEnd(mark) })
        } else {
            const name = mark.type.name as 'strong' | 'em' | 'strike'
            const pair = this.#pairs++
            this.tokens.push({ kind: 'open', mark: name, pair })
            this.add(group, rank + 1)
            this.tokens.push({ kind: 'close', mark: name, pair })
        }
    }

    /** Neighbouring texts in one, so that an address or a word is seen whole. */
    #joined(): Token[] {
        const out: Token[] = []
        for (const token of this.tokens) {
            const last = out[out.length - 1]
            if (token.kind === 'text' && last?.kind === 'text') out[out.length - 1] = { kind: 'text', text: last.text + token.text }
            else out.push(token)
        }

        return out
    }

    toString(): string {
        const tokens = this.#joined()
        const strong = (token: Token | undefined) => token !== undefined && 'mark' in token && token.mark === 'strong'
        // An asterisk beside those of strong text would be read as one of them.
        const underscored = new Set(tokens.flatMap((token, at) => ('mark' in token && token.mark === 'em' && (strong(tokens[at - 1]) || strong(tokens[at + 1])) ? [token.pair] : [])))
        const sign = (token: Token) => (!('mark' in token) ? token.text : token.mark === 'strong' ? '**' : token.mark === 'strike' ? '~~' : underscored.has(token.pair) ? '_' : '*')

        let out = ''
        let label = false
        let encodeNext = false
        const firstOf = (token: Token | undefined) => /^[^]/u.exec(token === undefined ? '' : sign(token))?.[0] ?? '\n'
        for (const [at, token] of tokens.entries()) {
            const next = tokens[at + 1]
            const after = token.kind === 'open' && next?.kind === 'text' ? firstOf({ kind: 'raw', text: escapeInline(next.text, { before: sign(token), after: firstOf(tokens[at + 2]) }) }) : firstOf(next)
            if (token.kind === 'raw') {
                if (token.text === '[') label = true
                else if (token.text.startsWith('](')) label = false
                out += token.text
            } else if (token.kind === 'text') {
                const address = encodeNext ? (bareAddress(token.text.replace(/^www/i, ''), 0) ?? MAIL_AT_START.exec(token.text)?.[0]) : undefined
                const first = address ?? (encodeNext ? (/^[^]/u.exec(token.text)?.[0] ?? '') : '')
                const text = token.text.slice(first.length)
                const start = first === '' ? '' : address === undefined ? entity(first) : `<${address}>`
                out += start + escapeInline(text, { before: start || out, after, label })
                encodeNext = false
            } else {
                const before = /[^]$/u.exec(out)?.[0] ?? '\n'
                const [outside, inside] = token.kind === 'open' ? [before, after] : [after, before]
                // Between a letter and a punctuation mark, and for "_" beside any letter, the signs would not be read as signs.
                const letter = !SPACE.test(outside) && !SURELY_PUNCTUATION.test(outside)
                if (letter && (PUNCTUATION.test(inside) || sign(token) === '_')) {
                    const mail = token.kind === 'open' ? MAIL_AT_END.exec(out)?.[0] : undefined
                    if (mail !== undefined) out = `${out.slice(0, -mail.length)}<${mail}>`
                    else if (token.kind === 'open') out = beforeEntity(out.slice(0, -before.length)) + entity(before)
                    else encodeNext = next?.kind === 'text'
                }
                out += sign(token)
            }
        }

        return out
    }
}

function entity(char: string): string {
    return `&#${String(char.codePointAt(0))};`
}

/** A backslash that stood before a letter would take the "&" for itself. */
function beforeEntity(text: string): string {
    const slashes = /\\*$/.exec(text)?.[0].length ?? 0

    return slashes % 2 === 0 ? text : `${text}\\`
}

/** The pieces as they are written: common spaces at the start of a line, and no link where readers make one. */
function plainer(group: readonly Piece[]): Piece[] {
    let atStart = true

    return group.map((piece, at) => {
        const leads = atStart && piece.space && !piece.line
        atStart = piece.line || leads
        if (leads) return { ...piece, text: piece.text.replace(/\t/g, '    ').replace(/\p{Z}/gu, ' ') }

        return standsAlone(group, at) ? { ...piece, marks: piece.marks.filter(({ type }) => type !== marks.link) } : piece
    })
}

function inline(group: readonly Piece[]): string {
    const line = new Line()
    line.add(plainer(group))

    return line
        .toString()
        .split('\n')
        .map((one) => {
            const [, spaces = '', text = ''] = /^( *)([^]*?)[\p{Z}\t]*$/u.exec(one) ?? []

            return spaces.length < 2 ? escapeLine(text) : indent(spaces) + text
        })
        .join('\n')
}

function indented(text: string, prefix: string): string {
    return text.replace(/\n(?=[^\n])/g, `\n${prefix}`)
}

function list(node: Node, mark: (index: number) => string): string {
    const items: string[] = []
    node.forEach((item, _, index) => {
        const sign = mark(index)
        items.push(`${sign} ${indented(blocks(item, true), ' '.repeat(sign.length + 1))}`.trimEnd())
    })

    return items.join(items.some((item) => /\n\n/.test(item)) ? '\n\n' : '\n')
}

/** Whether a list may follow a line at once: a blank line would set all its items apart. */
function follows(block: Node | null | undefined): boolean {
    const first = block?.firstChild?.firstChild

    return first?.type === nodes.paragraph && pieces(first).length > 0 && (block?.type === nodes.bullet_list || (block?.type === nodes.ordered_list && block.attrs['start'] === 1))
}

function blocks(parent: Node, inItem = false): string {
    let out = ''
    let lastList: { type: Node['type']; other: boolean } | null = null
    let previous: Node | null = null
    parent.forEach((node) => {
        const isList = node.type === nodes.bullet_list || node.type === nodes.ordered_list
        // Two lists in a row would be read as one, unless their signs differ.
        const other: boolean = isList && lastList?.type === node.type && !lastList.other
        const text = write(node, other)
        if (text === '') return

        const close = inItem && previous?.type === nodes.paragraph && previous === parent.firstChild && follows(node)
        out += out === '' ? text : `${close ? '\n' : '\n\n'}${text}`
        lastList = isList ? { type: node.type, other } : null
        previous = node
    })

    return out
}

function write(node: Node, other: boolean): string {
    switch (node.type) {
        case nodes.paragraph:
            return pieces(node).map(inline).join('\n\n')
        case nodes.heading: {
            const text = pieces(node).map((group) => inline(group).trim()).join(' ')

            return text === '' ? '' : `${'#'.repeat(node.attrs['level'] as number)} ${text.replace(/(^|\s)(#+)$/, '$1\\$2')}`
        }
        case nodes.bullet_list:
            return list(node, () => (other ? '*' : '-'))
        case nodes.ordered_list:
            return list(node, (index) => `${String((node.attrs['start'] as number) + index)}${other ? ')' : '.'}`)
        case nodes.blockquote: {
            const text = blocks(node)

            return text === '' ? '' : `> ${text.replace(/\n(\n?)/g, (_, blank: string) => (blank === '' ? '\n> ' : '\n>\n> '))}`
        }
        case nodes.code_block: {
            const code = node.textContent
            const fence = '`'.repeat(Math.max(3, ...[...code.matchAll(/`+/g)].map(([run]) => run.length + 1)))

            return `${fence}${String(node.attrs['language'])}\n${code === '' ? '' : `${code}\n`}${fence}`
        }
        case nodes.horizontal_rule:
            return '___'
        case nodes.image:
            return `![${escapeInline(String(node.attrs['name']).replace(/\s+/g, ' ').trim(), { label: true })}](image:${String(node.attrs['key'])})`
        default:
            return ''
    }
}

/** The text of the editor as Markdown. */
export function toMarkdown(doc: Node): string {
    return blocks(doc)
}
