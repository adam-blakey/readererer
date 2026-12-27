<?php

use App\Enums\UserRole;
use App\Features\MembermojoHistory;
use App\Features\MembermojoStaffLinks;
use App\Mail\VanDriverDatesChangedMail;
use App\Models\Ensemble;
use App\Models\InstrumentFamily;
use App\Models\MembermojoRun;
use App\Models\SetupGroup;
use App\Models\Term;
use App\Models\TermDate;
use App\Models\User;
use App\Services\MembermojoImporter;
use App\Settings\GeneralSettings;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Pennant\Feature;

beforeEach(function () {
    Storage::fake('local');
    Http::preventStrayRequests();
});

function membermojo_csv(): string
{
    return file_get_contents(base_path('tests/Fixtures/membermojo-members.csv'));
}

function import_membermojo(bool $overwrite = true, bool $archiveLeavers = false, ?string $csv = null): array
{
    return (new MembermojoImporter(MembermojoImporter::parse($csv ?? membermojo_csv()), $overwrite, $archiveLeavers))->import();
}

function membermojo_user(int $id): User
{
    return User::withTrashed()->where('membermojo_id', $id)->firstOrFail();
}

function configure_membermojo_download(): void
{
    $settings = app(GeneralSettings::class);
    $settings->membermojo_shortname = 'band';
    $settings->membermojo_email = 'robot@example.com';
    $settings->membermojo_password = 'secret';
    $settings->save();
    GeneralSettings::applyToConfig();
}

test('active members become users with their details, ensemble, instrument and setup group', function () {
    $orchestra = Ensemble::factory()->create(['name' => 'Orchestra']);
    $group = SetupGroup::factory()->create(['name' => 'Setup group 3']);
    $flute = make_instrument_family('Flute');

    $report = import_membermojo();

    $user = membermojo_user(788240);
    expect($user->only(['first_name', 'last_name', 'email', 'phone_number', 'address_line1', 'address_line2', 'address_city', 'address_post_code', 'emergency_contact_name', 'emergency_contact_number']))->toBe([
        'first_name' => 'Person',
        'last_name' => 'Surname',
        'email' => 'email@example.com',
        'phone_number' => '0123456789',
        'address_line1' => '123 Some Street',
        'address_line2' => 'Nottinghamshire',
        'address_city' => 'Nottingham',
        'address_post_code' => 'NG1 1AA',
        'emergency_contact_name' => 'Emergency Person',
        'emergency_contact_number' => '07123456789',
    ])
        ->and($user->setup_groups->modelKeys())->toBe([$group->id])
        ->and($user->role)->toBe(UserRole::Member)
        ->and($user->must_change_password)->toBeTrue()
        ->and($user->is_gift_aiding_subs)->toBeTrue()
        ->and($user->has_photo_permission)->toBeTrue()
        ->and($user->member_since->toDateString())->toBe('2018-06-24')
        ->and($user->membership_expires_on->toDateString())->toBe('2027-08-31')
        ->and($user->ensembles->pluck('id')->all())->toBe([$orchestra->id])
        ->and(InstrumentFamily::find($user->ensembles->first()->pivot->instrument_family_id)->name)->toBe('Clarinet');

    $second = membermojo_user(5295467);
    expect($second->phone_number)->toBe('07987654321')
        ->and($second->has_photo_permission)->toBeFalse()
        ->and($second->ensembles->first()->pivot->instrument_family_id)->toBe($flute->id);

    expect(membermojo_user(1173588)->role)->toBe(UserRole::Member)
        ->and(membermojo_user(1173588)->ensembles)->toBeEmpty()
        ->and(User::where('membermojo_id', 999)->exists())->toBeFalse()
        ->and($report['counts'])->toMatchArray(['Users created' => 3, 'Memberships added' => 2, 'Instrument families created' => 1, 'Rows left out as not active' => 1])
        ->and($report['warnings'])->toContain('No ensemble is called Helper, so 1 member was not added to one.', 'No setup group matches Group 4, so members in it kept the setup group they had.');
});

test('new members get an unusable password hashed at the lowest cost whatever the configured rounds', function () {
    Hash::setRounds(12);

    import_membermojo();

    expect(User::pluck('password')->map(fn (string $hash) => password_get_info($hash)['options']['cost'])->all())->toBe([4, 4, 4]);
});

