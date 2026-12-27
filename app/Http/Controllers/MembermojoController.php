<?php

namespace App\Http\Controllers;

use App\Features\MembermojoHistory;
use App\Features\MembermojoStaffLinks;
use App\Models\MembermojoRun;
use App\Models\User;
use App\Services\MembermojoClient;
use App\Services\MembermojoException;
use App\Services\MembermojoImporter;
use App\Settings\GeneralSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Laravel\Pennant\Feature;
use Throwable;

class MembermojoController extends Controller
{
    private const int HISTORY = 30;

    public function create(Request $request, GeneralSettings $settings): View
    {
        $runs = Feature::active(MembermojoHistory::class) ? MembermojoRun::with('user')->latest('id')->limit(self::HISTORY)->get() : collect();
        $reports = $runs->pluck('report')->filter();

        return view('settings.membermojo', [
            'page_name' => __('Import from Membermojo'),
            'preview' => $request->session()->get('membermojo_import'),
            'summary' => $request->session()->get('membermojo_import_summary'),
            'configured' => MembermojoClient::configured(),
            'status' => $settings->membermojo_status,
            'links' => Feature::active(MembermojoStaffLinks::class) ? $this->links($request, $settings) : collect(),
            'runs' => $runs,
            'users' => User::withTrashed()
                ->whereIn('id', $reports->flatMap(fn (array $report) => [...$report['changes']['created'], ...array_keys($report['changes']['updated']), ...$report['changes']['archived']])->unique())
                ->orWhereIn('membermojo_id', $reports->pluck('issues')->flatten()->unique())
                ->get(),
        ]);
    }

    public function preview(Request $request): RedirectResponse
    {
        $request->validate(['export' => ['required', 'file', 'max:5120']]);

        $rows = MembermojoImporter::parse($request->file('export')->get());
        $options = ['overwrite' => $request->boolean('overwrite'), 'archive_leavers' => $request->boolean('archive_leavers')];

        $this->forgetPendingImport($request);
        $report = new MembermojoImporter($rows, $options['overwrite'], $options['archive_leavers'])->preview();
        Log::info('Membermojo import previewed', ['options' => $report['options'], 'counts' => $report['counts']]);
        $path = $request->file('export')->store('imports', 'local');
        $request->session()->put('membermojo_import', ['path' => $path, 'report' => $report] + $options);

        return redirect()->route('settings.membermojo');
    }

    public function store(Request $request): RedirectResponse
    {
        $pending = $request->session()->get('membermojo_import');

        if (! $pending || ! Storage::disk('local')->exists($pending['path'])) {
            throw ValidationException::withMessages(['export' => __('Upload the file again.')]);
        }

        try {
            $rows = MembermojoImporter::parse(Storage::disk('local')->get($pending['path']));
            $summary = new MembermojoImporter($rows, $pending['overwrite'], $pending['archive_leavers'])->import();
            MembermojoRun::finished(MembermojoRun::UPLOAD, $summary);
        } catch (Throwable $e) {
            MembermojoRun::failed(MembermojoRun::UPLOAD, __('Something went wrong during the import. The application log has the details.'), $e);

            throw $e;
        } finally {
            $this->forgetPendingImport($request);
        }

        return redirect()->route('settings.membermojo')->with('membermojo_import_summary', $summary);
    }

