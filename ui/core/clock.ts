const TOLERANCE = 60_000

let offset = 0
let last: { server: number; at: number } | null = null

/** The server's time: the visitor's own clock may be wrong. */
export function serverNow(): number {
    return Date.now() + offset
}

export function followServer(header: (name: string) => string | null): void {
    const server = Date.parse(header('Date') ?? '')
    if (Number.isNaN(server) || Number(header('Age') ?? 0) > 0) return
    // performance.now() keeps its pace when the visitor corrects the clock.
    if (last !== null && server < last.server + performance.now() - last.at - TOLERANCE) return

    last = { server, at: performance.now() }
    offset = server - Date.now()
}
