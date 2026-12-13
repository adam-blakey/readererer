@props(['search', 'pages', 'groups'])

<x-layout>
	<div class="container-xl">
		<x-card-row>
			<div class="col-md-12">
				<x-card>
					<form method="GET" action="{{ route('search') }}" class="card-body">
						<x-forms.search-input name="q" autofocus />
					</form>
				</x-card>
			</div>
			@if ($search !== '' && empty($pages) && empty($groups))
				<div class="col-md-12">
					<x-card>
						<p class="p-5 mb-0">{{ __('No results found.') }}</p>
					</x-card>
				</div>
			@endif
			@if ($pages)
				<div class="col-md-6 col-xl-4">
					<x-card>
						<div class="card-header">
							<h3 class="card-title">{{ __('Pages and settings') }}</h3>
						</div>
						<div class="list-group list-group-flush">
							@foreach ($pages as [$label, $url, $icon])
								<a class="list-group-item list-group-item-action d-flex align-items-center gap-2" href="{{ $url }}">
									<x-icon :name="$icon" />
									{{ $label }}
								</a>
							@endforeach
						</div>
					</x-card>
				</div>
			@endif
			@foreach ($groups as [$class, $route, $icon, $heading, $records])
				<div class="col-md-6 col-xl-4">
					<x-card>
						<div class="card-header">
							<h3 class="card-title">{{ $heading }}</h3>
						</div>
						<div class="list-group list-group-flush">
							@foreach ($records as $record)
								<a class="list-group-item list-group-item-action d-flex align-items-center gap-2" href="{{ route($route, $record) }}">
									<x-icon :name="$icon" />
									{{ $record instanceof \App\Models\TermDate ? $record->full_name : $record->name }}
								</a>
							@endforeach
						</div>
					</x-card>
				</div>
			@endforeach
		</x-card-row>
	</div>
</x-layout>
