export interface Turns {
    /** Runs the request when every earlier one has its answer. */
    take: <T>(request: () => Promise<T>) => Promise<T>
    /** Gives a function that tells whether no request ran, or was asked for, since. */
    watch: () => () => boolean
}

/**
 * The board and an open report are two documents about the same report. One request at a time, so the answers come in
 * the order the server gave them, and an older document never replaces a newer one.
 */
export function takeTurns(): Turns {
    let last: Promise<unknown> = Promise.resolve()
    let asked = 0
    let open = 0

    return {
        take(request) {
            asked++
            open++
            const answer = last.then(request).finally(() => {
                open--
            })
            last = answer.catch(() => {})

            return answer
        },
        watch() {
            const before = asked
            const quiet = open === 0

            return () => quiet && asked === before
        },
    }
}
