import { useEffect, useRef, useState } from 'react'
import { useScreen } from '../ScreenRoot'

/** A text to copy. Where the browser does not let a page write to the clipboard, the button selects it. */
export function CopyBlock({ text, code = false }: { text: string; code?: boolean }) {
    const { t } = useScreen()
    const block = useRef<HTMLPreElement>(null)
    const [copied, setCopied] = useState(false)
    useEffect(() => {
        if (!copied) return undefined
        const timer = setTimeout(() => setCopied(false), 2000)

        return () => clearTimeout(timer)
    }, [copied])

    async function copy(): Promise<void> {
        try {
            // Without HTTPS there is no clipboard, which throws here too.
            await navigator.clipboard.writeText(text)
            setCopied(true)
        } catch {
            if (block.current !== null) window.getSelection()?.selectAllChildren(block.current)
        }
    }

    return (
        <div className="fb-agents__copy">
            <pre ref={block} className="fb-agents__code" dir="ltr">
                {code ? <code>{text}</code> : text}
            </pre>
            <button type="button" className="fb-btn fb-btn--sm" onClick={() => void copy()}>
                {t(copied ? 'agents.copied' : 'agents.copy')}
            </button>
        </div>
    )
}
