@props(['ensemble', 'current', 'upcoming', 'former'])

<x-layout>
    <div class="container">
        <div class="row g-2 align-items-center">
            <div class="col-auto">
                <span class="rounded avatar avatar-lg" style="background-image: url('{{ $ensemble->image_url }}')"></span>
            </div>
            <div class="col">
                <div class="page-pretitle">{{ $page_subname }}</div>
                <h1 class="my-0 font-bold">{{ $ensemble->name }}</h1>
            </div>
            <div class="col-12 col-md-auto ms-auto">
                <div class="btn-list">
                    <x-a href="{{ route('ensembles.show', ['ensemble' => $ensemble]) }}" class="btn"><x-icon name="arrow-left" />{{ __('Back to ensemble') }}</x-a>
                    @can('update', $ensemble)
                        <a href="#" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#modal-add-user-ensemble"><x-icon name="user-plus" />{{ __('Add user') }}</a>
                    @endcan
                </div>
            </div>
        </div>
    </div>

	<div class="page-body">
		<div class="container-xl">
			<x-forms.error-summary />
			<div class="card">
				<div class="card-header">
					<h2 class="mb-0 card-heading">{{ __('Members (:count)', ['count' => $current->count()]) }}</h2>
				</div>
				@if ($current->isEmpty())
					<p class="p-5 mb-0 text-muted">{{ __('This ensemble has no members yet.') }}</p>
				@else
					<x-ensemble-members-table :$ensemble :members="$current" />
				@endif
			</div>
			@if ($upcoming->isNotEmpty())
				<div class="mt-3 card">
					<div class="card-header">
						<h2 class="mb-0 card-heading">{{ __('Future members (:count)', ['count' => $upcoming->count()]) }}</h2>
					</div>
					<x-ensemble-members-table :$ensemble :members="$upcoming" />
				</div>
			@endif
			@if ($former->isNotEmpty())
				<div class="mt-3 card">
					<div class="card-header">
						<h2 class="mb-0 card-heading">{{ __('Former members (:count)', ['count' => $former->unique('id')->count()]) }}</h2>
					</div>
					<x-ensemble-members-table :$ensemble :members="$former" />
				</div>
			@endif
		</div>
	</div>
</x-layout>

@can('update', $ensemble)
	<x-modals.add-user-ensemble :ensemble="$ensemble" />
@endcan
