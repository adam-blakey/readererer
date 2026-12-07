<div class="card mb-3">
	<div class="card-header border-bottom-0">
		<button aria-controls="system-checks" aria-expanded="false" class="btn btn-ghost px-2" data-bs-target="#system-checks" data-bs-toggle="collapse" type="button">
			<x-icon name="chevron-down" />
			<h3 class="card-title">{{ __('Health and security checks') }}</h3>
		</button>
		<div class="card-actions">
			@if ($failed)
				<span class="badge bg-red-lt">{{ trans_choice(':count check failed|:count checks failed', $failed) }}</span>
			@else
				<span class="badge bg-green-lt">{{ __('All checks passed') }}</span>
			@endif
		</div>
	</div>
	<div class="list-group list-group-flush collapse border-top" id="system-checks">
		@foreach ($checks as [$label, $passed, $fix])
			<div class="list-group-item">
				<div class="row align-items-center">
					<div class="col-auto"><span class="status-dot {{ $passed ? 'status-green' : 'status-red' }}"></span><span class="visually-hidden">{{ $passed ? __('Passed') : __('Failed') }}</span></div>
					<div class="col">
						<div class="fw-medium">{{ $label }}</div>
						@unless ($passed)
							<div class="text-secondary">{{ $fix }}</div>
						@endunless
					</div>
				</div>
			</div>
		@endforeach
	</div>
</div>
