<?php

namespace App\Models;

use App\Casts\Encrypted;
use App\Enums\UserRole;
use App\Features\ApproveClaimedDetails;
use App\Features\MembershipDates;
use App\Features\SeatingChecks;
use App\Support\UnreadableDate;
use App\Traits\HasImage;
use App\Traits\Searchable;
use App\Traits\ToleratesCorruption;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon as SupportCarbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Laravel\Pennant\Feature;
use PragmaRX\Google2FA\Google2FA;
use SDamian\Larasort\AutoSortable;

class User extends Authenticatable
{
    use AutoSortable, HasFactory, HasImage, Notifiable, SoftDeletes;
    use Searchable;
    use ToleratesCorruption;

    public array $searchable = ['first_name', 'last_name', 'username', 'email'];

    /** The fields an admin can choose to show on the settings page, each with the attributes it covers. */
    public const OPTIONAL_FIELDS = [
        'phone_number' => ['phone_number'],
        'address' => ['address_line1', 'address_line2', 'address_city', 'address_post_code'],
        'emergency_contact' => [
            'emergency_contact_name',
            'emergency_contact_number',
            'emergency_contact_relationship',
            'emergency_contact_address_line1',
            'emergency_contact_address_line2',
            'emergency_contact_address_city',
            'emergency_contact_address_post_code',
        ],
        'date_of_birth' => ['date_of_birth', 'is_over_18'],
        'has_photo_permission' => ['has_photo_permission'],
        'is_gift_aiding_subs' => ['is_gift_aiding_subs'],
    ];

    protected $visible = [
        'image',
        'name',
        'first_name',
        'last_name',
        'username',
        'email',
        'role',
        'setup_groups',
        'van_driver_groups',
        'ensembles',
        'created_at',
        'updated_at',
    ];

    public array $sortables = [
        'first_name',
        'last_name',
        'username',
        'email',
        'role',
        'last_login_at',
        'created_at',
        'updated_at',
    ];

    /** @return array<int, string> */
    public static function shownFields(): array
    {
        return Arr::flatten(Arr::only(self::OPTIONAL_FIELDS, config('app.readererer_shown_user_fields')));
    }

    /** @return array<int, string> */
    public static function hiddenFields(): array
    {
        return Arr::flatten(Arr::except(self::OPTIONAL_FIELDS, config('app.readererer_shown_user_fields')));
    }

    public function getVisible(): array
    {
        $visible = array_merge($this->visible, self::shownFields());

        $hidden = [
            ...(config('app.readererer_setup_groups') ? [] : ['setup_groups', 'van_driver_groups']),
            ...(config('app.readererer_van_drivers') ? [] : ['van_driver_groups']),
        ];

        $visible[] = 'two_factor_enabled';

        return array_values(array_diff($visible, $hidden));
    }

    public function attendances()
    {
        return $this->hasMany(Attendance::class);
    }

    public function latestAttendanceFor(TermDate $termDate, ?Ensemble $ensemble = null): ?Attendance
    {
        return self::latestAttendances($this->attendances)['dates'][$termDate->id][$ensemble?->id ?? 'any'] ?? null;
    }

    /** When the loaded attendances last changed for the ensemble. */
    public function lastAttendanceUpdateIn(Ensemble $ensemble): ?SupportCarbon
    {
        return (self::latestAttendances($this->attendances)['ensembles'][$ensemble->id] ?? null)?->created_at;
    }

    /** The latest of the loaded attendances by date and ensemble, built once per collection because a poll asks for every cell. */
    private static function latestAttendances(EloquentCollection $attendances): array
    {
        static $cache = new \WeakMap;

        if (($cache[$attendances]['count'] ?? null) !== $attendances->count()) {
            $latest = ['dates' => [], 'ensembles' => []];

            // Sorting on the stored Y-m-d H:i:s strings skips a Carbon cast per comparison.
            foreach ($attendances->sortByDesc(fn (Attendance $attendance) => [$attendance->getAttributes()['created_at'] ?? null, $attendance->id]) as $attendance) {
                $latest['dates'][$attendance->term_date_id][$attendance->ensemble_id] ??= $attendance;
                $latest['dates'][$attendance->term_date_id]['any'] ??= $attendance;
                $latest['ensembles'][$attendance->ensemble_id] ??= $attendance;
            }

            $cache[$attendances] = ['count' => $attendances->count(), 'latest' => $latest];
        }

        return $cache[$attendances]['latest'];
    }

