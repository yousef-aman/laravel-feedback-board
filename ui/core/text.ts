import type { StringTree } from './contract'

function lookup(strings: StringTree, key: string): string | null {
    let found: string | StringTree | undefined = strings
    for (const part of key.split('.')) {
        if (typeof found !== 'object' || !Object.prototype.hasOwnProperty.call(found, part)) return null
        found = found[part]
    }

    return typeof found === 'string' ? found : null
}

function upperFirst(text: string): string {
    const [first = ''] = text

    return first.toUpperCase() + text.slice(first.length)
}

/** Laravel's replacements: `:name`, `:Name` and `:NAME`, the longest name first, in one pass. */
export function t(strings: StringTree, key: string, replace: Readonly<Record<string, string | number>> = {}): string {
    const line = lookup(strings, key)
    if (line === null) return key

    const values = new Map<string, string>()
    for (const [name, value] of Object.entries(replace)) {
        const text = String(value)
        values.set(`:${upperFirst(name)}`, upperFirst(text))
        values.set(`:${name.toUpperCase()}`, text.toUpperCase())
        values.set(`:${name}`, text)
    }
    if (values.size === 0) return line

    const names = [...values.keys()].sort((a, b) => b.length - a.length)

    return line.replace(new RegExp(names.join('|'), 'g'), (name) => values.get(name) ?? name)
}
