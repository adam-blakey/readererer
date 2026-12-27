<?php

namespace App\Http\Controllers;

use App\Enums\EmailLinkType;
use App\Enums\UserRole;
use App\Features\MembershipDates;
use App\Http\Requests\EraseUserRequest;
use App\Http\Requests\StoreUserRequest;
use App\Http\Requests\UpdateUserRequest;
use App\Models\Attendance;
use App\Models\EmailRecipient;
use App\Models\Ensemble;
use App\Models\InstrumentFamily;
use App\Models\SetupGroup;
use App\Models\User;
use App\Notifications\EmailChange;
use App\Rules\UniqueEmail;
use App\Services\VanDriverRota;
use App\Support\UnreadableDate;
use App\Traits\AddsMembers;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\View\View;
use Laravel\Pennant\Feature;
use Throwable;

class UserController extends Controller
{
    use AddsMembers;

    public function __construct()
    {
        $this->authorizeResource(User::class);
    }

    public function index(): View
    {
        $query = User::withoutSharedLogins();
        $query->when(request('with_trashed'), fn ($query) => $query->withTrashed())->search(request('search'));
        $ensemble_options = Ensemble::orderBy('name')->pluck('name', 'id')->all() + ['none' => __('No ensemble')];
        $chosen = array_intersect(array_keys($ensemble_options), array_map('strval', Arr::wrap(request('ensembles'))));
        if (count($chosen) > 0 && count($chosen) < count($ensemble_options)) {
            $ensemble_ids = array_diff($chosen, ['none']);
            $query = $query->where(fn ($query) => $query
                ->when($ensemble_ids, fn ($query) => $query->whereHas('ensembles', fn ($query) => $query->whereKey($ensemble_ids)))
                ->when(in_array('none', $chosen), fn ($query) => $query->orWhereDoesntHave('ensembles')));
        }
        $users = $query->with(['ensembles', 'setup_groups', 'van_driver_groups'])->autosort()->paginate(per_page())->withQueryString();

        return view('auto-entities.index', [
            'entities' => $users,
            'page_name' => __('Users'),
            'page_subname' => __('Users overview'),
            'ensemble_filter' => $ensemble_options,
            'create_entity' => [
                'route' => 'users.create',
                'name' => __('user'),
            ],
        ]);
    }

    public function create(): View
    {
        $fields = Arr::except(get_create_fields(new User), User::hiddenFields());
        $fields['first_name']['width'] = 6;
        $fields['last_name']['width'] = 6;
        unset($fields['username'], $fields['password'], $fields['image']);
        $fields['role']['options'] = array_intersect_key($fields['role']['options'], array_flip(array_column(UserRole::assignableBy(auth()->user()), 'value')));

        if (! config('app.readererer_setup_groups')) {
            unset($fields['setup_groups']);
        }

        $choose_ensemble = ! single_ensemble();

        if ($choose_ensemble) {
            $fields['ensemble'] = [
                'label' => __('Ensemble'),
                'type' => 'class',
                'required' => false,
                'icon' => 'users-group',
                'value' => null,
                'options' => Ensemble::orderBy('name')->get(),
                'default_option' => null,
                'select_multiple' => false,
                'width' => 12,
                'help' => __('Members can play a different instrument in each ensemble, so choose one ensemble here and add them to any others from their profile afterwards.'),
            ];
        }

        if (single_ensemble() || $choose_ensemble) {
            $fields['instrument_family'] = [
                'label' => __('Instrument family'),
                'type' => 'class',
                'required' => ! $choose_ensemble,
                'icon' => 'guitar-pick',
                'value' => null,
                'options' => InstrumentFamily::orderBy('name')->get(),
                'default_option' => null,
                'select_multiple' => false,
                'width' => 12,
                'show_when' => $choose_ensemble ? ['field' => 'ensemble', 'values' => $fields['ensemble']['options']->modelKeys()] : null,
            ];

            if (Feature::active(MembershipDates::class)) {
                $fields['starts_on'] = [
                    'label' => __('Start date'),
                    'type' => 'date',
                    'required' => false,
                    'icon' => 'calendar-plus',
                    'value' => today(),
                    'width' => 12,
                    'help' => __('When they join the ensemble. Leave empty if it is not known.'),
                    'show_when' => $fields['instrument_family']['show_when'],
                ];
            }

            $seating = $choose_ensemble ? $fields['ensemble']['options']->where('seating_plan_enabled', true)->modelKeys() : null;

            if ($seating !== [] && ($choose_ensemble || single_ensemble()->seating_plan_enabled)) {
                foreach (['seat_row' => [__('Seat row'), 'A'], 'seat_column' => [__('Seat column'), '1']] as $name => [$label, $placeholder]) {
                    $fields[$name] = [
                        'label' => $label,
                        'type' => 'text',
                        'required' => false,
                        'icon' => 'armchair',
                        'value' => null,
                        'width' => 6,
                        'placeholder' => $placeholder,
                        'show_when' => $seating === null ? null : ['field' => 'ensemble', 'values' => $seating],
                    ];
                }
            }
        }

        return view('auto-entities.form', [
            'page_name' => __('Users'),
            'page_subname' => __('Create new user'),
            'update' => false,
            'fields' => $fields,
            'form_route' => route('users.store'),
        ]);
    }