test('a member is matched by email first and by Membermojo ID afterwards, keeping their role and password', function () {
    $existing = make_user(UserRole::Member, ['email' => 'Helper@Example.com', 'phone_number' => '111']);
    $password = $existing->password;

    import_membermojo();

    expect($existing->refresh()->membermojo_id)->toBe(1173588)
        ->and($existing->role)->toBe(UserRole::Member)
        ->and($existing->password)->toBe($password)
        ->and($existing->phone_number)->toBe('+447123456789');

    $report = import_membermojo(csv: str_replace('helper@example.com', 'moved@example.com', membermojo_csv()));

    expect($existing->refresh()->email)->toBe('moved@example.com')
        ->and(User::count())->toBe(3)
        ->and($report['counts'])->toMatchArray(['Users created' => 0, 'Users updated' => 1, 'Users unchanged' => 2])
        ->and($report['warnings'])->toContain('The email address of Helper Admin was changed to the one Membermojo holds.');
});

test('an admin linked by Membermojo ID keeps their email address while their other details update', function () {
    $admin = make_user(UserRole::Admin, ['email' => 'staff@example.com', 'membermojo_id' => 1173588, 'phone_number' => '111']);

    $report = (new MembermojoImporter(MembermojoImporter::parse(membermojo_csv())))->preview();

    expect($report['warnings'])->not->toContain('The email address of Helper Admin was changed to the one Membermojo holds.');

    import_membermojo();

    expect($admin->refresh()->email)->toBe('staff@example.com')
        ->and($admin->phone_number)->toBe('+447123456789');
});

test('a moderator with a matching email address is not linked, and the row is left out', function () {
    $moderator = make_user(UserRole::Moderator, ['email' => 'Helper@Example.com', 'first_name' => 'Kept', 'last_name' => 'Moderator']);

    $report = import_membermojo();

    expect($moderator->refresh()->membermojo_id)->toBeNull()
        ->and($moderator->first_name)->toBe('Kept')
        ->and(User::where('membermojo_id', 1173588)->exists())->toBeFalse()
        ->and($report['counts'])->toMatchArray(['Users created' => 2])
        ->and($report['warnings'])->toContain('Helper Admin has the email address of Kept Moderator, who is a moderator or admin, so they were left out. Moderators and admins are never linked to Membermojo automatically.');
});

test('with overwrite off only empty details are filled in', function () {
    $existing = make_user(UserRole::Member, ['email' => 'email@example.com', 'first_name' => 'Kept', 'phone_number' => null, 'address_line1' => null]);

    import_membermojo(overwrite: false);

    expect($existing->refresh()->first_name)->toBe('Kept')
        ->and($existing->phone_number)->toBe('0123456789')
        ->and($existing->address_line1)->toBe('123 Some Street')
        ->and($existing->membermojo_id)->toBe(788240);
});

test('the Membermojo setup group replaces a user\'s setup groups only when overwriting', function () {
    $group = SetupGroup::factory()->create(['name' => 'Setup group 3']);
    $others = SetupGroup::factory(2)->create();
    $kept = make_user(UserRole::Member, ['email' => 'email@example.com', 'setup_groups' => $others->modelKeys()]);

    import_membermojo(overwrite: false);

    expect($kept->refresh()->setup_groups->modelKeys())->toEqualCanonicalizing($others->modelKeys());

    import_membermojo();

    expect($kept->refresh()->setup_groups->modelKeys())->toBe([$group->id]);
});

test('an empty Membermojo value does not wipe what Readererer holds', function () {
    $group = SetupGroup::factory()->create();
    $existing = make_user(UserRole::Member, [
        'email' => 'email@example.com',
        'emergency_contact_address_line1' => '1 Kept Road',
        'is_gift_aiding_subs' => true,
        'has_photo_permission' => true,
        'setup_groups' => [$group->id],
    ]);

    import_membermojo(csv: str_replace(['Group 3', ',yes,', 'I have no objection to my photograph being used'], ['', ',,', ''], membermojo_csv()));

    expect($existing->refresh()->emergency_contact_address_line1)->toBe('1 Kept Road')
        ->and($existing->is_gift_aiding_subs)->toBeTrue()
        ->and($existing->has_photo_permission)->toBeTrue()
        ->and($existing->setup_groups()->pluck('setup_groups.id')->all())->toBe([$group->id]);
});

