{{--
    The text area of `model`. In an app that stores formatted texts the editor takes its place once it is seen, and
    writes into it. Stands within the members of partials/upload-queue, which upload what is dropped into the text.
    Optional: `bar`, the x-ref of the place for the editor's buttons.
--}}
@props(['id', 'model', 'format', 'takesFiles' => false, 'pickImages' => false, 'images' => [], 'bar' => null, 'focus' => false])
@php($editor = \YousefAman\FeedbackBoard\Api\EditorConfig::build())
@if ($editor === null)
    <textarea id="{{ $id }}" {{ $attributes->class('fb-textarea') }} wire:model="{{ $model }}" dir="auto" @if ($focus) x-init="$nextTick(() => $el.focus())" @endif></textarea>
@else
    <div class="fb-rich" x-data="{
        rich: false,
        editor: null,
        gone: false,
        init() {
            /* Livewire 3 has no value any more while the form goes away. */
            this.$watch('$wire.{{ $model }}', (value) => this.editor && typeof value === 'string' && this.editor.set(value, this.$wire.{{ $format }}));
            @if ($focus) this.load().then(() => this.gone || this.$refs.area.focus()); @endif
        },
        destroy() {
            this.gone = true;
            this.editor && this.editor.destroy();
        },
        load() {
            const start = ({ overField }) => {
                if (this.gone) return;
                this.editor = overField(this.$refs.area, this.$refs.host, {
                    ...{{ \Illuminate\Support\Js::from(['strings' => $editor['strings'], 'dir' => __('feedback-board::feedback-board.dir'), 'pickImages' => $pickImages, 'images' => (object) $images]) }},
                    format: this.$wire.{{ $format }},
                    bar: @if ($bar) this.$refs.{{ $bar }} @else null @endif,
                    onShown: (shown) => {
                        this.rich = shown;
                        /* The field was measured while nobody could see it. */
                        this.$refs.area.style.height = '';
                        /* What is chosen around the text goes into it, unless the text has a button of its own for that. */
                        this.text = shown ? { insert: (files) => {{ $takesFiles && ! $pickImages ? 'true' : 'false' }} && this.editor.insert(files), remove: (key) => this.editor.remove(key) } : null;
                    },
                    onChange: () => this.$wire.{{ $format }} === 'markdown' || this.$wire.$set('{{ $format }}', 'markdown', false),
                    onFiles: @if ($takesFiles) (files) => this.enqueue(files.map(({ file }) => file), files.map(({ key }) => key)) @else null @endif,
                });
            };
            /* Without it people write plain text. */
            return import(new URL({{ \Illuminate\Support\Js::from($editor['url']) }}, document.baseURI).href).then(start, () => {});
        },
    }">
        <textarea id="{{ $id }}" {{ $attributes->class('fb-textarea') }} wire:model="{{ $model }}" dir="auto" x-ref="area" x-bind:hidden="rich" @unless ($focus) x-intersect.once="load()" @endunless></textarea>
        <div wire:ignore x-ref="host" x-bind:hidden="! rich" class="fb-editor {{ $attributes->get('class') }}" hidden></div>
    </div>
@endif
