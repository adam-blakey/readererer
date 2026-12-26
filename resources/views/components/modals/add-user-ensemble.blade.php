
@php use App\Models\User; @endphp
@props(['ensemble'])

@php
    $users = User::withoutSharedLogins()->with('ensembles')->get()->sortBy('name');
    $instrumentFamilies = App\Models\InstrumentFamily::all()->sortBy('name');
@endphp

<div class="modal modal-blur fade" id="modal-add-user-ensemble" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered" role="document">
        <div class="modal-content">
            <form action="{{ route('ensembles.members.store', ['ensemble' => $ensemble]) }}" method="POST">
                @csrf
                <div class="modal-header">
                    <h4 class="modal-title">{{ __('Add user to :name', ['name' => $ensemble->name]) }}</h4>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                </div>

                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label required">{{ __('Assigned to') }}</label>
                        <select id="user_id" name="user_id" class="form-select" required>
                            <option value="">{{ __('Select person') }}</option>
                            @foreach($users as $user)
                                @if($user->ensembles->contains('id', $ensemble->id))
                                    @php
                                        $pivot = $user->ensembles->firstWhere('id', $ensemble->id)->pivot;
                                        $instrument = $instrumentFamilies->firstWhere('id', $pivot->instrument_family_id)?->name ?? __('No instrument');
                                    @endphp
                                    <option value="{{ $user->id }}" disabled>{{ $user->name }} ({{ $instrument }} in {{ $pivot->seat_row }}{{ $pivot->seat_column }})</option>
                                @else
                                    <option value="{{ $user->id }}">{{ $user->name }}</option>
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
                    @if($ensemble->seating_plan_enabled)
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
                    @else
                        <p class="text-muted mb-0">{{ __('This ensemble does not use a seating plan, so no seat is assigned.') }}</p>
                    @endif
                </div>

                <div class="modal-footer">
                    <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                    <button type="submit" class="btn btn-primary ms-auto">
                        {{ __('Add user') }}
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
