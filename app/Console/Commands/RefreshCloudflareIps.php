<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class RefreshCloudflareIps extends Command
{
    protected $signature = 'cloudflare:refresh-ips';

    protected $description = 'Fetch Cloudflare\'s published IP ranges for TRUSTED_PROXIES=cloudflare (runs during optimize and daily)';

    public function handle(): int
    {
        if (! config('trustedproxy.cloudflare')) {
            return self::SUCCESS;
        }

        try {
            $result = Http::timeout(10)->get('https://api.cloudflare.com/client/v4/ips')->throw()->json('result');
            $ranges = [...($result['ipv4_cidrs'] ?? []), ...($result['ipv6_cidrs'] ?? [])];
        } catch (Throwable $e) {
            return $this->keepCurrent('request failed: '.$e->getMessage());
        }

        if ($ranges === [] || count($ranges) > 100 || array_filter($ranges, fn ($range) => ! $this->isNarrowRange($range)) !== []) {
            return $this->keepCurrent('unexpected response');
        }

        $file = config('trustedproxy.cloudflare_ranges_file');
        $contents = '<?php return '.var_export(array_values($ranges), true).';'.PHP_EOL;

        if (is_file($file) && file_get_contents($file) === $contents) {
            return self::SUCCESS;
        }

        file_put_contents($file.'.tmp', $contents);
        rename($file.'.tmp', $file);

        if ($this->laravel->configurationIsCached()) {
            $this->callSilently('config:cache');
        }

        $this->info('Cloudflare IP ranges saved: '.count($ranges));

        return self::SUCCESS;
    }

    private function isNarrowRange(mixed $range): bool
    {
        if (! is_string($range) || ! preg_match('#^([0-9a-f.:]+)/(\d{1,3})$#i', $range, $parts)) {
            return false;
        }

        if (filter_var($parts[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $parts[2] >= 8 && $parts[2] <= 32;
        }

        return filter_var($parts[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) && $parts[2] >= 16 && $parts[2] <= 128;
    }

    private function keepCurrent(string $reason): int
    {
        Log::warning('Cloudflare IP ranges not refreshed', ['reason' => $reason]);
        $this->warn("Cloudflare IP ranges not refreshed ({$reason}); keeping the current list.");

        return self::SUCCESS;
    }
}
