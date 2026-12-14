@props(['logs'])

<x-layout>
	<div class="container-xl">
		<x-card-row>
			<div class="col-md-12">
				<x-card>
					<form method="GET" action="{{ url()->current() }}" class="card-body border-bottom py-3">
						<x-forms.search-input />
					</form>
					<x-notifications.table :$logs sortable />
				</x-card>
			</div>
		</x-card-row>
		<x-per-page-select :paginator="$logs" />
		{{ $logs->links() }}
	</div>
</x-layout>
