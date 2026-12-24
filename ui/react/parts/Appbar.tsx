import { Icon } from '../Icon'
import { useScreen } from '../ScreenRoot'

/** The bar of a page that holds only this screen: the app's name and the way back. */
export function Appbar({ wide = false }: { wide?: boolean }) {
    const { config, t } = useScreen()

    return (
        <header className={wide ? 'fb-appbar fb-appbar--wide' : 'fb-appbar'}>
            <div className="fb-appbar__inner">
                <span className="fb-appbar__name" dir="auto">
                    {config.app.name}
                </span>
                <a className="fb-appbar__back" href={config.app.url}>
                    <Icon name="home" />
                    {t('standalone.back')}
                </a>
            </div>
        </header>
    )
}
