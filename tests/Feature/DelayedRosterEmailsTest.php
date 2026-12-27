<?php

use App\Enums\UserRole;
use App\Features\DelayedRosterEmails;
use App\Mail\RosterChangedMail;
use App\Mail\VanDriverDatesChangedMail;
use App\Models\EmailLog;
use App\Models\SetupGroup;
use App\Models\TermDate;
use App\Services\EmailDispatcher;
use App\Services\VanDriverRota;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Laravel\Pennant\Feature;

beforeEach(function () {
    Mail::fake();
    config([
        'app.readererer_feature_flags.'.DelayedRosterEmails::class => ['enabled' => true],
        'app.readererer_setup_groups' => true,
        'app.readererer_van_drivers' => true,
        'app.readererer_reminder_minutes' => 0,
    ]);
    Feature::flushCache();
    $this->freezeSecond();

    [$this->ada, $this->bea, $this->cy] = [make_user(), make_user(), make_user()];
});

function delayed_roster_date(int $hours = 24 * 7, array $attributes = []): TermDate
{
    $termDate = make_term_date();
    $termDate->updateQuietly(['start_datetime' => now()->addHours($hours), 'end_datetime' => now()->addHours($hours + 2), 'van_driver_id' => null, 'setup_group_id' => null, ...$attributes]);

    return $termDate->fresh();
}

function minutes_later(int $minutes): void
{
    test()->travel($minutes)->minutes();
    test()->artisan('reminders:send')->assertSuccessful();
}

function roster_changes(string $email): array
{
    return Mail::sent(RosterChangedMail::class, fn ($mail) => $mail->hasTo($email))
        ->flatMap(fn ($mail) => $mail->dates->flatMap(fn (array $date) => $date['changes']))->all();
}

test('several saves send one email, 15 minutes after the last one, comparing the roster with what it was before the first', function () {
    $first = delayed_roster_date(attributes: ['van_driver_id' => $this->ada->id]);
    $second = delayed_roster_date();

    $first->update(['van_driver_id' => $this->bea->id]);
    minutes_later(10);
    $first->update(['van_driver_id' => $this->cy->id]);
    $second->update(['van_driver_id' => $this->cy->id]);
    minutes_later(14);
    Mail::assertNothingSent();

    minutes_later(1);
    minutes_later(20);

    Mail::assertSentTimes(RosterChangedMail::class, 2);
    expect(roster_changes($this->ada->email))->toBe(["The van driver is now {$this->cy->name} (was {$this->ada->name})."])
        ->and(roster_changes($this->bea->email))->toBe([])
        ->and(roster_changes($this->cy->email))->toHaveCount(2)
        ->and(EmailLog::count())->toBe(1);
});

test('the wait is the one set on the settings page', function (int $wait) {
    config(['app.readererer_roster_email_wait_minutes' => $wait]);

    delayed_roster_date()->update(['van_driver_id' => $this->ada->id]);
    Mail::assertNothingSent();

    if ($wait > 0) {
        minutes_later($wait - 1);
        Mail::assertNothingSent();
    }

    minutes_later(1);
    Mail::assertSentTimes(RosterChangedMail::class, 1);
})->with([0, 40]);

test('a change that is undone while waiting sends nothing', function () {
    $termDate = delayed_roster_date(attributes: ['van_driver_id' => $this->ada->id]);

    $termDate->update(['van_driver_id' => $this->bea->id]);
    minutes_later(5);
    $termDate->update(['van_driver_id' => $this->ada->id]);
    minutes_later(15);

    Mail::assertNothingSent();
});

test('saving the term form waits too', function () {
    $termDate = delayed_roster_date();

    $this->actingAs(make_user(UserRole::Admin))->patch(route('terms.update', $termDate->term), [
        'name' => $termDate->term->name,
        'slug' => $termDate->term->slug,
        'term_dates' => [[
            'id' => $termDate->id,
            'start_datetime' => $termDate->start_datetime->format('Y-m-d H:i:s'),
            'end_datetime' => $termDate->end_datetime->format('Y-m-d H:i:s'),
            'van_driver_id' => $this->ada->id,
        ]],
    ])->assertSessionHasNoErrors();

    Mail::assertNothingSent();
    minutes_later(15);
    Mail::assertSentTimes(RosterChangedMail::class, 1);
});

test('the wait ends when a changed date starts within an hour', function () {
    $soon = delayed_roster_date(hours: 2);
    $soon->update(['van_driver_id' => $this->ada->id]);
    minutes_later(1);
    Mail::assertNothingSent();

    test()->travel(50)->minutes();
    $soon->update(['van_driver_id' => $this->bea->id]);
    minutes_later(10);

    expect(roster_changes($this->bea->email))->toBe(["The van driver is now {$this->bea->name} (was unassigned)."]);
});

test('turning the flag off sends what is waiting', function () {
    delayed_roster_date()->update(['van_driver_id' => $this->ada->id]);
    config(['app.readererer_feature_flags.'.DelayedRosterEmails::class => ['enabled' => false]]);
    Feature::flushCache();

    minutes_later(1);

    Mail::assertSentTimes(RosterChangedMail::class, 1);
});

test('changes to the van driver rota wait, and only drivers whose dates ended up different are emailed', function () {
    [$group, $unchanged] = SetupGroup::factory()->count(2)->create()->all();
    $group->van_drivers()->attach($this->ada->id);
    $unchanged->van_drivers()->attach(make_user()->id);
    $termDate = delayed_roster_date(attributes: ['setup_group_id' => $group->id]);
    // Starts during the wait, which must not look like its driver losing the date.
    $termDate->replicate()->fill(['setup_group_id' => $unchanged->id, 'start_datetime' => now()->addMinutes(18)])->saveQuietly();
    $drivenBy = fn ($user) => app(VanDriverRota::class)->notifyingChanges(fn () => $group->van_drivers()->sync([$user->id]));

    $drivenBy($this->bea);
    minutes_later(5);
    $drivenBy($this->cy);
    minutes_later(14);
    Mail::assertNothingSent();
    minutes_later(1);

    Mail::assertSentTimes(VanDriverDatesChangedMail::class, 2);
    Mail::assertSent(VanDriverDatesChangedMail::class, fn ($mail) => $mail->hasTo($this->ada->email) && $mail->termDates->isEmpty());
    Mail::assertSent(VanDriverDatesChangedMail::class, fn ($mail) => $mail->hasTo($this->cy->email) && $mail->termDates->pluck('id')->all() === [$termDate->id]);

    $drivenBy($this->bea);
    $drivenBy($this->cy);
    minutes_later(15);
    Mail::assertSentTimes(VanDriverDatesChangedMail::class, 2);
});

test('changes that could not be sent are kept and tried again', function () {
    Exceptions::fake();
    $dispatcher = app(EmailDispatcher::class);
    $this->mock(EmailDispatcher::class)->shouldReceive('send')->once()->andThrow(new RuntimeException('database is locked'));
    delayed_roster_date()->update(['van_driver_id' => $this->ada->id]);
    minutes_later(15);
    Exceptions::assertReported(RuntimeException::class);

    $this->app->forgetScopedInstances();
    $this->app->instance(EmailDispatcher::class, $dispatcher);
    minutes_later(15);

    Mail::assertSentTimes(RosterChangedMail::class, 1);
});