test('a "no" or "none" in Membermojo does replace what Readererer holds', function () {
    $existing = make_user(UserRole::Member, [
        'email' => 'email@example.com',
        'is_gift_aiding_subs' => true,
        'has_photo_permission' => true,
        'setup_groups' => [SetupGroup::factory()->create()->id],
    ]);

    import_membermojo(csv: str_replace(['Group 3', ',yes,', 'I have no objection to my photograph being used'], ['None', ',no,', 'Please do not use my photograph'], membermojo_csv()));

    expect($existing->refresh()->is_gift_aiding_subs)->toBeFalse()
        ->and($existing->has_photo_permission)->toBeFalse()
        ->and($existing->setup_groups()->exists())->toBeFalse();
});

test('members who have left are listed, and archived only when asked, never admins or unlinked users', function () {
    $leaver = make_user(UserRole::Member, ['membermojo_id' => 999, 'first_name' => 'Lapsed', 'last_name' => 'Member']);
    $admin = make_user(UserRole::Admin, ['membermojo_id' => 12345]);
    $unlinked = make_user();

    $report = import_membermojo();

    expect($report['leavers'])->toContain('Lapsed Member')
        ->and($report['counts']['Members who have left'])->toBe(2)
        ->and($leaver->refresh()->trashed())->toBeFalse();

    $report = import_membermojo(archiveLeavers: true);

    expect($leaver->refresh()->trashed())->toBeTrue()
        ->and($admin->refresh()->trashed())->toBeFalse()
        ->and($unlinked->refresh()->trashed())->toBeFalse()
        ->and($report['counts']['Users archived'])->toBe(1);
});

test('archiving a van driver emails the driver who takes over their dates, but previewing it does not', function () {
    Mail::fake();
    $group = SetupGroup::factory()->create();
    $leaver = make_user(UserRole::Member, ['membermojo_id' => 999]);
    $driver = make_user();
    $group->van_drivers()->attach([$leaver->id => ['sort' => 0], $driver->id => ['sort' => 1]]);
    TermDate::factory()->create(['term_id' => Term::factory(), 'setup_group_id' => $group->id, 'van_driver_id' => null, 'start_datetime' => now()->addWeek(), 'end_datetime' => now()->addWeek()->addHours(2)]);
    $importer = fn () => new MembermojoImporter(MembermojoImporter::parse(membermojo_csv()), true, true);

    $importer()->preview();
    Mail::assertNothingSent();

    $importer()->import();
    Mail::assertSentCount(1);
    Mail::assertSent(VanDriverDatesChangedMail::class, fn ($mail) => $mail->hasTo($driver->email) && $mail->termDates->count() === 1);
});

test('archiving a leaver turns off their two-factor login and ends their sessions', function () {
    $leaver = make_user(UserRole::Member, ['membermojo_id' => 999, 'two_factor_secret' => 'SECRET', 'remember_token' => 'remember']);
    config(['session.driver' => 'database']);
    DB::table('sessions')->insert(['id' => 'abc', 'user_id' => $leaver->id, 'payload' => '', 'last_activity' => time()]);

    import_membermojo(archiveLeavers: true);

    expect($leaver->refresh()->trashed())->toBeTrue()
        ->and($leaver->two_factor_secret)->toBeNull()
        ->and($leaver->remember_token)->not->toBe('remember')
        ->and(DB::table('sessions')->count())->toBe(0);
});

test('an archived user is left alone and a clashing email address is not imported', function () {
    $archived = make_user(UserRole::Member, ['email' => 'email@example.com', 'first_name' => 'Archived']);
    $archived->delete();
    make_user(UserRole::Member, ['email' => 'another@example.com', 'membermojo_id' => 4]);

    $report = import_membermojo();

    expect($archived->refresh()->first_name)->toBe('Archived')
        ->and($archived->trashed())->toBeTrue()
        ->and(membermojo_user(5295467)->email)->toBeNull()
        ->and($report['warnings'])->toContain(
            'Person Surname is archived in Readererer, so they were left alone. Unarchive them to import their details.',
            'Another Person has the same email address as another user, so their email address was not imported.',
        );
});

