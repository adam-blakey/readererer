<?php

use App\Enums\UserRole;
use App\Features\FewerPasswordPrompts;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Pennant\Feature;

beforeEach(fn () => $this->withSession(['auth.password_confirmed_at' => 0]));

test('sensitive pages open without the password', function (string $route) {

    $this->actingAs(make_user(UserRole::Admin))
        ->get(route($route))
        ->assertOk();
})->with(['settings.edit', 'settings.import', 'feature-flags.edit']);

test('saving sensitive changes asks for the password', function () {

    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('feature-flags.update'))
        ->assertRedirect(route('password.confirm'));
});

test('resetting a setting asks for the password', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->delete(route('settings.reset', 'name'))
        ->assertRedirect(route('password.confirm'));
});

test('saving sensitive changes works once the password has been confirmed', function () {

    $this->actingAs(make_user(UserRole::Admin))
        ->withSession(['auth.password_confirmed_at' => time()])
        ->put(route('feature-flags.update'))
        ->assertRedirect()
        ->assertSessionHasNoErrors();
});

test('confirming the password for a form with a password returns to the form and keeps the rest of what was typed', function () {
    $admin = make_user(UserRole::Admin);

    $this->actingAs($admin)
        ->from(route('feature-flags.edit'))
        ->put(route('feature-flags.update'), ['typed' => 'kept', 'password' => 'secret'])
        ->assertRedirect(route('password.confirm'));

    submit_confirm_password_form($this, 'password')
        ->assertRedirect(route('feature-flags.edit'))
        ->assertSessionHasInput('typed', 'kept')
        ->assertSessionMissing('_old_input.password');
});

test('editing a user opens without the password but saving asks a moderator for it', function () {
    $moderator = make_user(UserRole::Moderator);
    $user = make_user();

    $this->actingAs($moderator)
        ->get(route('users.edit', $user))
        ->assertOk();

    $this->actingAs($moderator)
        ->put(route('users.update', $user), ['name' => 'New name'])
        ->assertRedirect(route('password.confirm'));
});

test('members saving their own profile are not asked for the password', function () {
    $member = make_user();

    $this->actingAs($member)
        ->put(route('users.update', $member))
        ->assertSessionHasErrors('first_name');
});

test('erasing a user asks for the password', function () {
    $user = make_user();

    $this->actingAs(make_user(UserRole::Admin))
        ->delete(route('users.erase', $user), ['confirm_name' => $user->name])
        ->assertRedirect(route('password.confirm'));

    expect($user->fresh()->username)->not->toBe("erased-{$user->id}");
});

test('creating or archiving a user asks for the password', function () {
    $user = make_user();
    $moderator = make_user(UserRole::Moderator);

    $this->actingAs($moderator)
        ->post(route('users.store'), ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'role' => UserRole::Member->value])
        ->assertRedirect(route('password.confirm'));
    $this->actingAs($moderator)
        ->delete(route('users.destroy', $user))
        ->assertRedirect(route('password.confirm'));

    expect(User::where('first_name', 'Ada')->exists())->toBeFalse()
        ->and($user->fresh()->trashed())->toBeFalse();
});

function submit_confirm_password_form($test, string $password)
{
    $document = new DOMDocument;
    @$document->loadHTML($test->get(route('password.confirm'))->getContent());
    $form = (new DOMXPath($document))->query('//form[.//input[@type="password"]]')->item(0);

    $fields = [];
    foreach ($form->getElementsByTagName('input') as $input) {
        $fields[$input->getAttribute('name')] = $input->getAttribute('type') === 'password' ? $password : $input->getAttribute('value');
    }

    return $test->post($form->getAttribute('action'), $fields);
}

test('confirming the password saves the change that asked for it', function () {
    $moderator = make_user(UserRole::Moderator);
    $user = make_user();
    $input = ['first_name' => $user->first_name, 'last_name' => $user->last_name, 'email' => 'changed@example.com', 'role' => $user->role->value];

    $this->actingAs($moderator)
        ->from(route('users.edit', $user))
        ->put(route('users.update', $user), $input)
        ->assertRedirect(route('password.confirm'));

    submit_confirm_password_form($this, 'password')
        ->assertRedirect(route('users.show', $user))
        ->assertSessionHasNoErrors();

    expect($user->fresh()->email)->toBe('changed@example.com');
});

