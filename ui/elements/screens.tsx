import type { ComponentType } from 'react'
import { createRoot } from 'react-dom/client'
import type { Root } from 'react-dom/client'
import type { BoardScreenConfig, ReportsScreenConfig } from '../core/contract'
import { Board } from '../react/board/Board'
import { MyReports } from '../react/reports/MyReports'
import { SurfaceContext } from '../react/Surface'
import { ConfiguredElement, define } from './element'

interface ScreenProps<Config> {
    config: Config
    standalone?: boolean
    heading?: boolean
}

function screenElement<Config extends ReportsScreenConfig | BoardScreenConfig>(Screen: ComponentType<ScreenProps<Config>>): CustomElementConstructor {
    return class extends ConfiguredElement<Config> {
        #root: Root | null = null

        protected override release(): void {
            this.#root?.unmount()
            this.#root = null
        }

        protected override draw(): void {
            const { config } = this
            if (config === null) {
                this.release()
                return
            }
            // A stylesheet can still arrive after the element was taken out.
            if (!this.isConnected) return

            // Both are needed at once: the address may open a drawer.
            const dialogs = this.dialogs(config)
            if (!this.frame.ready || !dialogs.ready) return

            this.#root ??= createRoot(this.frame.scope)
            // Another user gets a screen of their own.
            this.#root.render(
                <SurfaceContext.Provider key={config.api.query} value={{ overlay: dialogs.scope }}>
                    <Screen config={config} standalone={this.hasAttribute('standalone')} heading={!this.hasAttribute('no-heading')} />
                </SurfaceContext.Provider>,
            )
        }
    }
}

define('feedback-board-reports', screenElement(MyReports))
define('feedback-board-kanban', screenElement(Board))
