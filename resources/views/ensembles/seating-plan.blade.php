@props(['ensemble', 'grouped_users', 'unassigned_users', 'upcoming_term_dates', 'past_term_dates'])

<x-layout>
    <div class="container-xl">
        <x-card-row>
            <div class="col-md-12">
                <x-card>
                    <div class="card-header">
                        <h3 class="card-title">
                            {{ $page_subname }}
                        </h3>
                        <div class="card-actions btn-list">
                            <x-a class="btn" href="{{ route('ensembles.seating-plan.download-generic', $ensemble) }}" target="_blank">
                                <x-icon name="file-type-pdf" />
                                {{ __('Generic plan') }}
                            </x-a>
                            @if($upcoming_term_dates->isNotEmpty() || $past_term_dates->isNotEmpty())
                                <div class="dropdown">
                                    <button class="btn dropdown-toggle" type="button" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">
                                        <x-icon name="file-type-pdf" />
                                        {{ __('Download') }}
                                    </button>
                                    <div class="dropdown-menu download-menu" id="download-menu">
                                        <div class="download-menu-filters p-2">
                                            <input type="search" class="form-control form-control-sm mb-2" id="download-search" placeholder="{{ __('Search dates…') }}" autocomplete="off">
                                            <div class="btn-group w-100" role="group">
                                                <input type="radio" class="btn-check" name="download-scope" id="download-scope-upcoming" value="upcoming" checked>
                                                <label class="btn btn-sm" for="download-scope-upcoming">{{ __('Upcoming') }}</label>
                                                <input type="radio" class="btn-check" name="download-scope" id="download-scope-past" value="past">
                                                <label class="btn btn-sm" for="download-scope-past">{{ __('Past') }}</label>
                                                <input type="radio" class="btn-check" name="download-scope" id="download-scope-all" value="all">
                                                <label class="btn btn-sm" for="download-scope-all">{{ __('All') }}</label>
                                            </div>
                                        </div>
                                        <div class="dropdown-divider mt-0"></div>
                                        @foreach(['upcoming' => $upcoming_term_dates, 'past' => $past_term_dates] as $when => $term_dates)
                                            @foreach($term_dates as $term_date)
                                                <x-a class="dropdown-item download-option" data-when="{{ $when }}" data-search="{{ strtolower($term_date->full_name) }}" href="{{ route('ensembles.seating-plan.download', ['ensemble' => $ensemble, 'termDate' => $term_date]) }}" target="_blank">
                                                    {{ $term_date->full_name }}
                                                    @if($term_date->is_concert)
                                                        <span class="badge bg-primary text-primary-fg ms-2">{{ __('Concert') }}</span>
                                                    @endif
                                                </x-a>
                                            @endforeach
                                        @endforeach
                                        <div class="dropdown-item disabled" id="download-no-results" style="display: none;">{{ __('No matching dates.') }}</div>
                                    </div>
                                </div>
                            @endif
                            <button class="btn btn-primary" id="save-seating-plan">
                                {{ __('Save') }}
                            </button>
                        </div>
                    </div>

                    <div class="card-body">
                        @if(session('success'))
                            <div class="alert alert-success">
                                {{ session('success') }}
                            </div>
                        @endif

                        @if(session('error'))
                            <div class="alert alert-danger">
                                {{ session('error') }}
                            </div>
                        @endif

                        <div class="card mb-3 seating-row" data-row="unassigned">
                            <div class="card-header">
                                <h2 class="card-title">{{ __('Unassigned') }}</h2>
                            </div>
                            <div class="card-body">
                                @foreach($unassigned_users as $instrument => $users)
                                    <h3 class="mb-1">
                                        @if($users->first()->instrument_color)
                                            <span class="badge badge-dot bg-{{ $users->first()->instrument_color }} me-1"></span>
                                        @endif
                                        {{ $instrument }}
                                    </h3>
                                    <div class="row min-h-2 mb-2 drop-container">
                                        @foreach($users as $user)
                                            <div class="col-md-3 user-entry" data-user-id="{{ $user->id }}" data-original-row="{{ $user->original_seat_row }}" data-original-column="{{ $user->original_seat_column }}">
                                                <x-user-entry :user="$user" :add_route="false" :draggable="true" :secondary_info="$user->instrument_name" :show_seating_position="true" :accent_color="$user->instrument_color" />
                                            </div>
                                        @endforeach
                                    </div>
                                @endforeach
                                <div class="row min-h-2 drop-container"></div>
                            </div>
                        </div>

                        <div id="seating-rows" data-row-name-placeholder="{{ __('Row name (optional)') }}" data-row-name-label="{{ __('Name for row :row') }}">
                            @foreach($grouped_users as $row => $users)
                                <div class="card mb-3 seating-row" data-row="{{ $row }}">
                                    <div class="card-header">
                                        <h2 class="card-title">{{ __('Row :number', ['number' => $row]) }}</h2>
                                        @feature(\App\Features\SeatRowNames::class)
                                            <div class="card-actions">
                                                <input type="text" class="form-control form-control-sm seat-row-name" name="row_names[{{ $row }}]" value="{{ $ensemble->seat_row_names[$row] ?? '' }}" maxlength="50" placeholder="{{ __('Row name (optional)') }}" aria-label="{{ __('Name for row :row', ['row' => $row]) }}">
                                            </div>
                                        @endfeature
                                    </div>
                                    <div class="card-body">
                                        <div class="row min-h-2 drop-container">
                                            @foreach($users as $user)
                                                <div class="col-md-3 user-entry" data-user-id="{{ $user->id }}" data-original-row="{{ $user->original_seat_row }}" data-original-column="{{ $user->original_seat_column }}">
                                                    <x-user-entry :user="$user" :add_route="false" :draggable="true" :secondary_info="$user->instrument_name" :show_seating_position="true" :accent_color="$user->instrument_color" />
                                                </div>
                                            @endforeach
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </x-card>
            </div>
        </x-card-row>
    </div>

    @push('scripts')
        @vite('resources/js/seating-plan.js')
    @endpush
</x-layout>
