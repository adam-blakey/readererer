<?php

namespace App\Models;

use App\Traits\ToleratesCorruption;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One Membermojo import, kept and logged with IDs, counts and field names only, never names or other personal data.
 */
class MembermojoRun extends Model
{
    use ToleratesCorruption;

    public const string UPLOAD = 'upload';

    public const string DOWNLOAD = 'download';

    protected $fillable = ['source', 'user_id', 'error', 'report'];

    protected $casts = ['report' => 'array'];

    public static function finished(string $source, array $report): void
    {
        $report = Arr::only($report, ['options', 'counts', 'changes', 'issues']);

        Log::info('Membermojo import finished', ['source' => $source] + $report);
        self::query()->create(['source' => $source, 'user_id' => auth()->id(), 'report' => $report]);
    }

    public static function failed(string $source, string $error, Throwable $exception): void
    {
        Log::error('Membermojo import failed', ['source' => $source, 'reason' => $error, 'exception' => $exception::class]);
        self::query()->create(['source' => $source, 'user_id' => auth()->id(), 'error' => $error]);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