test('the preview saves nothing', function () {
    Ensemble::factory()->create(['name' => 'Orchestra']);
    make_user(UserRole::Member, ['membermojo_id' => 999]);

    $report = (new MembermojoImporter(MembermojoImporter::parse(membermojo_csv()), true, true))->preview();

    expect($report['counts'])->toMatchArray(['Users created' => 3, 'Users archived' => 1])
        ->and(User::withTrashed()->count())->toBe(1)
        ->and(User::count())->toBe(1)
        ->and(InstrumentFamily::count())->toBe(0);
});

test('a file that is not a members download, or has no active members, is refused', function (string $csv) {
    expect(fn () => MembermojoImporter::parse($csv))->toThrow(ValidationException::class);
})->with([
    'html' => '<html><body>Sign in</body></html>',
    'no active members' => "\"First name\",\"Last name\",Email,\"Membership state\",\"membermojo ID\"\nA,B,a@example.com,Expired,1\n",
]);

test('a file with a row that cannot be read is refused by line, so its member is not archived as a leaver', function (string $row, string $lines) {
    $member = make_user(UserRole::Member, ['membermojo_id' => 7]);
    $csv = "\"First name\",\"Last name\",Email,\"Membership state\",\"membermojo ID\"\nA,\"B\nC\",a@example.com,Active,1\n\n".$row;

    expect(fn () => import_membermojo(archiveLeavers: true, csv: $csv))->toThrow(ValidationException::class, $lines.' of the file could not be read')
        ->and($member->refresh()->trashed())->toBeFalse()
        ->and(User::count())->toBe(1);
})->with([
    'an extra column' => ["D,E,d@example.com,Active,7,extra\nF,G,f@example.com,Active,8\n", 'Line 5'],
    'a missing column' => ["F,G,f@example.com,Active,8\nD,E,d@example.com,7\n", 'Line 6'],
    'an active member without a numeric ID' => ["D,E,d@example.com,Active,m7\nF,G,f@example.com,Active,\n", 'Lines 5, 6'],
]);

test('blank lines and rows that are not active are left out whatever their ID', function () {
    $report = import_membermojo(csv: "\"First name\",\"Last name\",Email,\"Membership state\",\"membermojo ID\"\n\nA,B,a@example.com,Active,1\nC,D,c@example.com,Pending,\n\n");

    expect($report['counts'])->toMatchArray(['Users created' => 1, 'Rows left out as not active' => 1]);
});

test('the page needs an admin', function () {
    $this->actingAs(make_user(UserRole::Moderator))->get('/settings/membermojo')->assertForbidden();
    $this->actingAs(make_user(UserRole::Admin))->get('/settings/membermojo')->assertOk()->assertSee('Scheduled download');
    $this->actingAs(make_user(UserRole::Admin))->get('/settings')->assertSee(route('settings.membermojo'));

});

test('an upload is previewed, then imported on confirmation and deleted', function () {
    $admin = make_user(UserRole::Admin);
    $upload = UploadedFile::fake()->createWithContent('members.csv', membermojo_csv());

    $this->actingAs($admin)->post('/settings/membermojo/preview', ['export' => $upload, 'overwrite' => '1'])->assertRedirect('/settings/membermojo');

    expect(User::count())->toBe(1)->and(Storage::disk('local')->files('imports'))->toHaveCount(1);
    $this->actingAs($admin)->get('/settings/membermojo')->assertSee('Preview')->assertSee('Existing details will be overwritten.');

    $this->actingAs($admin)->post('/settings/membermojo')->assertRedirect('/settings/membermojo');

    expect(User::count())->toBe(4)->and(Storage::disk('local')->files('imports'))->toBeEmpty();
    $this->actingAs($admin)->post('/settings/membermojo')->assertSessionHasErrors('export');
});

test('an upload that is never confirmed is deleted by the schedule after an hour', function () {
    $sweep = fn () => collect(app(Schedule::class)->events())->firstWhere('description', 'delete-abandoned-imports')->run(app());

    $this->actingAs(make_user(UserRole::Admin))
        ->post('/settings/membermojo/preview', ['export' => UploadedFile::fake()->createWithContent('members.csv', membermojo_csv())]);

    $this->travel(59)->minutes();
    $sweep();
    expect(Storage::disk('local')->files('imports'))->toHaveCount(1);

    $this->travel(2)->minutes();
    $sweep();
    expect(Storage::disk('local')->files('imports'))->toBeEmpty();
    $this->post('/settings/membermojo')->assertSessionHasErrors('export');
});

