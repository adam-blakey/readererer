@props(['entities'])

<div class="table-responsive">
	@if ($entities->isEmpty())
		<p class="p-5">{{ __('No results found.') }}</p>
	@else
		@php
			$attributes = $entities->first()->getVisible();
			$sortables = $entities->first()->sortables;
			$casts = $entities->first()->casts();

			$edit_route_name = get_route_name_from_model($entities->first(), 'edit');
            $destroy_route_name = get_route_name_from_model($entities->first(), 'destroy');
            $restore_route_name = get_route_name_from_model($entities->first(), 'restore');
			$class_name = get_class_name_from_model($entities->first());
		@endphp

		<table class="table table-vcenter card-table">
			<thead>
				<tr>
					@foreach ($attributes as $attribute)
						@php
							$clean_attribute = column_label($entities->first(), $attribute);
						@endphp

						<th>
							@if (in_array($attribute, $sortables))
								<x-larasort-link display_name="{{ $clean_attribute }}" name="{{ $attribute }}" />
							@else
								{{ $clean_attribute }}
							@endif
						</th>
					@endforeach
					<th>{{ __('Edit') }}</th>
                    <th>{{ __('Archive') }}</th>
				</tr>
			</thead>
			<tbody>
				@foreach ($entities as $entity)
					<tr>
						@foreach ($attributes as $attribute)
							<td>
								@if ($attribute === 'name')
									<x-clickable-model :model="$entity" />
								@elseif ($attribute === 'image')
									<x-clickable-model-image :model="$entity" />
								@elseif (array_key_exists($attribute, $casts))
									@switch($casts[$attribute])
										@case('boolean')
											<span aria-label="{{ $entity->$attribute ? __('Yes') : __('No') }}" class="{{ $entity->$attribute ? 'text-success' : 'text-danger' }}" data-bs-toggle="tooltip" role="img" title="{{ $entity->$attribute ? __('Yes') : __('No') }}"><x-icon name="{{ $entity->$attribute ? 'check' : 'x' }}" /></span>
										@break

										@case('datetime')
											{{ $entity->$attribute?->diffForHumans() ?? '-' }}
										@break

										@default
                                            @if (enum_exists($casts[$attribute]))
                                                {{ $entity->$attribute->name ? : $entity->$attribute }}
                                            @else
                                                {{ $entity->$attribute }}
                                            @endif
									@endswitch
								@elseif ($entity->$attribute instanceof Illuminate\Support\Collection)
                                    @if ($entity->$attribute->count() == 0)
                                        -
                                    @else
                                        @foreach ($entity->$attribute as $item)
                                            @if (class_exists(get_class($item)))
                                                <x-clickable-model :model="$item" />
                                            @else
                                                {{ $item }}
                                            @endif
                                            {{ $loop->last ? '' : ',' }}
                                        @endforeach
                                    @endif
								@elseif (gettype($entity->$attribute) == 'object' and class_exists(get_class($entity->$attribute)))
									<x-clickable-model :model="$entity->$attribute" />
                                @elseif (str_ends_with($attribute, '_url'))
                                    @if ($entity->$attribute)
                                        <a href="{{ $entity->$attribute }}" rel="noopener" target="_blank"><x-icon name="external-link" /> {{ __('Open') }}</a>
                                    @else
                                        -
                                    @endif
                                @elseif (str_contains($attribute, 'color'))
                                    @php
                                        $colorClass = color_name_to_css_class($entity->$attribute);
                                    @endphp
                                    <div class="row align-items-center">
                                        <div class="col-auto">
                                            <div class="avatar bg-{{ $colorClass ?? 'secondary' }} text-{{ $colorClass ?? 'secondary' }}-fg"></div>
                                        </div>
                                        <div class="col">
                                            {{ ucfirst($colorClass ?? (string) $entity->$attribute) }}<br>
                                            @if ($hex = color_name_to_hex($entity->$attribute))
                                                <code>{{ $hex }}</code>
                                            @endif
                                        </div>
                                    </div>

								@else
									{{ $entity->$attribute }}
								@endif
							</td>
 					@endforeach
					<td>
                        @unless ($entity->deleted_at)
                            <x-a :route="$edit_route_name" :model="$entity">{{ __('Edit') }}</x-a>
                        @endunless
                    </td>
                    <td>
                        @php
                            $allowed = Gate::allows('delete', $entity);
                            $classes = ['btn', 'btn-sm'];
                            if (!$allowed) {
                                $classes = array_merge($classes, ['opacity-50', 'pointer-events-none', 'cursor-not-allowed']);
                            }
                        @endphp
                        @if ($entity->deleted_at != null)
                            <form method="POST" action="{{ route($restore_route_name, $entity) }}" data-confirm="{{ __('Are you sure you want to unarchive this record?') }}">
                                @csrf
                                @method('PATCH')
                                <button type="submit" @class(array_merge(['btn-outline-success'], $classes))>{{ __('Unarchive') }}</button>
                            </form>
                        @elseif ($allowed && $entity instanceof App\Models\User && Laravel\Pennant\Feature::active(App\Features\MembershipDates::class))
                            <button type="button" @class(array_merge(['btn-outline-danger'], $classes)) data-bs-toggle="modal" data-bs-target="#modal-archive-user-{{ $entity->id }}">{{ __('Archive') }}</button>
                            <x-modals.archive-user :user="$entity" />
                        @else
                            <form method="POST" action="{{ route($destroy_route_name, $entity) }}" data-confirm="{{ __('Are you sure you want to archive this record?') }}">
                                @csrf
                                @method('DELETE')
                                <button type="submit" @class(array_merge(['btn-outline-danger'], $classes))>{{ __('Archive') }}</button>
                            </form>
                        @endif
                    </td>
				</tr>
				@endforeach
			</tbody>
		</table>
	@endif
</div>
