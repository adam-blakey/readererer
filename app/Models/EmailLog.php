<?php

namespace App\Models;

use App\Enums\EmailStatus;
use App\Mail\AttendanceChangedMail;
use App\Mail\AttendanceListMail;
use App\Mail\RosterChangedMail;
use App\Mail\SetupReminderMail;
use App\Mail\VanDriverDatesChangedMail;
use App\Mail\VanDriverReminderMail;
use App\Traits\Searchable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Mail\Mailable;
use SDamian\Larasort\AutoSortable;

class EmailLog extends Model
{
    use AutoSortable;
    use Searchable;

    public array $searchable = ['subject'];

    public array $sortables = ['created_at', 'subject', 'status'];

    protected $fillable = [
        'term_date_id',
        'mailable_class',
        'mailable_args',
        'subject',
        'html_path',
        'status',
        'error_message',
    ];

    protected $casts = [
        'mailable_args' => 'array',
        'status' => EmailStatus::class,
    ];

    public const TYPE_LABELS = [
        AttendanceListMail::class => 'Attendance list',
        AttendanceChangedMail::class => 'Attendance changed',
        SetupReminderMail::class => 'Setup-group reminder',
        VanDriverReminderMail::class => 'Van-driver reminder',
        RosterChangedMail::class => 'Setup groups/driver changed',
        VanDriverDatesChangedMail::class => 'Van driver dates changed',
    ];

    #[Scope]
    protected function newestOrSorted(Builder $query): void
    {
        $query->when(
            in_array(request()->orderby, $this->sortables),
            fn (Builder $query) => $query->autosort(),
            fn (Builder $query) => $query->latest(),
        );
    }

    public function getTypeLabelAttribute(): string
    {
        return isset(self::TYPE_LABELS[$this->mailable_class])
            ? __(self::TYPE_LABELS[$this->mailable_class])
            : class_basename($this->mailable_class);
    }

    /** Whether the email reached anyone: the one rule for "already sent", so a partly failed send counts and a pending one does not. */
    public function wasDelivered(): bool
    {
        return $this->recipients->contains('status', EmailStatus::Sent);
    }

    /** Recipients whose copy failed and whom no later send of this email for the date has reached, who a resend should reach. */
    public function failedRecipients(): HasMany
    {
        return $this->recipients()
            ->where('status', EmailStatus::Failed)
            ->whereNotIn('user_id', EmailRecipient::select('user_id')
                ->whereNotNull('user_id')
                ->where('status', EmailStatus::Sent)
                ->whereHas('emailLog', fn (Builder $query) => $query
                    ->where('id', '>', $this->id)
                    ->where('mailable_class', $this->mailable_class)
                    ->where('term_date_id', $this->term_date_id)));
    }

    /** The message for a send that ended with this log, warning when some recipients were not reached. */
    public function sentMessage(string $message): array
    {
        $failed = $this->failedRecipients()->count();

        return $failed
            ? ['warning', $message.' '.trans_choice(':count recipient could not be emailed. Use “Resend to failed recipients” under the emails sent to try again.|:count recipients could not be emailed. Use “Resend to failed recipients” under the emails sent to try again.', $failed)]
            : ['status', $message];
    }

    /** A fresh mailable of this type, or null for types that cannot be rebuilt from the date alone. */
    public function resendableMailable(?User $recipient = null): ?Mailable
    {
        $termDate = $this->termDate;

        return match (true) {
            $termDate === null => null,
            $this->mailable_class === AttendanceListMail::class => new AttendanceListMail($termDate, $recipient),
            $this->mailable_class === SetupReminderMail::class && $termDate->setup_group !== null => new SetupReminderMail($termDate, $termDate->setup_group),
            $this->mailable_class === VanDriverReminderMail::class && $termDate->inferred_van_driver !== null => new VanDriverReminderMail($termDate, $termDate->inferred_van_driver),
            default => null,
        };
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(EmailRecipient::class);
    }

    public function termDate(): BelongsTo
    {
        return $this->belongsTo(TermDate::class);
    }
}
