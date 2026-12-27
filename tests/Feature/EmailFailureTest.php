<?php

use App\Enums\EmailStatus;
use App\Enums\UserRole;
use App\Models\EmailLog;
use App\Models\Ensemble;
use App\Models\SetupGroup;
use App\Models\Term;
use App\Models\TermDate;
use Database\Seeders\EmailLogSeeder;
use Database\Seeders\EnsembleSeeder;
use Database\Seeders\InstrumentFamilySeeder;
use Database\Seeders\SetupGroupSeeder;
use Database\Seeders\TermSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

function make_failure_term_date(array $attributes = []): TermDate
{
    $term = Term::factory()->create();

    return TermDate::forceCreate(array_merge([
        'term_id' => $term->id,
        'start_datetime' => now()->subMonths(6)->setTime(19, 0),
        'end_datetime' => now()->subMonths(6)->setTime(21, 0),
    ], $attributes));
}

/** Swap the default mailer for one that always throws, like an unreachable mail server. */
function use_failing_mail_transport(): void
{
    Mail::extend('failing', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new TransportException('Connection could not be established with host "smtp.example.test:587"');
        }

        public function __toString(): string
        {
            return 'failing';
        }
    });

    config([
        'mail.mailers.failing' => ['transport' => 'failing'],
        'mail.default' => 'failing',
    ]);
}

test('a transport failure is recorded on the log and every recipient', function () {
    use_failing_mail_transport();

    $driver = make_user(UserRole::Member);
    $termDate = make_failure_term_date(['van_driver_id' => $driver->id]);

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('term-dates.send-van-driver-reminder', $termDate))
        ->assertRedirect()
        ->assertSessionMissing('status')
        ->assertSessionHas('error');

    $log = EmailLog::where('term_date_id', $termDate->id)->first();
    expect($log->status)->toBe(EmailStatus::Failed);
    expect($log->recipients)->toHaveCount(1);

    $recipient = $log->recipients->first();
    expect($recipient->status)->toBe(EmailStatus::Failed);
    expect($recipient->error_message)->toContain('Connection could not be established');
});

test('an admin\'s changes to a member are all saved when the old address cannot be told', function () {
    use_failing_mail_transport();
    $group = SetupGroup::factory()->create();
    $member = make_user(UserRole::Member, ['email' => 'old@example.com', 'setup_groups' => []]);

    $this->actingAs(make_user(UserRole::Admin))
        ->patch(route('users.update', $member), ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'new@example.com', 'role' => UserRole::Member->value, 'setup_groups' => [$group->id]])
        ->assertRedirect(route('users.show', $member))
        ->assertSessionHas('warning', 'The changes were saved, but we could not email old@example.com to say so.');

    expect($member->refresh()->email)->toBe('new@example.com')
        ->and($member->setup_groups()->pluck('setup_groups.id')->all())->toBe([$group->id]);
});

test('a member keeps their address, and their other changes, when the new one refuses the link', function () {
    use_failing_mail_transport();
    $member = make_user(UserRole::Member, ['email' => 'old@example.com']);

    $this->actingAs($member)
        ->patch(route('users.update', $member), ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'new@example.com'])
        ->assertRedirect(route('users.show', $member))
        ->assertSessionMissing('status')
        ->assertSessionHas('warning', 'We could not send an email to new@example.com, so your email address has not changed.');

    expect($member->refresh()->email)->toBe('old@example.com')
        ->and($member->name)->toBe('Ada Lovelace');
});

test('a reset or login link that cannot be sent looks the same as one for an unknown address, and can be asked for again', function (string $route) {
    use_failing_mail_transport();
    make_user(UserRole::Member, ['email' => 'known@example.com']);
    $page = fn (string $email) => str_replace($email, 'EMAIL', $this->from('/login')->post(route($route), ['email' => $email])->assertRedirect('/login')->assertSessionHasNoErrors()->getSession()->get('status'));

    expect($page('known@example.com'))->toBe($page('unknown@example.com'))
        ->and(DB::table('password_reset_tokens')->count())->toBe(0);
})->with(['password.email', 'login-link.email']);

