<x-card class="mt-3">
	<div class="card-body d-flex flex-wrap align-items-center gap-3">
		<div class="text-secondary">{{ __('Added by mistake? Deleting this membership leaves no record of it. If they have left, set their last day instead.') }}</div>
		<form action="{{ route('memberships.destroy', $membership) }}" class="ms-auto" data-confirm="{{ __('Delete this membership? This cannot be undone.') }}" method="POST">
			@csrf
			@method('DELETE')
			<button class="btn btn-outline-danger" type="submit"><x-icon name="trash" />{{ __('Delete membership') }}</button>
		</form>
	</div>
</x-card>
