@props(['fields' => []])

@php($messages = ($errors ?? null)?->all() ?? [])

@if (filled($messages) && (! $fields || collect($errors->keys())->contains(fn ($key) => Str::is($fields, $key))))
    <div class="alert alert-danger" role="alert">
        <h4 class="alert-title">{{ trans_choice('There is a problem with this form|There are problems with this form', count($messages)) }}</h4>
        <ul class="mb-0">
            @foreach ($messages as $message)
                <li>{{ $message }}</li>
            @endforeach
        </ul>
    </div>
@endif