    public function update(Request $request, GeneralSettings $settings): RedirectResponse
    {
        $request->merge(['membermojo_time' => normalise_time($request->input('membermojo_time'))]);

        $validated = $request->validate([
            'membermojo_shortname' => ['nullable', 'required_with:membermojo_email', 'string', 'max:100', 'regex:/^[A-Za-z0-9_-]+$/'],
            'membermojo_email' => ['nullable', 'required_with:membermojo_shortname', 'email', 'max:255'],
            'membermojo_password' => ['nullable', 'string', 'max:255'],
            'membermojo_time' => ['nullable', 'date_format:H:i'],
        ]);

        $before = [$settings->membermojo_shortname, $settings->membermojo_email, $settings->membermojo_password];
        $settings->membermojo_shortname = $validated['membermojo_shortname'] ?? null;
        $settings->membermojo_email = $validated['membermojo_email'] ?? null;
        $settings->membermojo_overwrite = $request->boolean('membermojo_overwrite');
        $settings->membermojo_time = $validated['membermojo_time'] ?? null;

        if (filled($validated['membermojo_password'] ?? null)) {
            $settings->membermojo_password = $validated['membermojo_password'];
        }

        if (blank($settings->membermojo_email)) {
            $settings->membermojo_password = null;
        }

        if ($before !== [$settings->membermojo_shortname, $settings->membermojo_email, $settings->membermojo_password]) {
            $settings->membermojo_cookies = null;
            $settings->membermojo_status = null;
        }

        $settings->save();
        Log::info('Membermojo download settings saved', ['configured' => filled($settings->membermojo_password)]);

        return redirect()->route('settings.membermojo')->with('status', __('The scheduled download was saved.'));
    }

    public function sync(): RedirectResponse
    {
        Artisan::call('membermojo:sync');

        return redirect()->route('settings.membermojo');
    }

    public function verify(Request $request, MembermojoClient $client): RedirectResponse
    {
        $request->validate(
            ['verification_link' => ['required', 'url', 'starts_with:'.MembermojoClient::BASE_URL.'/']],
            ['verification_link.starts_with' => __('The link must be the one Membermojo emailed, starting :url.', ['url' => MembermojoClient::BASE_URL.'/'])]
        );

        try {
            $client->verify($request->input('verification_link'));
        } catch (MembermojoException $e) {
            throw ValidationException::withMessages(['verification_link' => $e->getMessage()]);
        }

        return $this->sync();
    }

    public function link(Request $request, GeneralSettings $settings): RedirectResponse
    {
        $link = $this->links($request, $settings)->firstWhere('id', (int) $request->input('membermojo_id'));

        if (! $link) {
            throw ValidationException::withMessages(['membermojo_id' => __('That Membermojo member can no longer be linked. Run the import again.')]);
        }

        $link['user']->forceFill(['membermojo_id' => $link['id']])->save();
        Log::info('Moderator or admin linked to Membermojo', ['linked_user_id' => $link['user']->id, 'membermojo_id' => $link['id']]);

        $pending = $request->session()->get('membermojo_import');

        if ($pending && Storage::disk('local')->exists($pending['path'])) {
            $rows = MembermojoImporter::parse(Storage::disk('local')->get($pending['path']));
            $request->session()->put('membermojo_import.report', new MembermojoImporter($rows, $pending['overwrite'], $pending['archive_leavers'])->preview());
        }

        return redirect()->route('settings.membermojo')->with('status', __(':name was linked to Membermojo. The next import will update their details.', ['name' => $link['user']->name]));
    }

    /** The links offered by the pending upload and the last download that can still be made, each with its user. */
    private function links(Request $request, GeneralSettings $settings): Collection
    {
        $links = collect([...$request->session()->get('membermojo_import.report.links', []), ...$settings->membermojo_status['links'] ?? []])->unique('id');
        $users = User::whereNull('membermojo_id')->findMany($links->pluck('user_id'))->keyBy('id');
        $taken = User::withTrashed()->whereIn('membermojo_id', $links->pluck('id'))->pluck('membermojo_id');

        return $links
            ->filter(fn (array $link) => $users->has($link['user_id']) && ! $taken->contains($link['id']))
            ->map(fn (array $link) => $link + ['user' => $users[$link['user_id']]]);
    }

    private function forgetPendingImport(Request $request): void
    {
        if ($path = $request->session()->pull('membermojo_import.path')) {
            Storage::disk('local')->delete($path);
        }

        $request->session()->forget('membermojo_import');
    }
}
