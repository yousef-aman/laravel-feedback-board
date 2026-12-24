{{-- Why files were refused: every message of the last pick, not only the first. --}}
@foreach (\Illuminate\Support\Arr::flatten([$errors->get('upload'), $errors->get('files'), $errors->get('files.*')]) as $message)
    <span class="fb-error">{{ $message }}</span>
@endforeach
