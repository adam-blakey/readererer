<?php

use App\Enums\UserRole;

test('the footer links a release version to its GitHub release', function () {
    config(['app.version' => 'v1.4.0']);

    $this->actingAs(make_user(UserRole::Moderator))->get('/dashboard')
        ->assertSee('href="https://github.com/adam-blakey/readererer/releases/tag/v1.4.0"', false)
        ->assertSee('v1.4.0');
});

test('the footer shows the version to moderators and admins only', function (?UserRole $role, bool $shown) {
    config(['app.version' => 'v1.4.0']);
    if ($role) {
        $this->actingAs(make_user($role));
    }

    $response = $this->get($role ? '/dashboard' : '/login');

    $shown ? $response->assertSee('v1.4.0') : $response->assertDontSee('1.4.0');
})->with([
    'a visitor' => [null, false],
    'a guest' => [UserRole::Guest, false],
    'a shared login' => [UserRole::Ensemble, false],
    'a member' => [UserRole::Member, false],
    'a moderator' => [UserRole::Moderator, true],
    'an admin' => [UserRole::Admin, true],
]);

test('the footer links a dev version to its pull request', function () {
    config(['app.version' => 'v1.4.0-2-gabc1234+pr62']);

    $this->actingAs(make_user(UserRole::Moderator))->get('/dashboard')
        ->assertSee('href="https://github.com/adam-blakey/readererer/pull/62"', false);
});
