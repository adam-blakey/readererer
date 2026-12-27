<?php

use App\Enums\AttendanceStatus;
use App\Enums\EmailStatus;
use App\Enums\RegisterStatus;
use App\Enums\UserRole;
use App\Features\ApproveClaimedDetails;
use App\Features\MembershipDates;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\SettingController;
use App\Http\Controllers\TermDateNotificationController;
use App\Models\Attendance;
use App\Models\DressCode;
use App\Models\EmailLog;
use App\Models\Ensemble;
use App\Models\Location;
use App\Models\RegisterEntry;
use App\Models\SetupGroup;
use App\Models\Term;
use App\Models\User;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Pennant\Feature;

/*
 * These tests request every route of the app with another member's records in its parameters,
 * so a new route is covered as soon as it is registered.
 */

const VICTIM_DETAILS = [
    'username' => 'victim.username',
    'email' => 'victim.address@example.com',
    'phone_number' => '07700 900987',
    'address_line1' => '1 Victim Street',
    'address_line2' => 'Victim Flat',
    'address_city' => 'Victimville',
    'address_post_code' => 'VC1 1TM',
    'emergency_contact_name' => 'Victim Contact',
    'emergency_contact_number' => '07700 900654',
    'emergency_contact_relationship' => 'Victim Relation',
    'emergency_contact_address_line1' => '2 Contact Street',
    'emergency_contact_address_line2' => 'Contact Flat',
    'emergency_contact_address_city' => 'Contactville',
    'emergency_contact_address_post_code' => 'CT2 2CT',
];
const VICTIM_DATE_OF_BIRTH = ['date_of_birth on the edit form' => '1987-06-05', 'date_of_birth on the profile' => '5 June 1987'];
const VICTIM_REGISTER_NOTE = 'Victim register note';
const VICTIM_NAME = 'Quillfeather';

beforeEach(function () {
    config(['app.readererer_feature_flags.'.MembershipDates::class => ['enabled' => true]]);
    Feature::flushCache();
    $this->ensemble = Ensemble::factory()->create();
    $this->term = Term::factory()->create();
    $this->termDate = make_term_date($this->term, $this->ensemble);
    $this->rehearsal = make_term_date($this->term);
    $this->victim = make_user(attributes: [
        ...VICTIM_DETAILS,
        'first_name' => 'Zebediah',
        'last_name' => VICTIM_NAME,
        'date_of_birth' => '1987-06-05',
        'calendar_token' => (string) Str::uuid(),
        'last_login_at' => now(),
    ]);
    join_ensemble($this->victim, $this->ensemble);
    Attendance::factory()->create([
        'user_id' => $this->victim->id,
        'term_date_id' => $this->termDate->id,
        'ensemble_id' => $this->ensemble->id,
        'edit_user_id' => $this->victim->id,
        'status' => AttendanceStatus::NotAttending,
    ]);
    RegisterEntry::factory()->create([
        'user_id' => $this->victim->id,
        'term_date_id' => $this->termDate->id,
        'ensemble_id' => $this->ensemble->id,
        'status' => RegisterStatus::Absent,
        'notes' => VICTIM_REGISTER_NOTE,
    ]);
    $this->emailLog = EmailLog::create(['term_date_id' => $this->termDate->id, 'mailable_class' => 'App\Mail\AttendanceListMail', 'subject' => 'Attendance']);
    $this->emailLog->recipients()->create(['user_id' => $this->victim->id, 'name' => $this->victim->name, 'email' => $this->victim->email, 'status' => EmailStatus::Sent]);

    $this->parameters = [
        'user' => $this->victim,
        'ensemble' => $this->ensemble,
        'term' => $this->term,
        'termDate' => $this->termDate,
        'emailLog' => $this->emailLog,
        'dressCode' => DressCode::factory()->create(),
        'instrumentFamily' => make_instrument_family(),
        'location' => Location::factory()->create(),
        'membership' => $this->victim->memberships()->sole(),
        'setupGroup' => SetupGroup::factory()->create(),
        'mailable' => array_key_first(TermDateNotificationController::PREVIEWS),
        'notice' => DashboardController::NOTICES[0],
        'key' => SettingController::RESETTABLE[0],
        'section' => 'terms',
        'path' => $this->term->id,
        'id' => $this->victim->id,
        'hash' => sha1($this->victim->email),
        // Secrets the visitor does not hold.
        'token' => (string) Str::uuid(),
        'emailRecipient' => (string) Str::uuid(),
    ];
});

