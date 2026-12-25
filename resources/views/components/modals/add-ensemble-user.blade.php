@props(['user', 'ensembles', 'instrumentFamilies'])

<div class="modal modal-blur fade" id="modal-add-ensemble-user" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered" role="document">
        <div class="modal-content">
            <form action="{{ route('users.ensembles.store', ['user' => $user]) }}" method="POST">
                @csrf
                <div class="modal-header">
                    <h4 class="modal-title">{{ __('Add :name to an ensemble', ['name' => $user->name]) }}</h4>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                </div>

                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label required">{{ __('Ensemble') }}</label>
                        <select name="ensemble_id" class="form-select" required>
                            <option value="">{{ __('Select ensemble') }}</option>
                            @foreach($ensembles as $ensemble)
                                @if($user->ensembles->contains('id', $ensemble->id))
                                    <option value="{{ $ensemble->id }}" disabled>{{ __(':name (already a member)', ['name' => $ensemble->name]) }}</option>
                                @else
                                    <option value="{{ $ensemble->id }}">{{ $ensemble->name }}</option>
                                @endif
                            @endforeach
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label required">{{ __('Instrument family') }}</label>
                        <select name="instrument_family_id" class="form-select" required>
                            <option value="">{{ __('Select instrument family') }}</option>
                            @foreach($instrumentFamilies as $instrumentFamily)
                                <option value="{{ $instrumentFamily->id }}">{{ $instrumentFamily->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    @feature(\App\Features\MembershipDates::class)
                        <div class="mb-3">
                            <label class="form-label" for="starts_on">{{ __('Start date') }}</label>
                            <input class="form-control @error('starts_on') is-invalid @enderror" id="starts_on" name="starts_on" type="date" value="{{ old('starts_on', today()->toDateString()) }}">
                            <x-forms.input-error :messages="$errors->get('starts_on')" />
                            <div class="form-hint">{{ __('When they join the ensemble. Leave empty if it is not known.') }}</div>
                        </div>
                    @endfeature
                    <div class="row">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">{{ __('Seat row') }}</label>
                                <input type="text" name="seat_row" class="form-control" placeholder="A">
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label">{{ __('Seat column') }}</label>
                                <input type="text" name="seat_column" class="form-control" placeholder="1">
                            </div>
                        </div>
                    </div>
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                    <button type="submit" class="btn btn-primary ms-auto">
                        {{ __('Add to ensemble') }}
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
