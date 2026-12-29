import { bareAddress } from './inline'

const LETTERS = /[\p{L}\p{N}]/u
const BLANK = /[\p{Z}\t\n\v\f\r]/u
const ENTITY = /&(?:#x?[0-9a-f]+|[a-z][a-z0-9]*);/iy
const ADDRESS = /(?:https?|ftp):\/\/|www\./iy
const MAIL = /[a-z0-9.\-_+]+@[a-z0-9\-_]+\.[a-z0-9\-_.]*[a-z0-9]/iy

interface Surroundings {
    /** What stands right before the text in the Markdown. */
    before?: string
    /** The character right after it. */
    after?: string
    /** Inside the brackets of a link or an image. */
    label?: boolean
}

/** A piece of one line as Markdown that reads as the same text. An address stays as it is, since readers make a link of it. */
export function escapeInline(text: string, { before = '', after = '', label = false }: Surroundings = {}): string {
    const goesOn = after !== '' && !BLANK.test(after)
    let out = ''
    let at = 0
    while (at < text.length) {
        const char = text.charAt(at)
        const next = text.charAt(at + 1)

        ADDRESS.lastIndex = at
        if (!label && ADDRESS.test(text)) {
            // The rule for what may stand in front of it looks at one character.
            const lead = (out || before).slice(-1)
            const address = bareAddress(lead + text.slice(at), lead.length)
            if (address !== null) {
                const touched = goesOn && !BLANK.test(text.slice(at + address.length))
                if (!touched || !/^www/i.test(address)) {
                    out += touched ? `<${address}>` : address
                    at += address.length
                    continue
                }
            }
        }

        MAIL.lastIndex = at
        // The underscore of slanted text could be a part of the address.
        const mail = at === 0 || BLANK.test(text.charAt(at - 1)) ? MAIL.exec(text)?.[0] : undefined
        if (mail !== undefined && ((out === '' && before.endsWith('_')) || (after === '_' && at + mail.length === text.length))) {
            out += `<${mail}>`
            at += mail.length
            continue
        }

        if (char === '*' || char === '_' || char === '~') {
            let end = at
            while (text[end] === char) end++
            const left = /[^]$/u.exec(text.slice(Math.max(0, at - 2), at))?.[0]
            const right = /^[^]/u.exec(text.slice(end, end + 2))?.[0]
            const between = (kind: RegExp) => left !== undefined && right !== undefined && kind.test(left) && kind.test(right)
            const harmless = between(BLANK) || (char === '_' && between(LETTERS))
            out += harmless ? char.repeat(end - at) : `\\${char}`.repeat(end - at)
            at = end
            continue
        }

        // The server's reader counts an escaped backtick to those of the code after it.
        if (char === '`' && next === '' && after === '`') return `${out}&#96;`

        ENTITY.lastIndex = at
        const special =
            char === '`' ||
            char === '[' ||
            (char === ']' && label) ||
            (char === '\\' && (/[!-/:-@[-`{-~]/.test(next) || text.slice(at + 1).trim() === '')) ||
            (char === '<' && /[a-z/!?]/i.test(next)) ||
            (char === '!' && next === '' && goesOn) ||
            (char === '&' && ENTITY.test(text))
        out += special ? `\\${char}` : char
        at++
    }

    return out
}

/** Keeps a line from being read as the start of a list, a heading, a quote, a table or a rule. */
export function escapeLine(line: string): string {
    if (/^(?:#{1,6}|[-+*])(?:\s|$)|^>|^-[-\s]*$|^=+\s*$|^[|:-][-|:\s]*$/.test(line)) return `\\${line}`

    return line.replace(/^(\d{1,9})([.)])(?=\s|$)/, '$1\\$2')
}

/** A plain text as Markdown that looks the same. */
export function plainAsMarkdown(text: string): string {
    return text
        .split(/\r\n|\n|\r/)
        .map((line) => escapeLine(escapeInline(line.trim())))
        .join('\n')
}