/** @return array<string, RoutingRoute> */
function app_routes(bool $reading): array
{
    return collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route) => in_array('GET', $route->methods(), true) === $reading)
        ->keyBy(fn (RoutingRoute $route) => $route->methods()[0].' '.$route->uri())
        ->all();
}

function visitor(?UserRole $role, ?Ensemble $ensemble): ?User
{
    if ($role === null) {
        return null;
    }

    // The factory puts users in a random setup group, which would let them open the dates it sets up.
    $visitor = make_user($role, ['setup_groups' => []]);
    join_ensemble($visitor, $ensemble ?? Ensemble::factory()->create());

    return $visitor;
}

function request_as(?User $visitor, RoutingRoute $route, array $parameters, array $input = []): TestResponse
{
    $test = test();
    $missing = array_diff($route->parameterNames(), array_keys($parameters));
    expect($missing)->toBe([], "Add a value for the parameters of {$route->uri()} to this test");

    auth()->forgetGuards();
    // An earlier request may have logged out, which would leave the password check answering instead of the policy.
    $test->withSession(['auth.password_confirmed_at' => time()]);
    if ($visitor) {
        $test->actingAs($visitor->fresh());
    }

    $url = url()->toRoute($route, array_intersect_key($parameters, array_flip($route->parameterNames())), true);

    return $route->methods()[0] === 'GET'
        ? $test->get($url.'?'.http_build_query($input))
        : $test->call($route->methods()[0], $url, $input);
}

/**
 * Every route with the victim's records, and those with an ensemble again with the visitor's own ensemble beside the victim.
 *
 * @return list<array{string, RoutingRoute, array<string, mixed>}>
 */
function attempts(?User $visitor, array $parameters, bool $reading): array
{
    $routes = collect(app_routes($reading));
    $ownEnsemble = $visitor?->ensembles->first();

    return $routes->map(fn (RoutingRoute $route, string $label) => [$label, $route, $parameters])
        ->concat($ownEnsemble?->isNot($parameters['ensemble'])
            ? $routes->filter(fn (RoutingRoute $route) => in_array('ensemble', $route->parameterNames(), true))
                ->map(fn (RoutingRoute $route, string $label) => ["{$label} (own ensemble)", $route, ['ensemble' => $ownEnsemble] + $parameters])
            : [])
        ->values()
        ->all();
}

function visible_text(TestResponse $response): string
{
    $body = $response->baseResponse->getContent() ?: '';

    return html_entity_decode($body, ENT_QUOTES | ENT_HTML5).$response->headers;
}

dataset('visitors', [
    'someone not logged in' => [null, false],
    'a guest in another ensemble' => [UserRole::Guest, false],
    'a guest in the same ensemble' => [UserRole::Guest, true],
    'another ensemble\'s shared login' => [UserRole::Ensemble, false],
    'the ensemble\'s shared login' => [UserRole::Ensemble, true],
    'a member of another ensemble' => [UserRole::Member, false],
    'a member of the same ensemble' => [UserRole::Member, true],
]);

test('no page shows a member\'s private details to anyone below moderator', function (?UserRole $role, bool $sameEnsemble) {
    $visitor = visitor($role, $sameEnsemble ? $this->ensemble : null);
    $seesNames = $sameEnsemble && $role !== UserRole::Guest;
    if (! $sameEnsemble) {
        $this->victim->setup_groups()->sync($this->parameters['setupGroup']);
        $this->termDate->update(['setup_group_id' => $this->parameters['setupGroup']->id, 'van_driver_id' => $this->victim->id]);
    }
    $private = [...VICTIM_DETAILS, ...VICTIM_DATE_OF_BIRTH, 'notes' => VICTIM_REGISTER_NOTE, 'calendar_token' => $this->victim->calendar_token]
        + ($seesNames ? [] : ['name' => VICTIM_NAME]);
    $leaks = [];

    foreach (attempts($visitor, $this->parameters, reading: true) as [$label, $route, $parameters]) {
        // Part of the name, so a page repeating the search does not count as showing the member.
        $search = Str::substr(VICTIM_NAME, 0, 6);
        $response = request_as($visitor, $route, $parameters, ['search' => $search, 'q' => $search, 'with_trashed' => 1, 'member' => $this->victim->id]);

        expect($response->getStatusCode())->toBeLessThan(500, $label);

        foreach ($private as $detail => $value) {
            if (str_contains(visible_text($response), $value)) {
                $leaks[] = "{$label} shows {$detail}";
            }
        }

        $names = $route->parameterNames();
        if (! $sameEnsemble && $response->isSuccessful() && (array_intersect($names, ['user', 'termDate']) || (in_array('ensemble', $names, true) && $this->ensemble->is($parameters['ensemble'])))) {
            $leaks[] = "{$label} opens";
        }
    }

    expect($leaks)->toBe([]);
})->with('visitors');

