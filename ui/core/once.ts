import type { Headers } from './request'

const keys = new Map<string, string>()
const files = new WeakMap<File, string>()

function randomKey(): string {
    // Not crypto.randomUUID(): a page on plain http does not have it.
    return Array.from(crypto.getRandomValues(new Uint8Array(16)), (byte) => byte.toString(16).padStart(2, '0')).join('')
}

function keyOf(file: File): string {
    const key = files.get(file) ?? randomKey()
    files.set(file, key)

    return key
}

/**
 * An answer can be lost after the work is done. The same content therefore keeps its key until a send went
 * through, and the server gives its first answer again instead of saving a second copy.
 */
export async function once<T>(content: readonly unknown[], file: File | null, send: (headers: Headers) => Promise<T>): Promise<T> {
    const attempt = JSON.stringify([...content, file === null ? null : keyOf(file)])
    const key = keys.get(attempt) ?? randomKey()
    keys.set(attempt, key)
    const result = await send({ 'Idempotency-Key': key })
    keys.delete(attempt)

    return result
}
