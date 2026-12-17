<?php

use App\Enums\UserRole;
use App\Models\Ensemble;
use App\Models\Term;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\View;

function render_error_summary(array $errors, array $fields): string
{
    View::share('errors', view_errors($errors));

    return Blade::render('<x-forms.error-summary :fields="$fields" />', ['fields' => $fields]);
}

test('every error is summarised, including those shown beside their field', function () {
    $html = render_error_summary(['name' => ['The name field is required.']], []);

    expect($html)->toContain('alert alert-danger')
        ->toContain('The name field is required.')
        ->toContain('There is a problem with this form');
});

test('the summary heading is pluralised by the number of messages it carries', function () {
    $html = render_error_summary([
        'password' => ['The password is rubbish.'],
        'image' => ['The image is rubbish.'],
    ], []);

    expect($html)->toContain('There are problems with this form')
        ->toContain('The password is rubbish.')
        ->toContain('The image is rubbish.');
});

test('a summary scoped to its form\'s fields stays hidden when another form failed', function () {
    $html = render_error_summary(['verification_link' => ['The link is rubbish.']], ['export']);

    expect($html)->not->toContain('alert-danger');
});

test('a summary scoped by wildcard shows when its form failed', function () {
    $html = render_error_summary(
        ['term_dates.3.start_datetime' => ['The start is required.']],
        ['term_dates.*.start_datetime'],
    );

    expect($html)->toContain('alert alert-danger')->toContain('The start is required.');
});

test('a message is escaped rather than rendered as markup', function () {
    $html = render_error_summary(['password' => ['<b>nope</b>']], []);

    expect($html)->toContain('&lt;b&gt;nope&lt;/b&gt;')
        ->not->toContain('<b>nope</b>');
});

test('the generic form summarises an error on a field the controller removed', function () {
    $admin = make_user(UserRole::Admin);

    $response = $this->actingAs($admin)
        ->withSession(['errors' => view_errors(['password' => ['The password is rubbish.']])])
        ->get(route('users.create'));

    $response->assertOk()
        ->assertSee('The password is rubbish.')
        ->assertSee('alert alert-danger', false);
});

test('the generic form summarises an error on a rendered field as well as showing it beside the field', function () {
    $admin = make_user(UserRole::Admin);

    $response = $this->actingAs($admin)
        ->withSession(['errors' => view_errors(['first_name' => ['The first name field is required.']])])
        ->get(route('users.create'));

    $response->assertOk()
        ->assertSee('alert alert-danger', false)
        ->assertSee('invalid-feedback', false);
});

test('the settings page summarises an error on one of its fields', function () {
    $admin = make_user(UserRole::Admin);

    $response = $this->actingAs($admin)
        ->withSession(['errors' => view_errors(['name' => ['The site name field is required.']])])
        ->get(route('settings.edit'));

    $response->assertOk()
        ->assertSee('alert alert-danger', false)
        ->assertSee('The site name field is required.');
});

test('the password reset page shows its errors', function () {
    $response = $this->withSession(['errors' => view_errors(['email' => ['This password reset token is invalid.']])])
        ->get(route('password.reset', 'token'));

    $response->assertOk()
        ->assertSee('alert alert-danger', false)
        ->assertSee('This password reset token is invalid.');
});

test('the ensemble members page shows errors from its add-member form', function () {
    $admin = make_user(UserRole::Admin);
    $ensemble = Ensemble::factory()->create();

    $response = $this->actingAs($admin)
        ->withSession(['errors' => view_errors(['user_id' => ['This user is already a member.']])])
        ->get(route('ensembles.members.index', $ensemble));

    $response->assertOk()
        ->assertSee('alert alert-danger', false)
        ->assertSee('This user is already a member.');
});

test('the term form summarises an error that has no field of its own', function () {
    $admin = make_user(UserRole::Admin);
    $term = Term::factory()->create();

    $response = $this->actingAs($admin)
        ->withSession(['errors' => view_errors(['term_dates' => ['A term needs at least one date.']])])
        ->get(route('terms.edit', $term));

    $response->assertOk()
        ->assertSee('A term needs at least one date.')
        ->assertSee('alert alert-danger', false);
});

test('the user edit form summarises an error from the add-to-ensemble form', function () {
    $admin = make_user(UserRole::Admin);

    $response = $this->actingAs($admin)
        ->withSession(['errors' => view_errors(['ensemble_id' => ['This user is already a member.']])])
        ->get(route('users.edit', $admin));

    $response->assertOk()
        ->assertSee('This user is already a member.')
        ->assertSee('alert alert-danger', false);
});

test('the ensemble edit form summarises an error that has no field of its own', function () {
    $admin = make_user(UserRole::Admin);
    $ensemble = Ensemble::factory()->create();

    $response = $this->actingAs($admin)
        ->withSession(['errors' => view_errors(['seating_plan_enabled' => ['The seating plan cannot be turned off.']])])
        ->get(route('ensembles.edit', $ensemble));

    $response->assertOk()
        ->assertSee('The seating plan cannot be turned off.')
        ->assertSee('alert alert-danger', false);
});