test('no page shows the stored details to whoever claimed the account with a typed address, until an admin approves them', function () {
    config(['app.readererer_feature_flags.'.ApproveClaimedDetails::class => ['enabled' => true]]);
    Feature::flushCache();
    $this->victim->forceFill(['details_locked' => true])->save();
    $private = Arr::except([...VICTIM_DETAILS, ...VICTIM_DATE_OF_BIRTH], ['username', 'email']);

    $shown = fn () => collect(app_routes(reading: true))
        ->map(fn (RoutingRoute $route) => visible_text(request_as($this->victim, $route, $this->parameters)))
        ->implode('');
    $leaks = fn (string $pages) => array_keys(array_filter($private, fn (string $value) => str_contains($pages, $value)));

    expect($leaks($shown()))->toBe([]);

    $this->victim->forceFill(['details_locked' => false])->save();
    expect($leaks($shown()))->toBe(array_keys($private));
});

test('the pages do show those details to an admin, so the check above can find them', function () {
    $admin = make_user(UserRole::Admin);
    $shown = collect(app_routes(reading: true))
        ->map(fn (RoutingRoute $route) => visible_text(request_as($admin, $route, $this->parameters)))
        ->implode('');

    $missing = array_filter([VICTIM_NAME, VICTIM_REGISTER_NOTE, ...array_values(VICTIM_DATE_OF_BIRTH), ...array_values(VICTIM_DETAILS)], fn (string $value) => ! str_contains($shown, $value));

    expect($missing)->toBe([]);
});

function other_peoples_data(?User $visitor, bool $mayReply): array
{
    $rows = fn (string $table) => DB::table($table)->get()->map(fn ($row) => (array) $row)->all();

    return [
        'users' => DB::table('users')->where('id', '!=', $visitor?->id ?? 0)->get()->map(fn ($row) => (array) $row)->all(),
        'attendances' => $mayReply ? [] : DB::table('attendances')->where('user_id', '!=', $visitor?->id ?? 0)->get()->map(fn ($row) => (array) $row)->all(),
        ...collect(['user_ensemble', 'ensemble_admins', 'setup_group_user', 'setup_group_van_driver', 'register_entries', 'ensembles', 'terms', 'term_dates', 'setup_groups', 'settings'])
            ->mapWithKeys(fn (string $table) => [$table => $rows($table)]),
    ];
}

test('no request from anyone below moderator changes another member\'s data or their own role', function (?UserRole $role, bool $sameEnsemble) {
    $visitor = visitor($role, $sameEnsemble ? $this->ensemble : null);
    // Members and shared logins may reply to the poll for anyone in their ensemble.
    $mayReply = $sameEnsemble && $role !== UserRole::Guest;
    $before = other_peoples_data($visitor, $mayReply);
    $changes = [];

    foreach (attempts($visitor, $this->parameters, reading: false) as [$label, $route, $parameters]) {
        $response = request_as($visitor, $route, $parameters, [
            'first_name' => 'Changed',
            'last_name' => 'Changed',
            'name' => 'Changed',
            'slug' => 'changed',
            'email' => 'changed@example.com',
            'role' => UserRole::Admin->value,
            'password' => 'a changed password',
            'password_confirmation' => 'a changed password',
            'user_id' => $visitor?->id ?? $this->victim->id,
            'ensemble_id' => $this->ensemble->id,
            'ends_on' => '2020-01-01',
            'instrument_family_id' => make_instrument_family()->id,
            'setup_groups' => [$this->parameters['setupGroup']->id],
            "status-t{$this->termDate->id}m{$this->victim->id}" => AttendanceStatus::Attending->value,
            "status-t{$this->rehearsal->id}m{$this->victim->id}" => AttendanceStatus::Attending->value,
            'status' => [$this->victim->id => RegisterStatus::Present->value],
            'notes' => [$this->victim->id => 'Changed'],
        ]);

        expect($response->getStatusCode())->toBeLessThan(500, $label);

        $after = other_peoples_data($visitor, $mayReply);
        foreach ($after as $table => $rows) {
            if ($rows !== $before[$table]) {
                $changes[] = "{$label} changed {$table}";
            }
        }
        $before = $after;

        if ($visitor && $visitor->fresh()->role !== $role) {
            $changes[] = "{$label} changed the visitor's role";
        }
    }

    expect($changes)->toBe([]);
})->with('visitors');