    /** The ensembles the user is in or is due to join; ended memberships are only in memberships(). */
    public function ensembles()
    {
        return $this->belongsToMany(Ensemble::class, 'user_ensemble')
            ->using(UserEnsemble::class)
            ->withPivot('id', 'instrument_family_id', 'seat_column', 'seat_row', 'starts_on', 'ends_on')
            ->where(UserEnsemble::heldBetween(today()));
    }

    /** Every period the user has spent, or is due to spend, in an ensemble. */
    public function memberships(): HasMany
    {
        return $this->hasMany(UserEnsemble::class);
    }

    /** Archives the user, turning off two-factor login, ending their sessions and making today the last day of each membership under way. One due to start later is left as it is. */
    public function archive(): void
    {
        DB::transaction(function () {
            $this->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_last_timestep' => null])->save();
            $this->endSessions();

            if (Feature::active(MembershipDates::class)) {
                $this->memberships()->where(UserEnsemble::heldBetween(today(), today()))->get()->each->update(['ends_on' => today()]);
            }

            $this->delete();
        });
    }

    /** Restores the user and the memberships that archiving ended: as they were on the same day, otherwise as new ones starting today. */
    public function unarchive(): void
    {
        $archived_on = $this->deleted_at;
        $this->restore();

        if ($archived_on === null) {
            return;
        }

        foreach ($this->memberships()->whereDate('ends_on', $archived_on)->get() as $membership) {
            $membership = $archived_on->isToday() ? $membership : $membership->replicate()->fill(['starts_on' => today()]);
            $membership->ends_on = null;

            if (! $membership->clashes()) {
                $membership->save();
            }
        }
    }

    /** Names whoever else has one of the user's seats, or null when nobody does. */
    public function seatClashWarning(): ?string
    {
        if (! Feature::active(SeatingChecks::class)) {
            return null;
        }

        return $this->ensembles()->with('users')->get()
            ->flatMap(fn (Ensemble $ensemble) => $ensemble->seatProblems()['clashes']
                ->filter(fn (Collection $members) => $members->contains('id', $this->id))
                ->map(fn (Collection $members, string $seat) => __('Seat :seat in :ensemble is also taken by :names. Change it on the seating plan.', [
                    'seat' => $seat,
                    'ensemble' => $ensemble->name,
                    'names' => $members->where('id', '!=', $this->id)->pluck('name')->join(', ', ' '.__('and').' '),
                ]))
                ->values())
            ->join(' ') ?: null;
    }

    /** Whether the user was, is or will be in the ensemble on a "Y-m-d" day. */
    public function isMemberOn(Ensemble $ensemble, string $day): bool
    {
        return $this->memberships->contains(fn (UserEnsemble $membership) => $membership->ensemble_id === $ensemble->id && $membership->covers($day));
    }

    public function van_driver_groups()
    {
        return $this->belongsToMany(SetupGroup::class, 'setup_group_van_driver', 'user_id', 'setup_group_id');
    }

    #[Scope]
    protected function withoutSharedLogins(Builder $query): void
    {
        $query->where('role', '!=', UserRole::Ensemble);
    }

    public function setup_groups()
    {
        return $this->belongsToMany(SetupGroup::class)->withTimestamps()->orderBy('week')->orderBy('name');
    }

    /** @var array<int, string> */
    protected $fillable = [
        'first_name',
        'last_name',
        'username',
        'email',
        'password',
        'image',
        'role',
        'setup_groups',
        'phone_number',
        'address_line1',
        'address_line2',
        'address_city',
        'address_post_code',
        'emergency_contact_name',
        'emergency_contact_number',
        'emergency_contact_relationship',
        'emergency_contact_address_line1',
        'emergency_contact_address_line2',
        'emergency_contact_address_city',
        'emergency_contact_address_post_code',
        'date_of_birth',
        'has_photo_permission',
        'is_gift_aiding_subs',
    ];

