<?php

namespace App\Console\Commands;

use App\Models\MembermojoRun;
use App\Services\MembermojoClient;
use App\Services\MembermojoException;
use App\Services\MembermojoImporter;
use App\Settings\GeneralSettings;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Validation\ValidationException;
use Throwable;

class SyncMembermojo extends Command
{
    protected $signature = 'membermojo:sync';

    protected $description = 'Download the members list from Membermojo and import it';

    public function handle(MembermojoClient $client, GeneralSettings $settings): int
    {
        if (! MembermojoClient::configured()) {
            return self::SUCCESS;
        }

        try {
            $rows = MembermojoImporter::parse($client->download());
            $report = (new MembermojoImporter($rows, (bool) config('services.membermojo.overwrite')))->import();
            $status = ['ok' => true, 'counts' => $report['counts'], 'warnings' => $report['warnings'], 'leavers' => $report['leavers'], 'links' => $report['links']];
            MembermojoRun::finished(MembermojoRun::DOWNLOAD, $report);
        } catch (Throwable $e) {
            $status = ['ok' => false, 'error' => match (true) {
                $e instanceof MembermojoException, $e instanceof ValidationException => $e->getMessage(),
                $e instanceof ConnectionException => __('Membermojo could not be reached.'),
                default => __('Something went wrong during the import. The application log has the details.'),
            }];
            MembermojoRun::failed(MembermojoRun::DOWNLOAD, $status['error'], $e);

            if (! $e instanceof MembermojoException && ! $e instanceof ConnectionException) {
                report($e);
            }
        }

        // Saving writes every setting, so reload any an admin changed during the import.
        $settings->refresh();
        $settings->membermojo_status = $status + ['at' => now()->toIso8601String()];
        $settings->save();

        return $status['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