    public function store(StoreUserRequest $request): RedirectResponse
    {
        $attributes = $request->validated();
        $attributes['password'] = Str::password(16);
        $setup_group_ids = Arr::pull($attributes, 'setup_groups') ?? [];
        $instrument_family_id = Arr::pull($attributes, 'instrument_family');
        $ensemble = single_ensemble() ?? Ensemble::find(Arr::pull($attributes, 'ensemble'));
        $seat = Arr::only($attributes, ['seat_row', 'seat_column']);
        $starts_on = Arr::pull($attributes, 'starts_on');
        $attributes = Arr::except($attributes, ['seat_row', 'seat_column']);

        // Someone else may take the generated username between the check and the insert.
        $user = retry(3, function () use ($attributes, $setup_group_ids, $ensemble, $instrument_family_id, $seat, $starts_on) {
            $username = User::generateUniqueUsername($attributes['first_name'], $attributes['last_name']);

            return DB::transaction(function () use ($attributes, $username, $setup_group_ids, $ensemble, $instrument_family_id, $seat, $starts_on) {
                $user = User::create($attributes + ['username' => $username]);
                $user->setup_groups()->sync($setup_group_ids);
                $user->must_change_password = true;
                $user->save();

                if ($ensemble) {
                    $user->ensembles()->attach($ensemble, ['instrument_family_id' => $instrument_family_id, 'starts_on' => $starts_on] + ($ensemble->seating_plan_enabled ? $seat : []));
                }

                return $user;
            });
        }, when: fn (Throwable $exception) => $exception instanceof UniqueConstraintViolationException);

        return to_route('users.show', $user)->with('status', __('Record created.'))->with('warning', $user->seatClashWarning());
    }

    public function edit(User $user): View
    {
        $user->load(['ensembles', 'setup_groups']);

        $instrumentFamilies = InstrumentFamily::whereIn(
            'id', $user->ensembles->pluck('pivot.instrument_family_id')->unique()
        )->get()->keyBy('id');

        return view('users.edit', [
            'user' => $user,
            'roles' => UserRole::assignableBy(auth()->user()),
            'setupGroups' => SetupGroup::orderBy('name')->get(),
            'ensembles' => Ensemble::orderBy('name')->get(),
            'allInstrumentFamilies' => InstrumentFamily::orderBy('name')->get(),
            'instrumentFamilies' => $instrumentFamilies,
            'page_name' => __('Edit :name', ['name' => $user->name]),
        ]);
    }

    public function update(UpdateUserRequest $request, User $user): RedirectResponse
    {
        $attributes = $request->validated();
        $role = $user->role;
        $changes_setup_groups = $request->user()->can('manage', $user);
        $setup_group_ids = Arr::pull($attributes, 'setup_groups') ?? [];
        $status = null;
        $warning = null;

        if ($request->user()->is($user) && filled($attributes['email'] ?? null) && mb_strtolower($attributes['email']) !== mb_strtolower((string) $user->email)) {
            $email = Arr::pull($attributes, 'email');
            if ($this->sent(Notification::route('mail', $email), new EmailChange($user, $email))) {
                if (filled($user->email)) {
                    $this->sent($user, new EmailChange($user, $email));
                }
                Log::notice('User email change requested', ['user_id' => $user->id]);
                $status = __('We have emailed a link to :email. Your email address will change once you open it.', ['email' => $email]);
            } else {
                $warning = __('We could not send an email to :email, so your email address has not changed.', ['email' => $email]);
            }
        }

        // A date field cannot show an unreadable date, so it posts back empty.
        if ($user->date_of_birth instanceof UnreadableDate && blank($attributes['date_of_birth'] ?? null)) {
            unset($attributes['date_of_birth']);
        }

        $old_email = $user->email;
        $user->applyImageInput($request->file('image'), $request->boolean('remove_image'));
        $user->update(Arr::except($attributes, ['image', 'remove_image']));
        if (config('app.readererer_setup_groups') && $changes_setup_groups) {
            $user->setup_groups()->sync([...$setup_group_ids, ...$user->setup_groups()->onlyTrashed()->pluck('setup_groups.id')]);
        }

        $user->save();

        if ($user->role !== $role) {
            Log::notice('User role changed', ['user_id' => $user->id, 'from' => $role->name, 'to' => $user->role->name]);
        }

        if ($request->user()->isNot($user) && filled($old_email) && mb_strtolower($old_email) !== mb_strtolower((string) $user->email)
            && ! $this->sent(Notification::route('mail', $old_email), new EmailChange($user, (string) $user->email, changed: true))) {
            $warning = __('The changes were saved, but we could not email :email to say so.', ['email' => $old_email]);
        }

        return to_route('users.show', $user)->with('status', $status)->with('warning', $warning);
    }