test('the scheduled download signs in, keeps the cookies and imports the members', function () {
    configure_membermojo_download();
    Http::fake([
        'membermojo.co.uk/band/signin_password' => Http::response('', 200, ['Set-Cookie' => 'session=abc; Path=/; Secure']),
        'membermojo.co.uk/band/membership/download_members' => Http::response(membermojo_csv()),
    ]);

    $this->artisan('membermojo:sync')->assertSuccessful();

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/signin_password') && $request['email'] === 'robot@example.com' && $request['password'] === 'secret');
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/download_members') && $request->header('Cookie') === ['session=abc']);

    $settings = app(GeneralSettings::class)->refresh();
    expect(User::count())->toBe(3)
        ->and($settings->membermojo_status['ok'])->toBeTrue()
        ->and($settings->membermojo_status['counts']['Users created'])->toBe(3)
        ->and($settings->membermojo_cookies[0]['Value'])->toBe('abc')
        ->and(DB::table('settings')->where('name', 'membermojo_password')->value('payload'))->not->toContain('secret');
});

test('settings an admin saves while a download or its import runs are kept', function () {
    configure_membermojo_download();
    $save = fn (string $name) => DB::table('settings')->where('name', $name)->update(['payload' => json_encode('saved meanwhile')]);
    Http::fake(function () use ($save) {
        $save('name');

        return Http::response(membermojo_csv());
    });
    DB::listen(fn ($query) => str_starts_with($query->sql, 'insert into "membermojo_runs"') ? $save('google_client_id') : null);

    $this->artisan('membermojo:sync')->assertSuccessful();

    $settings = app(GeneralSettings::class)->refresh();
    expect($settings->name)->toBe('saved meanwhile')
        ->and($settings->google_client_id)->toBe('saved meanwhile')
        ->and($settings->membermojo_status['ok'])->toBeTrue()
        ->and($settings->membermojo_cookies)->toBe([]);
});

test('a download that returns a sign-in page is recorded as failed and imports nothing', function () {
    configure_membermojo_download();
    Http::fake(['*' => Http::response('<html>Verify your browser</html>')]);

    $this->artisan('membermojo:sync')->assertFailed();

    expect(User::count())->toBe(0)->and(app(GeneralSettings::class)->refresh()->membermojo_status['ok'])->toBeFalse();
    $this->actingAs(make_user(UserRole::Admin))->get('/settings/membermojo')->assertSee('Last download failed')->assertSee('Verification link');
});

test('nothing is requested until the download is set up', function () {
    Http::fake();

    $this->artisan('membermojo:sync')->assertSuccessful();

    Http::assertNothingSent();
});

test('a verification link is posted with the CSRF token and then the members are downloaded', function () {
    configure_membermojo_download();
    Http::fake([
        'membermojo.co.uk/verify/*' => Http::response('', 200, ['Set-Cookie' => 'verified=yes; Path=/']),
        'membermojo.co.uk/band/signin_password' => Http::response(''),
        'membermojo.co.uk/band/membership/download_members' => Http::response(membermojo_csv()),
        'membermojo.co.uk' => Http::response('<script>{"csrf_token":"tok123"}</script>'),
    ]);

    $this->actingAs(make_user(UserRole::Admin))
        ->post('/settings/membermojo/verify', ['verification_link' => 'https://membermojo.co.uk/verify/xyz'])
        ->assertRedirect('/settings/membermojo');

    Http::assertSent(fn (Request $request) => $request->url() === 'https://membermojo.co.uk/verify/xyz' && $request['csrf_token'] === 'tok123');
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/download_members') && $request->header('Cookie') === ['verified=yes']);
    expect(User::where('membermojo_id', 788240)->exists())->toBeTrue();
});

