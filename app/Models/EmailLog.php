<?php

namespace App\Models;

use App\Enums\EmailLinkType;
use App\Enums\EmailStatus;
use App\Mail\AttendanceChangedMail;
use App\Mail\AttendanceListMail;
use App\Mail\RosterChangedMail;
use App\Mail\SetupReminderMail;
use App\Mail\VanDriverDatesChangedMail;
use App\Mail\VanDriverReminderMail;
use App\Notifications\EmailChange;
use App\Notifications\EmailLink;
use App\Traits\Searchable;
use App\Traits\ToleratesCorruption;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Log;
use SDamian\Larasort\AutoSortable;

class EmailLog extends Model
{
    use AutoSortable;
    use Searchable;
    use ToleratesCorruption;

    public array $searchable = ['subject'];

    public array $sortables = ['created_at', 'subject', 'status'];

    protected $fillable = [
        'term_date_id',
        'mailable_class',
        'mailable_args',
        'subject',
        'status',
    ];

    protected $casts = [
        'mailable_args' => 'array',
        'status' => EmailStatus::class,
    ];

    public const array TYPE_LABELS = [
        AttendanceListMail::class => 'Attendance list',
        AttendanceChangedMail::class => 'Attendance changed',
        SetupReminderMail::class => 'Setup-group reminder',
        VanDriverReminderMail::class => 'Van-driver reminder',
        RosterChangedMail::class => 'Setup groups/driver changed',
        VanDriverDatesChangedMail::class => 'Van driver dates changed',
        EmailChange::class => 'Email address change',
        VerifyEmail::class => 'Email verification',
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
        if ($this->mailable_class === EmailLink::class) {
            return match ($this->mailable_args['type'] ?? null) {
                EmailLinkType::ResetPassword->name => __('Password reset'),
                EmailLinkType::LoginLink->name => __('Login link'),
                default => class_basename($this->mailable_class),
            };
        }

        return isset(self::TYPE_LABELS[$this->mailable_class])
            ? __(self::TYPE_LABELS[$this->mailable_class])
            : class_basename($this->mailable_class);
    }

    /** Whether the email reached anyone: the one rule for "already sent", so a partly failed send counts and a pending one does not. */
    public function wasDelivered(): bool
    {
        return $this->recipients->contains('status', EmailStatus::Sent);
    }

    /** Settles the status once no copy is waiting to be sent. */
    public function finishSending(): void
    {
        if ($this->recipients()->where('status', EmailStatus::Pending)->exists()) {
            return;
        }

        $this->update(['status' => $this->recipients()->where('status', EmailStatus::Failed)->exists() ? EmailStatus::Failed : EmailStatus::Sent]);

        Log::info('Finished sending notification email.', ['email_log_id' => $this->id, 'status' => $this->status->name]);
    }

    /**
     * Recipients whose copy failed and whom no later send of this email for the date has reached or is about to, who a resend should reach.
     *
     * @return HasMany<EmailRecipient, $this>
     */
    public function failedRecipients(): HasMany
    {
        return $this->recipients()
            ->where('status', EmailStatus::Failed)
            ->whereNotIn('user_id', EmailRecipient::select('user_id')
                ->whereNotNull('user_id')
                ->whereIn('status', [EmailStatus::Sent, EmailStatus::Pending])
                ->whereHas('emailLog', fn (Builder $query) => $query
                    ->where('id', '>', $this->id)
                    ->where('mailable_class', $this->mailable_class)
                    ->where('term_date_id', $this->term_date_id)));
    }

    /** A fresh mailable of this type, or null for types that cannot be rebuilt from the date alone. */
    public function resendableMailable(?User $recipient = null): ?Mailable
    {
        $termDate = $this->termDate;

        if ($termDate === null) {
            return null;
        }

        return match (true) {
            $this->mailable_class === AttendanceListMail::class => ($ensemble = Ensemble::find($this->mailable_args['ensemble_id'] ?? null))
                ? new AttendanceListMail($termDate, $ensemble, $recipient)
                : null,
            $this->mailable_class === SetupReminderMail::class && $termDate->setup_group !== null => new SetupReminderMail($termDate, $termDate->setup_group),
            $this->mailable_class === VanDriverReminderMail::class && $termDate->inferred_van_driver !== null => new VanDriverReminderMail($termDate, $termDate->inferred_van_driver),
            default => null,
        };
    }

    /** @return HasMany<EmailRecipient, $this> */
    public function recipients(): HasMany
    {
        return $this->hasMany(EmailRecipient::class);
    }

    /** @return BelongsTo<TermDate, $this> */
    public function termDate(): BelongsTo
    {
        return $this->belongsTo(TermDate::class);
    }
}