test('confirming a password that starts or ends with a space saves the change', function () {
    $this->actingAs(make_user(UserRole::Admin, ['password' => ' spaced password ']))
        ->put(route('feature-flags.update'))
        ->assertRedirect(route('password.confirm'));

    submit_confirm_password_form($this, ' spaced password ')
        ->assertSessionHasNoErrors()
        ->assertSessionHas('auth.password_confirmed_at');
});

test('a change that fails validation after confirming the password returns to its form', function () {
    $moderator = make_user(UserRole::Moderator);
    $user = make_user();

    $this->actingAs($moderator)
        ->from(route('users.edit', $user))
        ->put(route('users.update', $user), ['first_name' => 'Kept', 'email' => 'not-an-email'])
        ->assertRedirect(route('password.confirm'));

    submit_confirm_password_form($this, 'password')
        ->assertRedirect(route('users.edit', $user))
        ->assertSessionHasErrors('email')
        ->assertSessionHasInput('first_name', 'Kept');
});

test('a wrong password does not save the change', function () {
    $moderator = make_user(UserRole::Moderator);
    $user = make_user();
    $email = $user->email;

    $this->actingAs($moderator)
        ->put(route('users.update', $user), ['first_name' => $user->first_name, 'last_name' => $user->last_name, 'email' => 'changed@example.com', 'role' => $user->role->value])
        ->assertRedirect(route('password.confirm'));

    submit_confirm_password_form($this, 'wrong-password')
        ->assertRedirect(route('password.confirm'))
        ->assertSessionHasErrors('password');

    expect($user->fresh()->email)->toBe($email);
});

test('the confirm page sends a forgotten password to the reset link page, not the change password page', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->get(route('password.confirm'))
        ->assertSee('href="'.route('password.request').'">'.__('Forgotten it? Email yourself a reset link'), false)
        ->assertDontSee(__('I forgot password'));
});

test('an admin with no email confirms with their own password, not a shared login\'s', function () {
    make_user(UserRole::Ensemble, ['email' => null, 'password' => 'shared-password']);
    $admin = make_user(UserRole::Admin, ['email' => null]);
    $user = make_user();
    $input = ['first_name' => $user->first_name, 'last_name' => $user->last_name, 'email' => 'changed@example.com', 'role' => $user->role->value];

    $this->actingAs($admin)
        ->put(route('users.update', $user), $input)
        ->assertRedirect(route('password.confirm'));

    submit_confirm_password_form($this, 'shared-password')
        ->assertRedirect(route('password.confirm'))
        ->assertSessionHasErrors('password');

    expect($user->fresh()->email)->not->toBe('changed@example.com');

    submit_confirm_password_form($this, 'password')
        ->assertRedirect(route('users.show', $user));

    expect($user->fresh()->email)->toBe('changed@example.com');
});

test('secrets in a refused change are not kept in the session', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->from(route('settings.edit'))
        ->put(route('settings.update'), ['typed' => 'kept', 'google_client_secret' => 'client-secret', 'membermojo_password' => 'mojo', 'Api_Token' => 'token'])
        ->assertRedirect(route('password.confirm'))
        ->assertSessionHas('password_confirm', fn (array $pending) => $pending['input'] === ['typed' => 'kept'] && $pending['url'] === null);

    submit_confirm_password_form($this, 'password')
        ->assertRedirect(route('settings.edit'))
        ->assertSessionHasInput('typed', 'kept')
        ->assertSessionMissing('_old_input.google_client_secret');
});

test('an empty secret field does not stop a change being saved after confirming', function () {
    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('feature-flags.update'), ['google_client_secret' => ''])
        ->assertSessionHas('password_confirm.url', route('feature-flags.update'));
});