    /** Whether the mail server took the email. A refused one is logged and must not undo or cut short the change it is about. */
    private function sent(object $notifiable, EmailChange $notification): bool
    {
        return rescue(function () use ($notifiable, $notification) {
            $notifiable->notify($notification);

            return true;
        }, false);
    }

    public function confirmEmail(Request $request, User $user): RedirectResponse
    {
        if ((string) $request->query('from') !== (string) $user->email) {
            return to_route('users.show', $user)->withErrors(['email' => __('This link has already been used or your email address has changed since it was sent.')]);
        }

        $validator = Validator::make($request->only('email'), ['email' => ['required', 'email', 'max:255', new UniqueEmail($user)]]);

        if ($validator->fails()) {
            return to_route('users.show', $user)->withErrors($validator);
        }

        $user->update($validator->validated());
        Log::notice('User email changed', ['user_id' => $user->id]);

        return to_route('users.show', $user)->with('status', __('Your email address is now :email.', ['email' => $user->email]));
    }

    public function show(User $user): View
    {
        abort_if($user->trashed() && ! request()->boolean('with_trashed'), 404);

        $user->load(['ensembles', 'setup_groups', 'van_driver_groups']);

        $instrumentFamilies = InstrumentFamily::whereIn(
            'id', $user->ensembles->pluck('pivot.instrument_family_id')->unique()
        )->get()->keyBy('id');

        return view('users.show', [
            'user' => $user,
            'memberships' => Feature::active(MembershipDates::class)
                ? $user->memberships()->with(['user', 'ensemble', 'instrumentFamily'])->get()->sortByDesc('starts_on')
                : collect(),
            'instrumentFamilies' => $instrumentFamilies,
            'page_name' => $user->name,
        ]);
    }

    public function destroy(User $user, VanDriverRota $rota): RedirectResponse
    {
        $rota->notifyingChanges(fn () => $user->archive());
        Log::notice('User deleted', ['user_id' => $user->id]);

        return redirect()->back()->with('status', __('Record deleted.'));
    }

    public function restore(User $user, VanDriverRota $rota): RedirectResponse
    {
        $rota->notifyingChanges(fn () => DB::transaction(fn () => $user->unarchive()));
        Log::notice('User restored', ['user_id' => $user->id]);

        return redirect()->back()->with('status', __('User restored.'))->with('warning', $user->seatClashWarning());
    }

