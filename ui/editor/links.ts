import { Mark } from 'prosemirror-model'
import { bareAddress, encoded, SPACE } from '../core/inline'
import { schema } from './schema'

const { marks } = schema

/** A part of a line whose letters have the same marks. */
interface Stretch {
    readonly text: string
    readonly marks: readonly Mark[]
}

function isOwnAddress(href: string, text: string): boolean {
    return [text, `http://${text}`, `mailto:${text}`].some((address) => address === href || encoded(address) === href)
}

/**
 * Whether readers make this very link by themselves when its words, which are its address, stand in the text as they are.
 * That depends on what touches them: signs of a format or a letter there would become a part of the address, or end it.
 */
export function standsAlone(line: readonly Stretch[], at: number): boolean {
    const { text, marks: all } = line[at] as Stretch
    const link = marks.link.isInSet(all)
    if (link === undefined || link.attrs['title'] !== '' || marks.code.isInSet(all) || !isOwnAddress(String(link.attrs['href']), text)) return false

    const own = link.removeFromSet(all)
    const [before, next] = [line[at - 1], line[at + 1]]
    const last = /[^]$/u.exec(before?.text ?? '')?.[0] ?? ' '
    if (!SPACE.test(last) && !Mark.sameSet(before?.marks ?? [], own)) return false
    let after = ''
    for (let index = at + 1; index < line.length && !SPACE.test(after); index++) after += (line[index] as Stretch).text
    const isFree = after === '' || SPACE.test(after.charAt(0))
    if (!isFree && !Mark.sameSet(next?.marks ?? [], own)) return false

    if (/^www/i.test(text)) return isFree && own.length === 0 && bareAddress(last + text, last.length) === text
    if (!/^[a-z]+:\/\//i.test(text)) return !/[a-z0-9.\-_+]/i.test(last) && !/^\.*[a-z0-9\-_]/i.test(after)

    return bareAddress(last + text + after, last.length) === text
}
