<footer class="footer footer-transparent d-print-none">
	<div class="container-xl">
		<div class="flex-row-reverse text-center row align-items-center">
			<div class="col-lg-auto ms-lg-auto">
				<ul class="mb-0 list-inline list-inline-dots">
					<li class="list-inline-item"><a class="link-secondary" href="https://tabler.io" target="_blank">{{ __('Styled by Tabler') }}</a></li>
					<li class="list-inline-item"><a class="link-secondary" href="https://github.com/adam-blakey/readererer" rel="noopener" target="_blank">{{ __('Source code') }}</a></li>
				</ul>
			</div>
			<div class="mt-3 col-12 col-lg-auto mt-lg-0">
				<ul class="mb-0 list-inline list-inline-dots">
					<li class="list-inline-item">
						{!! __('Copyright &copy; 2024–:year :author. All rights reserved.', ['year' => date('Y'), 'author' => '<a class="link-secondary" href="https://adam.blakey.family" target="_blank">Adam Blakey</a>']) !!}
					</li>
					@if (auth()->user()?->role->value >= \App\Enums\UserRole::Moderator->value)
					<li class="list-inline-item">
						@php
							$version = ltrim(config('app.version'), 'v');
							$versionUrl = preg_match('/\+pr(\d+)$/', $version, $pullRequest)
								? "https://github.com/adam-blakey/readererer/pull/{$pullRequest[1]}"
								: 'https://github.com/adam-blakey/readererer/releases/tag/v'.strtok($version, '-+');
						@endphp
						<a class="link-secondary" href="{{ $versionUrl }}" rel="noopener" target="_blank">v{{ $version }}</a>
					</li>
					@endif
				</ul>
			</div>
		</div>
	</div>
</footer>
