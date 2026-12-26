<div class="card mt-3">
	<div class="card-header">
		<h2 class="card-title">{{ __('Import history') }}</h2>
	</div>
	@if ($runs->isEmpty())
		<div class="card-body text-secondary">{{ __('No imports have been recorded yet.') }}</div>
	@else
		<div class="table-responsive">
			<table class="table card-table">
				<thead>
					<tr>
						<th>{{ __('Date') }}</th>
						<th>{{ __('Started by') }}</th>
						<th>{{ __('Result') }}</th>
						<th>{{ __('What happened') }}</th>
					</tr>
				</thead>
				<tbody>
					@foreach ($runs as $run)
						<tr>
							<td class="text-nowrap">{{ $run->created_at->format('j M Y, '.time_format()) }}</td>
							<td>
								@if ($run->user)
									<x-clickable-model :model="$run->user" />
								@else
									{{ __('Schedule') }}
								@endif
								<div class="text-secondary small">{{ $run->source === \App\Models\MembermojoRun::UPLOAD ? __('Upload') : __('Download') }}</div>
							</td>
							<td><span class="badge {{ $run->error ? 'bg-red-lt' : 'bg-green-lt' }}">{{ $run->error ? __('Failed') : __('Imported') }}</span></td>
							<td>
								@if ($run->error)
									{{ $run->error }}
								@else
									@php($changes = $run->report['changes'])
									@foreach (array_filter($run->report['counts']) as $label => $count)
										<div>{{ __($label) }}: {{ $count }}</div>
									@endforeach
									@if (array_filter($changes) || $run->report['issues'])
										<details class="mt-1">
											<summary class="text-secondary small">{{ __('Details') }}</summary>
											@foreach (['created' => __('Users created'), 'archived' => __('Users archived')] as $key => $label)
												@if ($changes[$key])
													<div class="mt-2 fw-bold">{{ $label }}</div>
													<ul class="mb-0">
														@foreach ($users->whereIn('id', $changes[$key]) as $user)
															<li><x-clickable-model :model="$user" /></li>
														@endforeach
													</ul>
												@endif
											@endforeach
											@if ($changes['updated'])
												<div class="mt-2 fw-bold">{{ __('Users updated') }}</div>
												<ul class="mb-0">
													@foreach ($users->whereIn('id', array_keys($changes['updated'])) as $user)
														<li><x-clickable-model :model="$user" /><div class="text-secondary small">{{ implode(', ', array_map(fn ($field) => column_label($user, $field), $changes['updated'][$user->id])) }}</div></li>
													@endforeach
												</ul>
											@endif
											@foreach ($run->report['issues'] as $reason => $membermojo_ids)
												<div class="mt-2 fw-bold">{{ __($reason) }}</div>
												<ul class="mb-0">
													@foreach ($membermojo_ids as $membermojo_id)
														<li>
															@if ($user = $users->firstWhere('membermojo_id', $membermojo_id))
																<x-clickable-model :model="$user" />
															@else
																{{ __('Membermojo member :id', ['id' => $membermojo_id]) }}
															@endif
														</li>
													@endforeach
												</ul>
											@endforeach
										</details>
									@endif
								@endif
							</td>
						</tr>
					@endforeach
				</tbody>
			</table>
		</div>
		<div class="card-footer text-secondary">{{ __('The latest :count imports, newest first.', ['count' => $runs->count()]) }}</div>
	@endif
</div>
