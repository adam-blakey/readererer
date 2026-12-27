<?php

namespace App\Http\Controllers;

use App\Services\PollererImporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

class PollererImportController extends Controller
{
    public function create(Request $request): View
    {
        return view('settings.import', [
            'page_name' => __('Import from Pollererer'),
            'preview' => $request->session()->get('pollererer_import.report'),
            'summary' => $request->session()->get('pollererer_import_summary'),
            'site_is_empty' => PollererImporter::siteIsEmpty(),
        ]);
    }

    public function preview(Request $request): RedirectResponse
    {
        $request->validate(['export' => ['required', 'file']]);
        $this->ensureSiteIsEmpty();

        $export = PollererImporter::parse($request->file('export')->get());

        $this->forgetPendingImport($request);
        $report = new PollererImporter($export, $request->user())->preview();
        $path = $request->file('export')->store('imports', 'local');
        $request->session()->put('pollererer_import', ['path' => $path, 'report' => $report]);

        return redirect()->route('settings.import');
    }

    public function store(Request $request): RedirectResponse
    {
        $pending = $request->session()->get('pollererer_import');

        if (! $pending || ! Storage::disk('local')->exists($pending['path'])) {
            throw ValidationException::withMessages(['export' => __('Upload the export again.')]);
        }

        $request->validate(
            ['keep_clock_times' => $pending['report']['timezone_warning'] ? ['required', 'boolean'] : []],
            ['keep_clock_times.required' => __('Choose how to import the times.')]
        );
        $this->ensureSiteIsEmpty();

        try {
            $export = PollererImporter::parse(Storage::disk('local')->get($pending['path']));
            $summary = new PollererImporter($export, $request->user(), $request->boolean('keep_clock_times'))->import();
            Log::info('Pollererer import finished', ['counts' => $summary['counts'], 'warnings' => count($summary['warnings'])]);
        } catch (Throwable $e) {
            Log::error('Pollererer import failed', ['exception' => $e::class]);

            throw $e;
        } finally {
            $this->forgetPendingImport($request);
        }

        return redirect()->route('settings.import')->with('pollererer_import_summary', $summary);
    }

    private function ensureSiteIsEmpty(): void
    {
        if (! PollererImporter::siteIsEmpty()) {
            throw ValidationException::withMessages(['export' => __('Pollererer data can only be imported into a site with no ensembles, terms, dates or attendance.')]);
        }
    }

    private function forgetPendingImport(Request $request): void
    {
        if ($path = $request->session()->pull('pollererer_import.path')) {
            Storage::disk('local')->delete($path);
        }

        $request->session()->forget('pollererer_import');
    }
}
