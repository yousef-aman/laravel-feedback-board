import type { Attachment, TextFormat } from './contract'

const ADDRESS = /^image:([a-z0-9]{8,32})$/
const MENTION = /image:([a-z0-9]{8,32})/g

/** The key an address in a text names, or null when it is any other address. */
export function imageKey(address: string): string | null {
    return ADDRESS.exec(address)?.[1] ?? null
}

/** A key for a new image. Not crypto.randomUUID(): a page on plain http does not have it. */
export function newImageKey(): string {
    return Array.from(crypto.getRandomValues(new Uint8Array(16)), (byte) => (byte % 36).toString(36)).join('')
}

/** Every key a text mentions, wherever it stands. */
export function mentionedKeys(text: string): ReadonlySet<string> {
    return new Set([...text.matchAll(MENTION)].map(([, key = '']) => key))
}

/** Where the images of a text are, from the files that came with it. */
export function imageUrls(files: readonly Attachment[]): ReadonlyMap<string, string> {
    const urls = new Map<string, string>()
    for (const { key, image, url } of files) if (key !== null && image && !urls.has(key)) urls.set(key, url)

    return urls
}

/** The files beside a text: what it draws itself is not shown twice. */
export function filesBeside(files: readonly Attachment[], text: string | null, format: TextFormat): readonly Attachment[] {
    if (format !== 'markdown' || text === null) return files
    const drawn = mentionedKeys(text)

    return files.filter(({ key, image }) => key === null || !image || !drawn.has(key))
}
