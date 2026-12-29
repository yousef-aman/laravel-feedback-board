import type { MarkdownElement, MarkdownNode } from './markdown'

export interface Target {
    url: string
    title: string
}

/** A run of `*`, `_` or `~` that may open or close a piece of formatted text. */
interface Run {
    char: string
    length: number
    opens: boolean
    closes: boolean
}

interface Opener {
    char: string
    length: number
    left: number
    closes: boolean
    at: number
    order: number
}

interface Bracket {
    item: number
    from: number
    image: boolean
    active: boolean
}

type Item = MarkdownNode | Run

export const BREAK: MarkdownElement = { tag: 'br', props: {}, children: [] }

const MAX_DEPTH = 100
const SPACES = ' \t\n\r\0\v'
export const SPACE = /[\p{Z}\t\n\v\f\r]/u
const PUNCTUATION = /[\p{P}\p{S}]/u
const ESCAPABLE = /[!-/:-@[-`{-~]/
const ESCAPED = /\\([!-/:-@[-`{-~])/g
const ENTITY = /&(?:#x[a-f0-9]{1,6}|#[0-9]{1,7}|[a-z][a-z0-9]{1,31});/gi
const ENTITY_HERE = new RegExp(ENTITY.source, 'iy')
const SPECIAL = /[\\`*_~[\]!<&\n]|https?:\/\/|ftp:\/\/|www\./gi

const ATTRIBUTE = String.raw`[\t-\r ]+[A-Za-z_:][A-Za-z0-9:._-]*(?:[\t-\r ]*=[\t-\r ]*(?:[^"'=<>\x60\0-\x20]+|'[^']*'|"[^"]*"))?`
export const TAG = String.raw`(?:<[A-Za-z][A-Za-z0-9-]*(?:${ATTRIBUTE})*[\t-\r ]*/?>|</[A-Za-z][A-Za-z0-9-]*[\t-\r ]*>)`
const TAG_HERE = new RegExp(TAG, 'y')
const DECLARATION_HERE = /<![a-z]/iy
const TICKS_HERE = /`+/y

const ADDRESS_IN_BRACKETS = /<([a-z][a-z0-9.+-]{1,31}:[^<>\0-\x20]*)>/iy
const MAIL_IN_BRACKETS = /<([a-z0-9.!#$%&'*+/=?^_`{|}~-]+@[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*)>/iy
const MAIL_NAME = /[a-z0-9.\-_+]/i
const MAIL_DOMAIN = /[a-z0-9\-_]+\.[a-z0-9\-_.]+/iy
const PATH = String.raw`[\p{L}\p{N}._~!$&'()*+,;=:@-]|%[0-9a-f]{2}`
const BARE_ADDRESS = new RegExp(
    String.raw`(?:(?:https?|ftp)://(?:[\p{L}\p{N}_.%-]+(?::[\p{L}\p{N}_.%-]+)?@)?|www\.)` +
        String.raw`(?:(?:[\p{L}\p{N}\p{S}\p{M}_-]+\.)+(?:xn--[a-z0-9-]+|[\p{L}\p{N}\p{M}]+)|[a-z0-9_-]+)\.?(?::[0-9]+)?` +
        String.raw`(?:/(?:${PATH})*)*(?:\?(?:${PATH}|[/?[\]])*)?(?:#(?:${PATH}|[/?])*)?`,
    'iuy',
)

const GAP = / *(?:\n *)?/y
const ANGLED = /<(?:[^<>\n\\\0]|\\.)*>/y
const TITLE = /"(?:[^"\\\0]|\\[^])*"|'(?:[^'\\\0]|\\[^])*'|\((?:[^()\\\0]|\\[^])*\)/y
const LABEL = /\[((?:[^\\[\]]|\\.){1,999})\]/y

// The common names only: all 2231 of HTML would weigh more than the rest of this file.
const ENTITIES = new Map(
    Object.entries({
        amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: '\u00a0', copy: '©', reg: '®', trade: '™', hellip: '…', mdash: '—', ndash: '–',
        lsquo: '‘', rsquo: '’', ldquo: '“', rdquo: '”', laquo: '«', raquo: '»', bull: '•', middot: '·', times: '×', divide: '÷', plusmn: '±',
        deg: '°', larr: '←', uarr: '↑', rarr: '→', darr: '↓', harr: '↔', check: '✓', cross: '✗', le: '≤', ge: '≥', ne: '≠', infin: '∞',
        euro: '€', pound: '£', yen: '¥', cent: '¢', sect: '§', para: '¶',
    }),
)

/** Runs an expression from one place on: a sticky one has to match right there. */
export function matchAt(expression: RegExp, text: string, at: number): RegExpExecArray | null {
    expression.lastIndex = at

    return expression.exec(text)
}

export function trimmed(text: string): string {
    let start = 0
    let end = text.length
    while (start < end && SPACES.includes(text.charAt(start))) start++
    while (end > start && SPACES.includes(text.charAt(end - 1))) end--

    return text.slice(start, end)
}

function withoutSpacesAtEnd(text: string): string {
    let end = text.length
    while (text[end - 1] === ' ') end--

    return text.slice(0, end)
}

function decoded(entity: string): string {
    const name = entity.slice(1, -1)
    if (!name.startsWith('#')) return ENTITIES.get(name) ?? entity

    const code = /^#x/i.test(name) ? parseInt(name.slice(2), 16) : parseInt(name.slice(1), 10)

    return code === 0 || code > 0x10ffff || (code >= 0xd800 && code <= 0xdfff) ? '\ufffd' : String.fromCodePoint(code)
}

export function unescaped(text: string): string {
    return text.replace(ESCAPED, '$1').replace(ENTITY, decoded)
}

export function encoded(url: string): string {
    return url.replace(/%(?![0-9a-f]{2})|[^a-z0-9!#$%&'()*+,\-./:;=?@_~]/giu, (char) => encodeURIComponent(char))
}

/** Labels of references are compared without case and with single spaces. */
export function labelKey(label: string): string {
    return trimmed(label).replace(/[ \t\r\n]+/g, ' ').toLowerCase().toUpperCase()
}

/** An http(s) address that names a site, or a mailto one; a relative one would point into the host app. */
function allowed(url: string): boolean {
    if (/^mailto:/i.test(url)) return true
    if (!/^https?:\/\/[^/?#\s]/i.test(url)) return false
    try {
        return new URL(url).hostname !== ''
    } catch {
        return false
    }
}

const depths = new WeakMap<MarkdownElement, number>()

function depthOf(nodes: readonly MarkdownNode[]): number {
    return nodes.reduce((deepest, node) => (typeof node === 'string' ? deepest : Math.max(deepest, depths.get(node) ?? 0)), 0)
}

/** The same nodes with neighbouring texts in one. */
export function joined(nodes: readonly MarkdownNode[]): MarkdownNode[] {
    const out: MarkdownNode[] = []
    for (const node of nodes) {
        const last = out[out.length - 1]
        if (typeof node === 'string' && typeof last === 'string') out[out.length - 1] = last + node
        else out.push(node)
    }

    return out
}

/** The element, or only its content when it would nest too deep for a browser to draw. */
function wrapped(tag: string, props: MarkdownElement['props'], children: readonly MarkdownNode[]): readonly MarkdownNode[] {
    const depth = depthOf(children) + 1
    if (depth > MAX_DEPTH) return children

    const element: MarkdownElement = { tag, props, children: joined(children) }
    depths.set(element, depth)

    return [element]
}

function withoutLinks(nodes: readonly MarkdownNode[]): MarkdownNode[] {
    return nodes.flatMap((node) => {
        if (typeof node === 'string') return [node]
        const children = withoutLinks(node.children)

        return node.tag === 'a' ? children : wrapped(node.tag, node.props, children)
    })
}

/** What an image shows where it cannot be drawn. */
function altOf(nodes: readonly MarkdownNode[]): string {
    return nodes.map((node) => (typeof node === 'string' ? node : node.tag === 'br' ? '\n' : node.tag === 'img' ? String(node.props['alt']) : altOf(node.children))).join('')
}

/** An image with a link to itself: inside another link, only the image is left. */
function image(url: string, alt: string): readonly MarkdownNode[] {
    const picture = wrapped('img', { className: 'fb-md__image', loading: 'lazy', src: url, alt }, [])

    return wrapped('a', { className: 'fb-md__zoom', rel: 'nofollow noopener noreferrer', target: '_blank', href: url }, picture)
}

function link({ url, title }: Target, content: readonly MarkdownNode[]): readonly MarkdownNode[] {
    if (!allowed(url)) return content

    return wrapped(
        'a',
        {
            href: url,
            ...(title === '' ? {} : { title }),
            ...(/^http/i.test(url) ? { rel: 'nofollow noopener noreferrer', target: '_blank' } : {}),
        },
        content,
    )
}

/** How many characters of both runs make one element; 0 when they do not belong together. */
function usable(opener: Opener, closer: Run, left: number): number {
    if (closer.char === '~') return opener.left === left && left <= 2 ? left : 0
    if ((opener.closes || closer.opens) && closer.length % 3 !== 0 && (opener.length + closer.length) % 3 === 0) return 0

    return opener.left >= 2 && left >= 2 ? 2 : 1
}

function formatted(items: readonly Item[]): MarkdownNode[] {
    const out: MarkdownNode[] = []
    const openers: Opener[] = []
    // For a kind of closer that found nothing: the openers before this one need not be tried again.
    const floors = new Map<string, number>()
    let order = 0

    for (const item of items) {
        if (typeof item === 'string' || 'tag' in item) {
            out.push(item)
            continue
        }

        let left = item.length
        while (item.closes && left > 0) {
            const kind = item.char === '~' ? `~${Math.min(left, 3)}` : `${item.char}${item.opens}${item.length % 3}`
            const floor = floors.get(kind) ?? 0
            let use = 0
            let opener: Opener | undefined
            let index = openers.length
            while (use === 0 && index > 0) {
                opener = openers[--index]
                if (opener === undefined || opener.order < floor) break
                if (opener.char === item.char) use = usable(opener, item, left)
            }
            if (opener === undefined || use === 0) {
                floors.set(kind, order)
                break
            }

            openers.length = index + 1
            const inner = out.splice(opener.at + 1)
            opener.left -= use
            left -= use
            if (opener.left === 0) {
                out.pop()
                openers.pop()
            } else {
                out[opener.at] = opener.char.repeat(opener.left)
            }
            out.push(...wrapped(item.char === '~' ? 'del' : use === 2 ? 'strong' : 'em', {}, inner))
        }

        if (left > 0) {
            if (item.opens) openers.push({ char: item.char, length: item.length, left, closes: item.closes, at: out.length, order: order++ })
            out.push(item.char.repeat(left))
        }
    }

    return out
}

function runAt(text: string, at: number): Run {
    const char = text.charAt(at)
    let end = at
    while (text[end] === char) end++
    const before = /[^]$/u.exec(text.slice(Math.max(0, at - 2), at))?.[0] ?? '\n'
    const after = /^[^]/u.exec(text.slice(end, end + 2))?.[0] ?? '\n'
    const spaceBefore = SPACE.test(before)
    const spaceAfter = SPACE.test(after)
    const markBefore = PUNCTUATION.test(before)
    const markAfter = PUNCTUATION.test(after)
    const leaning = !spaceAfter && (!markAfter || spaceBefore || markBefore)
    const following = !spaceBefore && (!markBefore || spaceAfter || markAfter)

    return {
        char,
        length: end - at,
        opens: leaning && (char !== '_' || !following || markBefore),
        closes: following && (char !== '_' || !leaning || markAfter),
    }
}

/** Where the runs of backticks start, by their length, the last one first. */
function tickRuns(text: string): Map<number, number[]> {
    const runs = new Map<number, number[]>()
    for (const { 0: ticks, index } of [...text.matchAll(/`+/g)].reverse()) {
        const starts = runs.get(ticks.length)
        if (starts === undefined) runs.set(ticks.length, [index])
        else starts.push(index)
    }

    return runs
}

/** Bare mail addresses by where they start. Found from the "@", so a long word costs no time. */
function mailAddresses(text: string): { start: number; address: string }[] {
    const found: { start: number; address: string }[] = []
    let from = 0
    for (let at = text.indexOf('@'); at !== -1; at = text.indexOf('@', at + 1)) {
        let start = at
        while (start > from && MAIL_NAME.test(text.charAt(start - 1))) start--
        const domain = matchAt(MAIL_DOMAIN, text, at + 1)?.[0]
        if (start === at || domain === undefined) continue

        from = at + 1 + domain.length
        found.push({ start, address: text.slice(start, from) })
    }

    return found
}

export function bareAddress(text: string, at: number): string | null {
    if (at > 0 && !' \t\n\v\f\r*_~('.includes(text.charAt(at - 1))) return null
    const match = matchAt(BARE_ADDRESS, text, at)?.[0]
    if (match === undefined) return null

    // What belongs to the sentence comes off the end one by one: its marks, an entity, and a bracket that it closes.
    let extra = match.split(')').length - match.split('(').length
    let end = match.length
    for (; end > 0; end--) {
        const sign = match.charAt(end - 1)
        if (sign === ')') {
            if (extra-- <= 0) break
        } else if (sign === ';') {
            let name = end - 1
            while (name > 0 && /[a-z0-9]/i.test(match.charAt(name - 1))) name--
            if (name > 0 && name < end - 1 && match.charAt(name - 1) === '&') end = name
        } else if (!'?!.,:*_~\'"'.includes(sign)) {
            break
        }
    }

    return match.slice(0, end)
}

/** Where a link's address without angle brackets ends: at a space or at a parenthesis it did not open. */
export function addressEnd(text: string, from: number): number | null {
    let depth = 0
    let at = from
    for (; at < text.length; at++) {
        const char = text.charAt(at)
        if (char === '\\' && ESCAPABLE.test(text.charAt(at + 1))) {
            at++
        } else if (char === '(') {
            if (++depth > 32) return null
        } else if (char === ')') {
            if (depth === 0) break
            depth--
        } else if (' \t\n\v\f\r'.includes(char)) {
            break
        }
    }

    return depth !== 0 || (at === from && text[at] !== ')') ? null : Math.min(at, text.length)
}

/** Reads `(address "title")`. */
function targetAt(text: string, at: number): (Target & { end: number }) | null {
    if (text[at] !== '(') return null

    const gap = (from: number) => from + (matchAt(GAP, text, from)?.[0].length ?? 0)
    const start = gap(at + 1)
    const angled = text[start] === '<' ? matchAt(ANGLED, text, start)?.[0] : undefined
    if (text[start] === '<' && angled === undefined) return null
    const stop = angled === undefined ? addressEnd(text, start) : start + angled.length
    if (stop === null) return null

    let end = gap(stop)
    const title = end > stop ? matchAt(TITLE, text, end)?.[0] : undefined
    if (title !== undefined) end = gap(end + title.length)
    if (text[end] !== ')') return null

    return {
        url: encoded(unescaped(angled === undefined ? text.slice(start, stop) : angled.slice(1, -1))),
        title: title === undefined ? '' : unescaped(title.slice(1, -1)),
        end: end + 1,
    }
}

/** The address to load an image from, or null for one that is shown as its alternative text. */
export type ImageSource = (address: string) => string | null

/** The inline part of a text. `inItem` lets it start with the checkbox of a task. */
export function parseInline(source: string, references: ReadonlyMap<string, Target>, imageSource: ImageSource, inItem = false): MarkdownNode[] {
    const text = trimmed(source)
    const items: Item[] = []
    const brackets: Bracket[] = []
    const ticks = tickRuns(text)
    const mails = mailAddresses(text)
    const absent = new Set<string>()
    let at = 0
    let mail = 0
    let mark = -1

    /** The end of a mark after a place; one that is missing once is not looked for again. */
    function after(end: string, from: number): number | null {
        const found = absent.has(end) ? -1 : text.indexOf(end, from)
        if (found === -1) absent.add(end)

        return found === -1 ? null : found + end.length
    }

    function htmlEnd(): number | null {
        if (text.startsWith('<!-->', at)) return at + 5
        if (text.startsWith('<!--->', at)) return at + 6
        if (text.startsWith('<!--', at)) return after('-->', at + 4)
        if (text.startsWith('<?', at)) return after('?>', at + 2)
        if (text.startsWith('<![CDATA[', at)) return after(']]>', at + 9)
        if (matchAt(DECLARATION_HERE, text, at) !== null) return after('>', at + 3)
        const tag = matchAt(TAG_HERE, text, at)

        return tag === null ? null : at + tag[0].length
    }

    function reference(from: number, bracket: Bracket): (Target & { end: number }) | null {
        if (references.size === 0) return null
        const label = matchAt(LABEL, text, from)
        const own = at - bracket.from > 999 ? '' : text.slice(bracket.from, at)
        const target = references.get(labelKey(label?.[1] ?? own))
        if (target === undefined) return null
        const length = label?.[0].length ?? (text.startsWith('[]', from) ? 2 : 0)

        return { ...target, end: from + length }
    }

    /** Reads what is special at the current place and returns where the rest starts; null when it is plain text. */
    function special(): number | null {
        const char = text.charAt(at)
        if (char === '\n') {
            const last = items[items.length - 1]
            if (typeof last === 'string') items[items.length - 1] = withoutSpacesAtEnd(last)
            items.push(BREAK)

            return at + 1
        }
        if (char === '`') {
            const from = at + (matchAt(TICKS_HERE, text, at)?.[0].length ?? 1)
            const starts = ticks.get(from - at) ?? []
            while ((starts[starts.length - 1] ?? text.length) < from) starts.pop()
            const end = starts[starts.length - 1]
            if (end === undefined) {
                items.push(text.slice(at, from))

                return from
            }
            const code = text.slice(from, end).replace(/\n/g, ' ')
            const padded = code.startsWith(' ') && code.endsWith(' ') && /[^ ]/.test(code)
            items.push(...wrapped('code', {}, [padded ? code.slice(1, -1) : code]))

            return end + from - at
        }
        if (char === '\\') {
            const next = text.charAt(at + 1)
            if (next !== '\n' && !ESCAPABLE.test(next)) return null
            items.push(next === '\n' ? BREAK : next)

            return at + 2
        }
        if (char === '&') {
            const entity = matchAt(ENTITY_HERE, text, at)?.[0]
            if (entity === undefined) return null
            items.push(decoded(entity))

            return at + entity.length
        }
        if (char === '<') {
            const address = matchAt(MAIL_IN_BRACKETS, text, at) ?? matchAt(ADDRESS_IN_BRACKETS, text, at)
            const label = address?.[1]
            if (address !== null && label !== undefined) {
                items.push(...link({ url: encoded(address[0].includes(':') ? label : `mailto:${label}`), title: '' }, [label]))

                return at + address[0].length
            }
            const end = htmlEnd()
            if (end !== null) items.push(text.slice(at, end))

            return end
        }
        if (char === '[' || (char === '!' && text[at + 1] === '[')) {
            const task = inItem && at === 0 ? /^\[[ x]\](?=[ \t\n\v\f\r])/i.exec(text)?.[0] : undefined
            if (task !== undefined) {
                items.push({ tag: 'input', props: { type: 'checkbox', checked: task !== '[ ]', disabled: true }, children: [] })

                return 3
            }
            const image = char === '!'
            const from = at + (image ? 2 : 1)
            brackets.push({ item: items.length, from, image, active: true })
            items.push(image ? '![' : '[')

            return from
        }
        if (char === ']') {
            const bracket = brackets.pop()
            if (bracket === undefined || !(bracket.image || bracket.active)) return null
            const target = targetAt(text, at + 1) ?? reference(at + 1, bracket)
            if (target === null) return null

            // No link inside a link, nor inside the alternative text of an image.
            const label = withoutLinks(formatted(items.splice(bracket.item + 1)))
            const source = bracket.image ? imageSource(target.url) : null
            items.pop()
            items.push(...(source !== null ? image(source, altOf(label)) : bracket.image ? label : link(target, label)))
            if (!bracket.image) {
                // Below one that is off, the others are off already.
                for (let index = brackets.length - 1; index >= 0; index--) {
                    const outer = brackets[index]
                    if (outer === undefined || !outer.active) break
                    outer.active = false
                }
            }

            return target.end
        }
        if (char === '*' || char === '_' || char === '~') {
            const run = runAt(text, at)
            items.push(run)

            return at + run.length
        }

        const url = bareAddress(text, at)
        if (url === null) return null
        items.push(...link({ url: url.startsWith('www.') ? `http://${url}` : url, title: '' }, [url]))

        return at + url.length
    }

    while (at < text.length) {
        while ((mails[mail]?.start ?? text.length) < at) mail++
        if (mark < at) mark = matchAt(SPECIAL, text, at)?.index ?? text.length
        const address = mails[mail]
        const next = Math.min(mark, address?.start ?? text.length)
        if (next > at) items.push(text.slice(at, next))
        at = next
        if (at === text.length) break

        if (address?.start === at && !/[-_]$/.test(address.address)) {
            const url = address.address.replace(/\.$/, '')
            items.push(...link({ url: `mailto:${url}`, title: '' }, [url]))
            at += url.length
            continue
        }

        const end = special()
        if (end === null) items.push(text.charAt(at))
        at = end ?? at + 1
    }

    return joined(formatted(items))
}
