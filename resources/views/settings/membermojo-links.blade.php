<div class="card mb-3">
	<div class="card-header">
		<h2 class="card-title">{{ __('Moderators and admins to link') }}</h2>
	</div>
	<div class="card-body">
		<p class="text-secondary mb-0">{{ __('These have the same email address as a Membermojo member, and are only linked if you approve it. Once linked, imports update their details like any other member\'s, but never their role, password or email address.') }}</p>
	</div>
	<div class="table-responsive">
		<table class="table table-vcenter card-table">
			<thead>
				<tr>
					<th>{{ __('User') }}</th>
					<th>{{ __('Role') }}</th>
					<th>{{ __('Membermojo member') }}</th>
					<th class="w-1"></th>
				</tr>
			</thead>
			<tbody>
				@foreach ($links as $link)
					<tr>
						<td><x-clickable-model :model="$link['user']" /></td>
						<td>{{ $link['user']->role->label() }}</td>
						<td>
							{{ $link['name'] }}
							<div class="text-secondary small">{{ __('Membermojo member :id', ['id' => $link['id']]) }}</div>
						</td>
						<td>
							<form action="{{ route('settings.membermojo.link') }}" data-confirm="{{ __('Link :user to Membermojo member :name (:id)?', ['user' => $link['user']->name, 'name' => $link['name'], 'id' => $link['id']]) }}" method="POST">
								@csrf
								<input name="membermojo_id" type="hidden" value="{{ $link['id'] }}">
								<button aria-label="{{ __('Link :name', ['name' => $link['user']->name]) }}" class="btn" type="submit">{{ __('Link') }}</button>
							</form>
						</td>
					</tr>
				@endforeach
			</tbody>
		</table>
	</div>
</div>
