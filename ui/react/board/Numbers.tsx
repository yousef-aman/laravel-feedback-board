import { useId } from 'react'
import type { BoardNumbers } from '../../core'
import { useScreen } from '../ScreenRoot'
import { isolate } from './labels'

/** What the last 30 days were like, each number with what it means. */
export function Numbers({ numbers: { median, resolved, by_agent, confirmed, not_yet } }: { numbers: BoardNumbers }) {
    const { span, t } = useScreen()
    const title = useId()
    const lines: readonly [name: string, values: Readonly<Record<string, string | number>>][] = [
        ['median', { time: median === null ? '—' : isolate(span(median)) }],
        by_agent === null ? ['resolved', { count: resolved }] : ['resolved_agent', { count: resolved, agents: by_agent }],
        ['confirmed', { count: confirmed }],
        ['not_yet', { count: not_yet }],
    ]

    return (
        <section className="fb-numbers" aria-labelledby={title}>
            <h3 id={title} className="fb-section-title">
                {t('numbers.period')}
            </h3>
            <ul className="fb-numbers__list">
                {lines.map(([name, values]) => (
                    <li key={name} title={t(`numbers.${name}_hint`)}>
                        {t(`numbers.${name}`, values)} <span className="fb-sr-only">{t(`numbers.${name}_hint`)}</span>
                    </li>
                ))}
            </ul>
        </section>
    )
}