    /** @var array<int, string> */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /** @return array<string, string> */
    public function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
            'phone_number' => Encrypted::class,
            'address_line1' => Encrypted::class,
            'address_line2' => Encrypted::class,
            'address_city' => Encrypted::class,
            'address_post_code' => Encrypted::class,
            'emergency_contact_name' => Encrypted::class,
            'emergency_contact_number' => Encrypted::class,
            'emergency_contact_relationship' => Encrypted::class,
            'emergency_contact_address_line1' => Encrypted::class,
            'emergency_contact_address_line2' => Encrypted::class,
            'emergency_contact_address_city' => Encrypted::class,
            'emergency_contact_address_post_code' => Encrypted::class,
            'date_of_birth' => Encrypted::class.':date',
            'member_since' => 'date',
            'membership_expires_on' => 'date',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
            'is_over_18' => 'boolean',
            'must_change_password' => 'boolean',
            'details_locked' => 'boolean',
            'last_login_at' => 'datetime',
            'has_photo_permission' => 'boolean',
            'is_gift_aiding_subs' => 'boolean',
            'settings' => 'array',
            'two_factor_secret' => 'encrypted',
            'two_factor_recovery_codes' => 'encrypted:array',
            'two_factor_last_timestep' => 'integer',
            'two_factor_enabled' => 'boolean',
        ];
    }

    /** Whether the account was claimed with a typed email address that no admin has checked, so whoever holds it may not be the member. */
    public function awaitsDetailsApproval(): bool
    {
        return $this->details_locked && Feature::for($this)->active(ApproveClaimedDetails::class);
    }

    public function hasTwoFactor(): bool
    {
        // Reads the stored value, because a corrupted one reads as null and login would then skip the two-factor check.
        return ($this->attributes['two_factor_secret'] ?? null) !== null;
    }

    public function getTwoFactorEnabledAttribute(): bool
    {
        return $this->hasTwoFactor();
    }

    /** A current code from the authenticator app, or an unused recovery code, which is then used up. */
    public function verifyTwoFactorCode(string $code): bool
    {
        $code = preg_replace('/\s+/', '', $code);

        $key = 'two-factor-failures|'.$this->id;

        if (RateLimiter::tooManyAttempts($key, 20)) {
            Log::warning('Two-factor attempts limit reached', ['user_id' => $this->id]);

            return false;
        }

        if ($this->hasTwoFactor() && preg_match('/^\d{6}$/', $code)) {
            $timestep = rescue(fn () => app(Google2FA::class)->verifyKeyNewer($this->two_factor_secret, $code, $this->two_factor_last_timestep ?? 0), false);

            if ($timestep === false) {
                RateLimiter::hit($key, 3600);

                return false;
            }

            $this->forceFill(['two_factor_last_timestep' => $timestep])->save();

            return true;
        }

        $recovery_codes = $this->two_factor_recovery_codes ?? [];
        $index = array_search(Str::lower($code), $recovery_codes, true);

        if ($index === false) {
            RateLimiter::hit($key, 3600);

            return false;
        }

        unset($recovery_codes[$index]);
        Log::notice('Two-factor recovery code used', ['user_id' => $this->id, 'remaining' => count($recovery_codes)]);
        $this->forceFill(['two_factor_recovery_codes' => array_values($recovery_codes)])->save();

        return true;
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings, $key, $default);
    }

    public function putSetting(string $key, mixed $value): void
    {
        $settings = $this->settings ?? [];
        data_set($settings, $key, $value);
        $this->forceFill(['settings' => $settings])->save();
    }

    /**
     * A unique dotted-slug username: "john.smith", then "john.smith.2", ...
     * Soft-deleted users count too, as their rows still hold the unique value.
     */
    public function endSessions(?string $except = null): void
    {
        $this->forceFill(['remember_token' => Str::random(60)])->save();

        // shortcut: only database sessions are ended, switch to the auth.session middleware if another driver is used.
        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))->table(config('session.table'))
                ->where('user_id', $this->id)
                ->when($except, fn ($query) => $query->where('id', '!=', $except))
                ->delete();
        }
    }

    public static function generateUniqueUsername(string $firstName, string $lastName): string
    {
        $base = Str::slug($firstName.' '.$lastName, '.') ?: 'member';
        $username = $base;
        $suffix = 1;

        while (static::withTrashed()->where('username', $username)->exists()) {
            $suffix++;
            $username = $base.'.'.$suffix;
        }

        return $username;
    }

    public function getInitialsAttribute(): string
    {
        return mb_substr($this->first_name, 0, 1).mb_substr($this->last_name, 0, 1);
    }

    public function getRoleDescriptionAttribute(): string
    {
        return $this->role?->label() ?? __('Unknown');
    }

    public function getFullAddressAttribute(): string
    {
        $address = [];

        if ($this->address_line1) {
            $address[] = $this->address_line1;
        }

        if ($this->address_line2) {
            $address[] = $this->address_line2;
        }

        if ($this->address_city) {
            $address[] = $this->address_city;
        }

        if ($this->address_post_code) {
            $address[] = $this->address_post_code;
        }

        return implode(', ', $address);
    }

    public function getIsOver18Attribute(): bool
    {
        if ($this->date_of_birth === null || $this->date_of_birth instanceof UnreadableDate) {
            return false;
        }

        return $this->date_of_birth->diffInYears(SupportCarbon::now()) >= 18;
    }

    public function getEmergencyContactDetailsAttribute(): string
    {
        $contact_details = [];

        if ($this->emergency_contact_name) {
            $contact_details[] = $this->emergency_contact_name;
        }

        if ($this->emergency_contact_number) {
            $contact_details[] = $this->emergency_contact_number;
        }

        if ($this->emergency_contact_relationship) {
            $contact_details[] = $this->emergency_contact_relationship;
        }

        if ($this->emergency_contact_address_line1) {
            $contact_details[] = $this->emergency_contact_address_line1;
        }

        if ($this->emergency_contact_address_line2) {
            $contact_details[] = $this->emergency_contact_address_line2;
        }

        if ($this->emergency_contact_address_city) {
            $contact_details[] = $this->emergency_contact_address_city;
        }

        if ($this->emergency_contact_address_post_code) {
            $contact_details[] = $this->emergency_contact_address_post_code;
        }

        return implode(', ', $contact_details);
    }

    public function getNameAttribute(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }

    /** "Adam Blakey" becomes "Adam B", and each part of a longer surname keeps its initial: "van der Berg" becomes "v d B". */
    public function getAbbreviatedNameAttribute(): string
    {
        return trim($this->first_name.' '.preg_replace('/(\p{L})\p{L}*/u', '$1', (string) $this->last_name));
    }

    public function getFirstNameInitialAttribute(): string
    {
        return mb_substr($this->first_name, 0, 1);
    }

    public function getLastNameInitialAttribute(): string
    {
        return mb_substr($this->last_name, 0, 1);
    }

    public function membership($ensemble): string
    {
        $pivot = $this->relationLoaded('pivot') && $this->pivot->ensemble_id == $ensemble->id
            ? $this->pivot
            : $this->ensembles->firstWhere('id', $ensemble->id)?->pivot;
        if (! $pivot) {
            return __('Not a member');
        }

        $instrument_name = $pivot->instrumentFamily?->name ?? '';
        $seat_name = $pivot->seat_row.$pivot->seat_column;

        if (! $instrument_name && ! $seat_name) {
            return __('No membership information');
        } elseif ($instrument_name && ! $seat_name) {
            return $instrument_name;
        } elseif (! $instrument_name && $seat_name) {
            return $seat_name;
        }

        return $seat_name.' in '.$instrument_name;
    }
}
