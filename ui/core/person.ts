function crc32(bytes: Uint8Array): number {
    let crc = -1
    for (const byte of bytes) {
        crc ^= byte
        for (let bit = 0; bit < 8; bit++) crc = (crc >>> 1) ^ (crc & 1 ? 0xedb88320 : 0)
    }

    return ~crc >>> 0
}

/** A stable 1–4 avatar hue from the name. */
export function personHue(name: string): number {
    return (crc32(new TextEncoder().encode(name)) % 4) + 1
}

/** One letter for an avatar: a single code point, never two joined Arabic letters. */
export function personInitial(name: string): string {
    // PHP's trim(): the no-break space and the other Unicode spaces stay.
    const [letter = '?'] = name.replace(/^[ \t\n\r\0\v]+/, '')

    return letter.toUpperCase()
}