test('an admin is told when a password reset email cannot be sent', function () {
    use_failing_mail_transport();
    $member = make_user(UserRole::Member);

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('users.password-reset-link', $member))
        ->assertSessionHasErrors(['reset_link' => 'The email could not be sent. Please try again later.']);
});

test('an address typed to claim an account is dropped when the link cannot be sent to it', function () {
    use_failing_mail_transport();
    $ensemble = Ensemble::factory()->create();
    [$login, $typed, $stored] = [make_user(UserRole::Ensemble), make_user(UserRole::Member, ['email' => null]), make_user(UserRole::Member, ['email' => 'stored@example.com'])];
    foreach ([$login, $typed, $stored] as $user) {
        join_ensemble_without_instrument($user, $ensemble);
    }

    $this->actingAs($login)->post(route('claim-account.store', $typed), ['email' => 'typo@example.com'])->assertSessionHasErrors('claim');
    $this->actingAs($login)->post(route('claim-account.store', $stored))->assertSessionHasErrors('claim');

    expect($typed->refresh())->email->toBeNull()->details_locked->toBeFalse()
        ->and($stored->refresh()->email)->toBe('stored@example.com');
});

test('a malformed recipient address fails without stopping the rest of the batch', function () {
    // The array mailer still builds the full message, so an invalid address throws.
    $setupGroup = SetupGroup::factory()->create();
    $badMember = make_user(UserRole::Member, ['setup_groups' => [$setupGroup->id], 'email' => 'not-a-valid-address']);
    $goodDriver = make_user(UserRole::Member, ['setup_groups' => []]);
    $setupGroup->van_drivers()->attach($goodDriver->id);

    $termDate = make_failure_term_date(['setup_group_id' => $setupGroup->id]);

    $this->actingAs(make_user(UserRole::Admin, ['setup_groups' => []]))
        ->post(route('term-dates.send-setup-reminder', $termDate))
        ->assertRedirect();

    $log = EmailLog::where('term_date_id', $termDate->id)->first();

    expect($log->status)->toBe(EmailStatus::Failed);
    expect($log->recipients)->toHaveCount(2);

    $failed = $log->recipients->firstWhere('email', 'not-a-valid-address');
    expect($failed->status)->toBe(EmailStatus::Failed);
    expect($failed->error_message)->not->toBeNull();

    $sent = $log->recipients->firstWhere('email', $goodDriver->email);
    expect($sent->status)->toBe(EmailStatus::Sent);
    expect($sent->error_message)->toBeNull();
});

test('failed sends are visible on the notifications overview', function () {
    use_failing_mail_transport();

    $driver = make_user(UserRole::Member);
    $termDate = make_failure_term_date(['van_driver_id' => $driver->id]);

    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)
        ->post(route('term-dates.send-van-driver-reminder', $termDate));

    $this->actingAs($admin)
        ->get(route('notifications.index'))
        ->assertOk()
        ->assertSee('Failed')
        ->assertSee($driver->name);
});

test('the email log seeder produces sent, partially failed and failed logs', function () {
    $this->seed(SetupGroupSeeder::class);
    $this->seed(UserSeeder::class);
    $this->seed(InstrumentFamilySeeder::class);
    $this->seed(EnsembleSeeder::class);
    $this->seed(TermSeeder::class);
    $this->seed(EmailLogSeeder::class);

    expect(EmailLog::where('status', EmailStatus::Sent)->count())->toBeGreaterThan(0);
    expect(EmailLog::where('status', EmailStatus::Failed)->count())->toBeGreaterThan(0);

    $partial = EmailLog::where('status', EmailStatus::Failed)
        ->get()
        ->first(fn ($log) => $log->recipients->contains('status', EmailStatus::Sent));
    expect($partial)->not->toBeNull();
    expect($partial->recipients->firstWhere('status', EmailStatus::Failed)->error_message)->not->toBeNull();
});
