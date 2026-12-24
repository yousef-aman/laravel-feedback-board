{{-- Why files were refused: every message of the last choice, not only the first. Needs $uid. --}}
@if ($errors->hasAny(['upload', 'files', 'files.*']))
    <div id="{{ $uid }}-upload-error" class="fb-field" role="alert">
        @foreach (\Illuminate\Support\Arr::flatten([$errors->get('upload'), $errors->get('files'), $errors->get('files.*')]) as $message)
            <span class="fb-error">{{ $message }}</span>
        @endforeach
    </div>
@endif
