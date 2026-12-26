@props(['ensemble'])

<x-layout>
    <div class="container">
        <div class="row g-2 align-items-center">
            <div class="col-auto">
                <span class="rounded avatar avatar-lg" style="background-image: url('{{ $ensemble->image_url }}')"></span>
            </div>
            <div class="col">
                <h1 class="my-0 font-bold">{{ $ensemble->name }}</h1>
            </div>
            <div class="col-12 col-md-auto ms-auto">
                <div class="btn-list">
                    <button aria-label="{{ __('Save') }}" class="btn btn-primary" form="ensemble-edit-form" type="submit">
                        {{ __('Save') }}
                    </button>
                </div>
            </div>
        </div>
    </div>

	<div class="page-body">
		<div class="container-xl">
			<x-forms.error-summary />

			<div class="row g-3">
				<div class="col-lg-6">
					<div class="mb-3 card">
						<div class="card-header">
							<h2 class="mb-0 card-heading">{{ __('Edit ensemble details') }}</h2>
						</div>
						<div class="card-body">
							<form action="{{ route('ensembles.update', ['ensemble' => $ensemble]) }}" enctype="multipart/form-data" id="ensemble-edit-form" method="POST" data-dirty-check>
								@csrf
								@method('PUT')

								<div class="row g-5">
									<div class="col-xl-6">
										<div class="mb-3">
											<label class="form-label">{{ __('ID') }}</label>
											<input class="form-control" disabled id="id" name="id" type="text" value="{{ $ensemble->id }}">
										</div>
										<div class="mb-3">
											<label class="form-label required" for="name">{{ __('Name') }}</label>
											<input class="form-control @error('name') is-invalid @enderror" id="name" name="name" placeholder="{{ __('Ensemble name') }}" required type="text" value="{{ old('name', $ensemble->name) }}">
											@error('name')
												<x-forms.input-error :messages="$message" />
											@enderror
										</div>
										<div class="mb-3">
											<label class="form-label" for="short_name">{{ __('Short name') }}</label>
											<input class="form-control @error('short_name') is-invalid @enderror" id="short_name" maxlength="20" name="short_name" placeholder="{{ __('An acronym, for example') }}" type="text" value="{{ old('short_name', $ensemble->short_name) }}">
											<div class="form-hint">{{ __('Used in tight places such as tables. Leave it empty to use the full name.') }}</div>
											@error('short_name')
												<x-forms.input-error :messages="$message" />
											@enderror
										</div>
										@feature(\App\Features\MembermojoEnsembleNames::class)
											<div class="mb-3">
												<label class="form-label" for="membermojo_name">{{ __('Membermojo name') }}</label>
												<input class="form-control @error('membermojo_name') is-invalid @enderror" id="membermojo_name" maxlength="255" name="membermojo_name" type="text" value="{{ old('membermojo_name', $ensemble->membermojo_name) }}">
												<div class="form-hint">{{ __('What Membermojo calls this ensemble in its "Which Group" column. Leave it empty if it uses the name or short name.') }}</div>
												@error('membermojo_name')
													<x-forms.input-error :messages="$message" />
												@enderror
											</div>
										@endfeature
										<div class="mb-3">
											<label class="form-label required" for="slug">{{ __('Slug') }}</label>
											<input class="form-control @error('slug') is-invalid @enderror" id="slug" name="slug" placeholder="ensemble_slug" required type="text" value="{{ old('slug', $ensemble->slug) }}" data-initial="{{ $ensemble->slug }}">
											<div class="form-hint">{{ __('Used in attendance links, so changing it breaks any link already shared.') }}</div>
											@error('slug')
												<x-forms.input-error :messages="$message" />
											@enderror
										</div>
										<input name="admins[]" type="hidden" value="">
										@feature(\App\Features\EnsembleAdminCheckboxes::class)
											@php
												$admin_ids = collect(old('admins', $admins_field['value']->pluck('id')))->filter()->map(fn ($id) => (string) $id);
												$admin_options = $admins_field['options']->sortByDesc(fn ($user) => $admin_ids->contains((string) $user->id))->values();
											@endphp
											<fieldset class="mb-3">
												<legend class="form-label">{{ __('Admins (:count)', ['count' => $admin_ids->count()]) }}</legend>
												<div class="list-group overflow-auto @error('admins') border-danger @enderror @error('admins.*') border-danger @enderror" style="max-height: 20rem">
													@foreach ($admin_options as $option)
														<label class="list-group-item d-flex align-items-center gap-2 mb-0">
															<input class="form-check-input m-0" name="admins[]" type="checkbox" value="{{ $option->id }}" @checked($admin_ids->contains((string) $option->id))>
															<span>{{ $option->name }}</span>
														</label>
													@endforeach
												</div>
												@error('admins')
													<x-forms.input-error :messages="$message" />
												@enderror
												@error('admins.*')
													<x-forms.input-error :messages="$message" />
												@enderror
											</fieldset>
										@else
											<div class="row">
												<x-forms.field name="admins" :data="$admins_field" />
											</div>
										@endfeature
										<hr />
										<x-forms.image-upload :model="$ensemble" :label="__('Ensemble image')" />
										<hr />
										<div class="mb-3">
											<input name="seating_plan_enabled" type="hidden" value="0">
											<label class="form-check form-switch">
												<input class="form-check-input" type="checkbox" name="seating_plan_enabled" value="1" @checked(old('seating_plan_enabled', $ensemble->seating_plan_enabled))>
												<span class="form-check-label">{{ __('Seating plan enabled') }}</span>
											</label>
											<div class="form-hint">{{ __('When off, this ensemble has no seating plan and members are added without a seat.') }}</div>
										</div>
										<div class="mb-3">
											<input name="show" type="hidden" value="0">
											<label class="form-check form-switch">
												<input class="form-check-input" type="checkbox" name="show" value="1" @checked(old('show', $ensemble->show))>
												<span class="form-check-label">{{ __('Show ensemble') }}</span>
											</label>
											<div class="form-hint">{{ __('A hidden ensemble is left out of the home page, dashboards, date pages and the concert choices. Its own pages still work.') }}</div>
										</div>
									</div>
								</div>
							</form>
						</div>
					</div>
				</div>
				<div class="col-lg-6">
					<div class="mb-3 card">
                        <div class="card-header">
                            <h2 class="mb-0 card-heading">{{ __('Edit members (:count)', ['count' => count($ensemble->users)]) }}</h2>
                            <div class="card-actions">
                                <a href="#" class="btn btn-primary btn-3" data-bs-toggle="modal" data-bs-target="#modal-add-user-ensemble">
                                    {{ __('Add user') }}
                                </a>
                            </div>
                        </div>
						<div class="card-body">
                            @foreach($ensemble->users as $user)
                                <x-user-entry :user="$user" :remove_from_ensemble="$ensemble" :secondary_info="$user->membership($ensemble)" />
                            @endforeach
						</div>
					</div>
				</div>
			</div>
		</div>
	</div>
</x-layout>

<x-modals.add-user-ensemble :ensemble="$ensemble" />
