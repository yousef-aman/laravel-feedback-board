<x-feedback-board::plan-form save="$wire.saveLabel({{ $label['id'] ?? 'null' }}, $el.elements.text.value, $el.elements.color.value)" target="saveLabel"
    :delete="$label === null ? null : 'deleteLabel('.$label['id'].')'" :confirm="__('feedback-board::feedback-board.plan.delete_label')">
    <x-feedback-board::plan-input :label="__('feedback-board::feedback-board.plan.name')" :placeholder="__('feedback-board::feedback-board.plan.name')" :value="$label['name'] ?? ''" max="50" />
    <fieldset class="fb-fieldset fb-swatches">
        <legend class="fb-sr-only">{{ __('feedback-board::feedback-board.plan.color') }}</legend>
        @foreach (\YousefAman\FeedbackBoard\Enums\LabelColor::cases() as $color)
            <label class="fb-swatch" title="{{ $color->label() }}">
                <input type="radio" class="fb-swatch__input" name="color" value="{{ $color->value }}" @checked($color->value === ($label['color'] ?? 'blue'))>
                <span class="fb-swatch__dot fb-tag--{{ $color->value }}" aria-hidden="true"></span>
                <span class="fb-sr-only">{{ $color->label() }}</span>
            </label>
        @endforeach
    </fieldset>
</x-feedback-board::plan-form>