test('a verification link to another site is refused', function () {
    configure_membermojo_download();
    Http::fake();

    $this->actingAs(make_user(UserRole::Admin))
        ->post('/settings/membermojo/verify', ['verification_link' => 'https://membermojo.co.uk.example.com/verify'])
        ->assertSessionHasErrors('verification_link');

    Http::assertNothingSent();
});

test('saving the download settings keeps a saved password and forgets the cookies when the account changes', function () {
    configure_membermojo_download();
    $settings = app(GeneralSettings::class);
    $settings->membermojo_cookies = [['Name' => 'session', 'Value' => 'abc', 'Domain' => 'membermojo.co.uk']];
    $settings->save();
    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)->put('/settings/membermojo/download', ['membermojo_shortname' => 'band', 'membermojo_email' => 'robot@example.com', 'membermojo_password' => ''])->assertSessionHasNoErrors();

    expect($settings->refresh()->membermojo_password)->toBe('secret')
        ->and($settings->membermojo_cookies)->not->toBeNull()
        ->and($settings->membermojo_overwrite)->toBeFalse();

    $this->actingAs($admin)->put('/settings/membermojo/download', ['membermojo_shortname' => 'band', 'membermojo_email' => 'other@example.com', 'membermojo_overwrite' => '1']);

    expect($settings->refresh()->membermojo_cookies)->toBeNull()->and($settings->membermojo_overwrite)->toBeTrue();

    $this->actingAs($admin)->put('/settings/membermojo/download', ['membermojo_shortname' => '../evil', 'membermojo_email' => 'other@example.com'])->assertSessionHasErrors('membermojo_shortname');
});

test('the scheduled download runs at the saved time', function () {
    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)->put('/settings/membermojo/download', ['membermojo_time' => '25:00'])->assertSessionHasErrors('membermojo_time');
    $this->actingAs($admin)->put('/settings/membermojo/download', ['membermojo_time' => '6:05pm'])->assertSessionHasNoErrors();
    GeneralSettings::applyToConfig();
    require base_path('routes/console.php');

    $event = collect(app(Schedule::class)->events())->last(fn ($event) => str_contains($event->command, 'membermojo:sync'));
    expect(app(GeneralSettings::class)->refresh()->membermojo_time)->toBe('18:05')
        ->and($event->expression)->toBe('5 18 * * *');
});

test('an import is recorded and logged with IDs and field names but no personal data', function () {
    Log::spy();
    Ensemble::factory()->create(['name' => 'Orchestra']);
    $admin = make_user(UserRole::Admin);
    $updated = make_user(UserRole::Member, ['email' => 'helper@example.com', 'first_name' => 'Helper', 'last_name' => 'Admin']);
    make_user(UserRole::Moderator, ['email' => 'another@example.com']);
    $leaver = make_user(UserRole::Member, ['membermojo_id' => 999]);

    $this->actingAs($admin)->post('/settings/membermojo/preview', ['export' => UploadedFile::fake()->createWithContent('members.csv', membermojo_csv()), 'overwrite' => '1', 'archive_leavers' => '1']);
    expect(MembermojoRun::count())->toBe(0);
    $this->actingAs($admin)->post('/settings/membermojo')->assertSessionHasNoErrors();

    $run = MembermojoRun::sole();
    expect($run->only(['source', 'user_id', 'error']))->toBe(['source' => 'upload', 'user_id' => $admin->id, 'error' => null])
        ->and($run->report['options'])->toBe(['overwrite' => true, 'archive_leavers' => true])
        ->and($run->report['changes']['created'])->toBe([membermojo_user(788240)->id])
        ->and($run->report['changes']['updated'][$updated->id])->toContain('phone_number', 'membermojo_id')
        ->and($run->report['changes']['updated'][$updated->id])->not->toContain('first_name')
        ->and($run->report['changes']['archived'])->toBe([$leaver->id])
        ->and($run->report['issues'])->toMatchArray(['Left out: a moderator or admin has the same email address' => [5295467], 'Ensemble not found' => [1173588]]);

    $stored = json_encode($run->report);
    foreach (['Surname', 'Another', 'Helper', '@example.com', '0123456789', 'Some Street'] as $personal) {
        expect($stored)->not->toContain($personal);
    }

    Log::shouldHaveReceived('info')->with('Membermojo import finished', ['source' => 'upload'] + $run->report)->once();
});

