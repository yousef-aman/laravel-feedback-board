import { personHue, personInitial } from '../../core'

export function Avatar({ name, size = 'sm' }: { name: string | null; size?: 'sm' | 'lg' }) {
    const shown = name === null || name.trim() === '' ? '?' : name

    return (
        <span className={`fb-avatar fb-avatar--${personHue(shown)}${size === 'lg' ? ' fb-avatar--lg' : ''}`} aria-hidden="true">
            {personInitial(shown)}
        </span>
    )
}
