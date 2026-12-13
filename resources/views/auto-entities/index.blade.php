@props(['entities', 'create_entity' => null, 'show_past_toggle' => false, 'ensemble_filter' => null])

<x-layout>
	<div class="container-xl">
		<x-card-row>
			<div class="col-md-12">
				<x-card>
                    <div class="d-flex flex-wrap align-items-center">
                        <form method="GET" action="{{ url()->current() }}" class="d-flex flex-wrap align-items-center column-gap-2 row-gap-0">
                            @feature(\App\Features\Search::class)
                                <div class="m-2 m-md-4">
                                    <x-forms.search-input />
                                </div>
                            @endfeature
                            <label class="form-check m-2 m-md-4 pb-0">
                                <input class="form-check-input" type="checkbox" id="withTrashed" name="with_trashed" value="1" {{ request('with_trashed') ? 'checked' : '' }} data-submit-on-change>
                                <span class="form-check-label">{{ __('Show archived') }}</span>
                            </label>
                            @if ($show_past_toggle)
                                <label class="form-check m-2 m-md-4 pb-0">
                                    <input class="form-check-input" type="checkbox" id="withPast" name="with_past" value="1" {{ request('with_past') ? 'checked' : '' }} data-submit-on-change>
                                    <span class="form-check-label">{{ __('Show past terms') }}</span>
                                </label>
                            @endif
                            @if ($ensemble_filter)
                                <div class="m-2 m-md-4">
                                    <x-forms.multi-select name="ensembles" :options="$ensemble_filter" :selected="Arr::wrap(request('ensembles'))" :label="__('Ensembles')" :placeholder="__('All ensembles')" submit_on_close />
                                </div>
                            @endif
                        </form>
                        <div class="card-actions ms-auto m-2 m-md-4">
                            @if ($create_entity)
                                <x-a :route="$create_entity['route']" class="btn btn-primary">
                                    {{ __('Add :name', ['name' => $create_entity['name']]) }}
                                </x-a>
                            @endif
                        </div>
                    </div>
					<x-table :$entities />
				</x-card>
			</div>
		</x-card-row>
		<x-per-page-select :paginator="$entities" />
		{{ $entities->links() }}
	</div>
</x-layout>