test('a change waiting for the password is not saved once it has expired', function () {
    $moderator = make_user(UserRole::Moderator);
    $user = make_user();
    $email = $user->email;

    $this->actingAs($moderator)
        ->put(route('users.update', $user), ['first_name' => $user->first_name, 'last_name' => $user->last_name, 'email' => 'changed@example.com', 'role' => $user->role->value])
        ->assertRedirect(route('password.confirm'));

    $this->travel(11)->minutes();

    $this->put(route('users.update', $user), ['confirm_password' => 'password'])
        ->assertRedirect(route('password.confirm'))
        ->assertSessionMissing('password_confirm');

    expect($user->fresh()->email)->toBe($email);
});

test('a change waiting for the password is only saved with the same method', function () {
    $moderator = make_user(UserRole::Moderator);
    $user = make_user();
    $email = $user->email;

    $this->actingAs($moderator)
        ->put(route('users.update', $user), ['first_name' => $user->first_name, 'last_name' => $user->last_name, 'email' => 'changed@example.com', 'role' => $user->role->value])
        ->assertRedirect(route('password.confirm'));

    $this->patch(route('users.update', $user), ['confirm_password' => 'password'])
        ->assertRedirect(route('password.confirm'));

    expect($user->fresh()->email)->toBe($email);
});

function enable_fewer_password_prompts(): void
{
    config(['app.readererer_feature_flags' => [FewerPasswordPrompts::class => ['enabled' => true]]]);
    Feature::flushCache();
}

test('with fewer password prompts, routine changes to users are saved without the password', function () {
    enable_fewer_password_prompts();
    $moderator = make_user(UserRole::Moderator);
    $user = make_user();

    $this->actingAs($moderator)
        ->put(route('users.update', $user), ['first_name' => 'Changed', 'last_name' => $user->last_name, 'email' => strtoupper($user->email), 'role' => $user->role->value])
        ->assertRedirect(route('users.show', $user));
    expect($user->fresh()->first_name)->toBe('Changed');

    $this->post(route('users.store'), ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'role' => UserRole::Member->value])
        ->assertSessionHasNoErrors();
    expect(User::where('first_name', 'Ada')->exists())->toBeTrue();

    $this->delete(route('users.destroy', $user))->assertSessionHasNoErrors();
    expect($user->fresh()->trashed())->toBeTrue();
});

test('with fewer password prompts, a change of role or email address still asks for the password', function (array $change) {
    enable_fewer_password_prompts();
    $user = make_user();

    $this->actingAs(make_user(UserRole::Admin))
        ->put(route('users.update', $user), [...['first_name' => $user->first_name, 'last_name' => $user->last_name, 'email' => $user->email, 'role' => $user->role->value], ...$change])
        ->assertRedirect(route('password.confirm'));
})->with([
    'role' => [['role' => UserRole::Moderator->value]],
    'email' => [['email' => 'changed@example.com']],
]);

test('with fewer password prompts, creating a moderator and saving settings still ask for the password', function () {
    enable_fewer_password_prompts();

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('users.store'), ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'role' => UserRole::Moderator->value])
        ->assertRedirect(route('password.confirm'));

    $this->put(route('feature-flags.update'))->assertRedirect(route('password.confirm'));
    $this->put(route('settings.update'))->assertRedirect(route('password.confirm'));
});

test('confirming the password saves a profile picture uploaded with the change', function () {
    Storage::fake('public');
    Storage::fake('local');
    $moderator = make_user(UserRole::Moderator);
    $user = make_user();

    $this->actingAs($moderator)
        ->from(route('users.edit', $user))
        ->put(route('users.update', $user), ['first_name' => $user->first_name, 'last_name' => $user->last_name, 'email' => $user->email, 'role' => $user->role->value, 'image' => UploadedFile::fake()->image('picture.png', 40, 40)])
        ->assertRedirect(route('password.confirm'));

    expect(Storage::disk('local')->files('password-confirm'))->toHaveCount(1);

    submit_confirm_password_form($this, 'password')
        ->assertRedirect(route('users.show', $user))
        ->assertSessionHasNoErrors();

    Storage::disk('public')->assertExists($user->fresh()->image);
    expect(Storage::disk('local')->files('password-confirm'))->toBeEmpty();
});