test('a membership change on its own counts as an update', function () {
    import_membermojo();
    Ensemble::factory()->create(['name' => 'Orchestra']);

    $report = import_membermojo();

    expect($report['counts'])->toMatchArray(['Users updated' => 2, 'Users unchanged' => 1])
        ->and($report['changes']['updated'][membermojo_user(788240)->id])->toBe(['ensembles']);
});

test('failed imports are recorded with a reason, and only unexpected ones are reported', function (Closure $fake, string $error, bool $reported) {
    configure_membermojo_download();
    Exceptions::fake();
    $fake();

    $this->artisan('membermojo:sync')->assertFailed();

    expect(MembermojoRun::sole()->only(['source', 'user_id', 'report']))->toBe(['source' => 'download', 'user_id' => null, 'report' => null])
        ->and(MembermojoRun::sole()->error)->toStartWith($error);
    Exceptions::assertReportedCount($reported ? 1 : 0);
})->with([
    'not the member list' => [fn () => Http::fake(['*' => Http::response('<html>')]), 'Membermojo did not return the member list.', false],
    'a row that cannot be read' => [fn () => Http::fake(['*' => Http::response(membermojo_csv()."broken,row\n")]), 'Line 6 of the file could not be read', false],
    'no connection' => [fn () => Http::fake(['*' => Http::failedConnection()]), 'Membermojo could not be reached.', false],
    'a bug' => [function () {
        Http::fake(['*' => Http::response(membermojo_csv())]);
        DB::listen(fn ($query) => str_starts_with($query->sql, 'insert into "users"') ? throw new RuntimeException('Broken') : null);
    }, 'Something went wrong during the import.', true],
]);

test('the import history shows who was changed, only while its flag is on', function () {
    $admin = make_user(UserRole::Admin);
    make_user(UserRole::Moderator, ['email' => 'another@example.com']);
    MembermojoRun::finished('upload', import_membermojo());
    MembermojoRun::failed('download', 'Membermojo could not be reached.', new RuntimeException);

    $this->actingAs($admin)->get('/settings/membermojo')->assertDontSee('Import history');

    config(['app.readererer_feature_flags.'.MembermojoHistory::class => ['enabled' => true]]);
    Feature::flushCache();

    $this->actingAs($admin)->get('/settings/membermojo')
        ->assertSeeInOrder(['Import history', 'Failed', 'Membermojo could not be reached.', 'Imported', 'Users created', 'Person Surname', 'Left out: a moderator or admin has the same email address', 'Membermojo member 5295467']);
});

test('an ensemble\'s Membermojo name decides which group joins it, ahead of another ensemble\'s own name', function () {
    Ensemble::factory()->create(['name' => 'Orchestra']);
    $mapped = Ensemble::factory()->create(['name' => 'Symphony', 'membermojo_name' => 'orchestra']);
    $helpers = Ensemble::factory()->create(['name' => 'Volunteers', 'membermojo_name' => 'Helper']);

    $report = import_membermojo();

    expect(membermojo_user(788240)->ensembles->modelKeys())->toBe([$mapped->id])
        ->and(membermojo_user(1173588)->ensembles->modelKeys())->toBe([$helpers->id])
        ->and($report['issues'])->not->toHaveKey('Ensemble not found');
});

test('the Membermojo name is on the ensemble forms only once the Membermojo account is saved, and is kept when the form leaves it out', function () {
    $ensemble = Ensemble::factory()->create();
    $other = Ensemble::factory()->create(['membermojo_name' => 'Helper']);
    $details = ['name' => $ensemble->name, 'slug' => $ensemble->slug];
    $this->actingAs(make_user(UserRole::Admin));

    foreach ([route('ensembles.create'), route('ensembles.edit', $ensemble)] as $url) {
        $this->get($url)->assertOk()->assertDontSee('name="membermojo_name"', false);
    }

    configure_membermojo_download();

    foreach ([route('ensembles.create'), route('ensembles.edit', $ensemble)] as $url) {
        $this->get($url)->assertOk()->assertSee('name="membermojo_name"', false);
    }

    $this->post(route('ensembles.store'), ['name' => 'Strings', 'membermojo_name' => 'String group'])->assertSessionHasNoErrors();
    $this->put(route('ensembles.update', $ensemble), $details + ['membermojo_name' => $other->membermojo_name])->assertSessionHasErrors('membermojo_name');
    $this->put(route('ensembles.update', $ensemble), $details + ['membermojo_name' => 'Orchestra'])->assertSessionHasNoErrors();
    $this->put(route('ensembles.update', $ensemble), $details)->assertSessionHasNoErrors();

    expect(Ensemble::firstWhere('name', 'Strings')->membermojo_name)->toBe('String group')
        ->and($ensemble->refresh()->membermojo_name)->toBe('Orchestra');

    $this->put(route('ensembles.update', $ensemble), $details + ['membermojo_name' => ''])->assertSessionHasNoErrors();

    expect($ensemble->refresh()->membermojo_name)->toBeNull();
});

