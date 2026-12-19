<?php

use App\Enums\UserRole;
use App\Models\Ensemble;
use App\Models\InstrumentFamily;
use App\Models\Term;
use App\Models\TermDate;
use App\Models\User;
use Faker\Generator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

uses(
    TestCase::class,
    RefreshDatabase::class,
)->beforeEach(fn () => $this->withSession(['auth.password_confirmed_at' => time()]))->in('Feature', 'Unit');

// Browser tests drive a real browser, so they need the built assets (`npm run build`).
uses(
    TestCase::class,
    RefreshDatabase::class,
)->beforeEach(function () {
    $this->withVite();
    // A page's load event waits for every image, so placehold.co images would make page loads depend on that site.
    app(Generator::class)->addProvider(new class
    {
        public function imageUrl(): ?string
        {
            return null;
        }
    });
})->in('Browser');

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

function make_user(UserRole $role = UserRole::Member, array $attributes = []): User
{
    $setupGroups = Arr::pull($attributes, 'setup_groups');
    $user = User::factory()->create(array_merge(['role' => $role], $attributes));

    if ($setupGroups !== null) {
        $user->setup_groups()->sync($setupGroups);
    }

    return $user;
}

function make_instrument_family(string $name = 'Test Family'): InstrumentFamily
{
    return InstrumentFamily::firstOrCreate(['name' => $name]);
}

function join_ensemble(User $user, Ensemble $ensemble, ?InstrumentFamily $instrumentFamily = null, int|string|null $seatRow = null, int|string|null $seatColumn = null): void
{
    $user->ensembles()->attach($ensemble->id, [
        'instrument_family_id' => $instrumentFamily?->id ?? make_instrument_family()->id,
        'seat_row' => $seatRow,
        'seat_column' => $seatColumn,
    ]);
}

function make_term_date(?Term $term = null, Ensemble ...$concertEnsembles): TermDate
{
    $termDate = TermDate::factory()->create([
        'term_id' => $term ?? Term::factory(),
        'start_datetime' => now()->addDay()->setTime(19, 0),
        'end_datetime' => now()->addDay()->setTime(21, 0),
    ]);
    $termDate->concert_ensembles()->attach(array_map(fn (Ensemble $ensemble) => $ensemble->id, $concertEnsembles));

    return $termDate;
}

function join_ensemble_without_instrument(User $user, Ensemble $ensemble): void
{
    $user->ensembles()->attach($ensemble->id, [
        'instrument_family_id' => null,
        'seat_row' => null,
        'seat_column' => null,
    ]);
}

function view_errors(array $errors): ViewErrorBag
{
    return (new ViewErrorBag)->put('default', new MessageBag($errors));
}
