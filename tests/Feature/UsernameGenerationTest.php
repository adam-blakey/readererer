<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('a username is the dotted slug of the name when free', function () {
    expect(User::generateUniqueUsername('John', 'Smith'))->toBe('john.smith');
});

test('a colliding username gets a numeric suffix', function () {
    User::factory()->create(['username' => 'john.smith']);

    expect(User::generateUniqueUsername('John', 'Smith'))->toBe('john.smith.2');
});

test('suffixes keep counting up as more collisions occur', function () {
    User::factory()->create(['username' => 'john.smith']);
    User::factory()->create(['username' => 'john.smith.2']);

    expect(User::generateUniqueUsername('John', 'Smith'))->toBe('john.smith.3');
});

test('soft-deleted users still reserve their username', function () {
    $user = User::factory()->create(['username' => 'john.smith']);
    $user->delete();

    expect(User::generateUniqueUsername('John', 'Smith'))->toBe('john.smith.2');
});

test('a name with no letters a username can hold falls back to member', function () {
    expect(User::generateUniqueUsername('李', '明'))->toBe('member');

    User::factory()->create(['username' => 'member']);

    expect(User::generateUniqueUsername('李', '明'))->toBe('member.2');
});