test('an upload waiting for the password is deleted when another change replaces it', function () {
    Storage::fake('local');

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('settings.membermojo.preview'), ['export' => UploadedFile::fake()->createWithContent('members.csv', 'a,b')])
        ->assertRedirect(route('password.confirm'));

    $this->put(route('feature-flags.update'))->assertRedirect(route('password.confirm'));

    expect(Storage::disk('local')->files('password-confirm'))->toBeEmpty();
});

test('with fewer password prompts, confirming the password saves the refused change', function () {
    enable_fewer_password_prompts();
    $user = make_user();

    $this->actingAs(make_user(UserRole::Admin))
        ->from(route('users.edit', $user))
        ->put(route('users.update', $user), ['first_name' => $user->first_name, 'last_name' => $user->last_name, 'email' => $user->email, 'role' => UserRole::Moderator->value])
        ->assertRedirect(route('password.confirm'));

    submit_confirm_password_form($this, 'password')->assertSessionHasNoErrors();

    expect($user->fresh()->role)->toBe(UserRole::Moderator);
});

test('a user who may not make the change has no files kept', function (UserRole $role, string $route) {
    Storage::fake('local');

    $this->actingAs(make_user($role))
        ->post(route($route), ['export' => UploadedFile::fake()->create('members.csv', 1)])
        ->assertForbidden();

    expect(Storage::disk('local')->files('password-confirm'))->toBeEmpty();
})->with([UserRole::Guest, UserRole::Ensemble, UserRole::Member])->with(['users.store', 'settings.membermojo.preview']);

test('refused uploads are limited per user', function () {
    Storage::fake('local');
    $this->actingAs(make_user(UserRole::Admin));
    $upload = fn () => $this->post(route('settings.membermojo.preview'), ['export' => UploadedFile::fake()->create('members.csv', 1)]);

    foreach (range(1, 10) as $attempt) {
        $upload()->assertRedirect(route('password.confirm'));
    }

    $upload()->assertTooManyRequests();
});

test('abandoned uploads are deleted by the schedule once they expire', function () {
    Storage::fake('local');
    $sweep = fn () => collect(app(Schedule::class)->events())->firstWhere('description', 'delete-expired-password-confirm-files')->run(app());

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('settings.membermojo.preview'), ['export' => UploadedFile::fake()->createWithContent('members.php', '<?php')]);
    $this->post(route('logout'));

    $sweep();
    expect(Storage::disk('local')->files('password-confirm'))->toHaveCount(1)
        ->and(Storage::disk('local')->files('password-confirm')[0])->not->toContain('.');

    $this->travel(11)->minutes();
    $sweep();
    expect(Storage::disk('local')->files('password-confirm'))->toBeEmpty();
});

test('confirming on the plain confirm page deletes the upload that was waiting', function () {
    Storage::fake('local');

    $this->actingAs(make_user(UserRole::Admin))
        ->post(route('settings.membermojo.preview'), ['export' => UploadedFile::fake()->create('members.csv', 1), 'typed' => 'kept']);

    $this->post(route('password.confirm'), ['password' => 'password'])->assertSessionHasInput('typed', 'kept');

    expect(Storage::disk('local')->files('password-confirm'))->toBeEmpty();
});

test('a picture that failed to upload or has gone is reported instead of dropped', function (int $error) {
    Storage::fake('local');
    $user = make_user();
    $picture = UploadedFile::fake()->image('picture.png');

    $this->actingAs(make_user(UserRole::Moderator))
        ->from(route('users.edit', $user))
        ->put(route('users.update', $user), ['first_name' => 'Changed', 'last_name' => $user->last_name, 'email' => $user->email, 'role' => $user->role->value, 'image' => new UploadedFile($picture->getPathname(), 'picture.png', 'image/png', $error, true)]);
    Storage::disk('local')->delete(Storage::disk('local')->files('password-confirm'));

    submit_confirm_password_form($this, 'password')
        ->assertRedirect(route('users.edit', $user))
        ->assertSessionHasErrors('image');

    expect($user->fresh()->first_name)->not->toBe('Changed');
})->with(['too large' => UPLOAD_ERR_INI_SIZE, 'gone' => UPLOAD_ERR_OK]);