    public function erase(EraseUserRequest $request, User $user, VanDriverRota $rota): RedirectResponse
    {
        $name = $user->name;

        $rota->notifyingChanges(fn () => DB::transaction(function () use ($user) {
            $email = $user->email;

            $user->endSessions();
            $user->forceFill([
                'first_name' => __('Former member'),
                'last_name' => '#'.$user->id,
                'email' => null,
                'username' => 'erased-'.$user->id,
                'password' => Str::random(64),
                'remember_token' => null,
                'calendar_token' => null,
                'two_factor_secret' => null,
                'two_factor_recovery_codes' => null,
                'two_factor_last_timestep' => null,
                'last_login_at' => null,
                'email_verified_at' => null,
                'must_change_password' => false,
                'details_locked' => false,
                'image' => null,
                'phone_number' => null,
                'address_line1' => null,
                'address_line2' => null,
                'address_city' => null,
                'address_post_code' => null,
                'emergency_contact_name' => null,
                'emergency_contact_number' => null,
                'emergency_contact_relationship' => null,
                'emergency_contact_address_line1' => null,
                'emergency_contact_address_line2' => null,
                'emergency_contact_address_city' => null,
                'emergency_contact_address_post_code' => null,
                'date_of_birth' => null,
                'membermojo_id' => null,
                'member_since' => null,
                'membership_expires_on' => null,
                'has_photo_permission' => false,
                'is_gift_aiding_subs' => false,
            ])->save();

            $user->memberships()->delete();
            $user->setup_groups()->detach();
            DB::table('ensemble_admins')->where('admin_id', $user->id)->delete();
            DB::table('setup_group_van_driver')->where('user_id', $user->id)->delete();
            DB::table('term_dates')->where('van_driver_id', $user->id)->update(['van_driver_id' => null]);

            if ($email !== null) {
                DB::table('password_reset_tokens')->where('email', $email)->delete();
            }

            DB::table('attendances')->where('user_id', $user->id)->orWhere('edit_user_id', $user->id)->update(['edit_ip' => '']);
            Attendance::where(fn ($query) => $query->where('user_id', $user->id)->orWhere('edit_user_id', $user->id))
                ->whereNotNull('dep_name')->eachById(fn (Attendance $attendance) => $attendance->update(['dep_name' => null]));
            DB::table('register_entries')->where('user_id', $user->id)->update(['notes' => null]);
            DB::table('email_recipients')->where('user_id', $user->id)->update(['name' => null, 'email' => null, 'error_message' => null]);

            if (! $user->trashed()) {
                $user->delete();
            }
        }));

        $incomplete = false;
        $namePattern = '/(?<![\p{L}\p{N}])('.preg_quote($name, '/').'|'.preg_quote(e($name), '/').')(?![\p{L}\p{N}])/u';
        try {
            $disk = Storage::disk('local');
            $mentioned = [];
            foreach ($disk->files('emails') as $path) {
                try {
                    if (preg_match($namePattern, (string) $disk->get($path))) {
                        $mentioned[] = basename($path, '.html');
                    }
                } catch (Throwable $e) {
                    $incomplete = true;
                    report($e);
                }
            }
            EmailRecipient::deleteSnapshots(EmailRecipient::where(fn ($query) => $query->where('user_id', $user->id)->orWhereIn('view_uuid', $mentioned)));
        } catch (Throwable $e) {
            $incomplete = true;
            report($e);
        }

        Log::notice('User personal data erased', ['user_id' => $user->id]);

        return $incomplete
            ? to_route('users.index')->with('warning', __('Personal data erased, but some stored copies of emails could not be checked or deleted and may still contain this person\'s name. See the logs.'))
            : to_route('users.index')->with('status', __('Personal data erased.'));
    }

    public function approveDetails(User $user): RedirectResponse
    {
        $user->forceFill(['details_locked' => false])->save();
        Log::notice('User personal details approved', ['user_id' => $user->id]);

        return back()->with('status', __(':name can now see and change their personal details.', ['name' => $user->name]));
    }

    public function replaceCalendarLink(User $user): RedirectResponse
    {
        $user->forceFill(['calendar_token' => null])->saveQuietly();
        Log::info('Calendar link replaced', ['user_id' => $user->id]);

        return back()->with('status', __('Calendar link replaced. Subscribe again with the new link.'));
    }

    public function sendPasswordResetLink(User $user): RedirectResponse
    {
        abort_if(blank($user->email), 422);

        $status = EmailLinkType::ResetPassword->send($user->email);

        Log::notice('User password reset link requested', ['user_id' => $user->id, 'status' => $status]);

        return $status === Password::RESET_LINK_SENT
            ? back()->with('status', __('A password reset email has been sent to :email.', ['email' => $user->email]))
            : back()->withErrors(['reset_link' => __($status)]);
    }

    public function editPassword(User $user): View
    {
        return view('users.password', [
            'user' => $user,
            'page_name' => __('Set password for :name', ['name' => $user->name]),
        ]);
    }

    public function setPassword(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'confirmed', PasswordRule::defaults()],
        ]);

        $user->forceFill([
            'password' => Hash::make($validated['password']),
            'must_change_password' => $request->boolean('must_change_password'),
        ])->save();

        $user->endSessions();

        Log::notice('User password set', ['user_id' => $user->id, 'must_change_password' => $user->must_change_password]);

        return ($user->role === UserRole::Ensemble ? back() : to_route('users.show', $user))->with('status', __('The password for :name has been set.', ['name' => $user->name]));
    }

    public function disableTwoFactor(User $user): RedirectResponse
    {
        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null])->save();

        Log::notice('Two-factor authentication turned off by an admin', ['user_id' => $user->id]);

        return to_route('users.show', $user)->with('status', __('Two-factor authentication for :name has been turned off.', ['name' => $user->name]));
    }

    public function attachEnsemble(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate([
            'ensemble_id' => 'required|exists:ensembles,id',
            ...$this->membershipRules(),
        ]);

        return $this->addMembership($user->id, Ensemble::findOrFail($validated['ensemble_id']), $validated);
    }

    public function detachEnsemble(User $user, Ensemble $ensemble): RedirectResponse
    {
        return $this->removeMembership($user, $ensemble);
    }
}