test('an admin approves linking a moderator from the preview, and the import then updates their details but not their email address', function () {
    config(['app.readererer_feature_flags' => [MembermojoStaffLinks::class => ['enabled' => true]]]);
    Feature::flushCache();
    $admin = make_user(UserRole::Admin);
    $moderator = make_user(UserRole::Moderator, ['email' => 'Helper@Example.com', 'phone_number' => '111']);

    $this->actingAs($admin)->post('/settings/membermojo/preview', ['export' => UploadedFile::fake()->createWithContent('members.csv', membermojo_csv()), 'overwrite' => '1']);
    $this->get('/settings/membermojo')->assertSee('Moderators and admins to link')->assertSee('Membermojo member 1173588');
    expect($moderator->refresh()->membermojo_id)->toBeNull();

    $this->post('/settings/membermojo/link', ['membermojo_id' => 788240])->assertSessionHasErrors('membermojo_id');
    $this->post('/settings/membermojo/link', ['membermojo_id' => 1173588])->assertSessionHasNoErrors()->assertRedirect('/settings/membermojo');

    expect($moderator->refresh()->membermojo_id)->toBe(1173588)->and($moderator->phone_number)->toBe('111');
    $this->get('/settings/membermojo')->assertDontSee('Moderators and admins to link')->assertDontSee('so they were left out');

    $this->post('/settings/membermojo')->assertSessionHasNoErrors();

    expect($moderator->refresh()->phone_number)->toBe('+447123456789')
        ->and($moderator->email)->toBe('Helper@Example.com')
        ->and($moderator->role)->toBe(UserRole::Moderator);
});

test('a link offered by the scheduled download is refused once the Membermojo member belongs to someone else', function () {
    config(['app.readererer_feature_flags' => [MembermojoStaffLinks::class => ['enabled' => true]]]);
    Feature::flushCache();
    configure_membermojo_download();
    Http::fake(['*' => Http::response(membermojo_csv())]);
    $admin = make_user(UserRole::Admin, ['email' => 'helper@example.com']);
    $this->artisan('membermojo:sync')->assertSuccessful();

    $this->actingAs($admin)->get('/settings/membermojo')->assertSee('Moderators and admins to link');
    make_user(UserRole::Member, ['membermojo_id' => 1173588])->delete();

    $this->get('/settings/membermojo')->assertDontSee('Moderators and admins to link');
    $this->post('/settings/membermojo/link', ['membermojo_id' => 1173588])->assertSessionHasErrors('membermojo_id');
    expect($admin->refresh()->membermojo_id)->toBeNull();
});

test('moderators and admins cannot be linked while the flag is off, or by a moderator', function () {
    configure_membermojo_download();
    Http::fake(['*' => Http::response(membermojo_csv())]);
    $moderator = make_user(UserRole::Moderator, ['email' => 'helper@example.com']);
    $this->artisan('membermojo:sync')->assertSuccessful();

    $this->actingAs(make_user(UserRole::Admin))->get('/settings/membermojo')->assertDontSee('Moderators and admins to link');
    $this->post('/settings/membermojo/link', ['membermojo_id' => 1173588])->assertStatus(400);

    config(['app.readererer_feature_flags' => [MembermojoStaffLinks::class => ['enabled' => true]]]);
    Feature::flushCache();
    $this->actingAs($moderator)->post('/settings/membermojo/link', ['membermojo_id' => 1173588])->assertForbidden();
    expect($moderator->refresh()->membermojo_id)->toBeNull();
});
