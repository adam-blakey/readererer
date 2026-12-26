<?php

use App\Models\Attendance;
use App\Models\Ensemble;
use App\Models\Term;
use App\Models\TermDate;
use App\Models\User;
use App\Models\UserEnsemble;
use Diglactic\Breadcrumbs\Breadcrumbs;
use Diglactic\Breadcrumbs\Generator as BreadcrumbTrail;
use Illuminate\Database\Eloquent\Model;

Breadcrumbs::for('home', function (BreadcrumbTrail $trail) {
    $trail->push(__('Home'), route('home'));
});

Breadcrumbs::for('errors.404', function (BreadcrumbTrail $trail) {
    $trail->parent('home');
    $trail->push(__('Not found'));
});

Breadcrumbs::for('login', function (BreadcrumbTrail $trail) {
    $trail->push(__('Login'), route('login'));
});

Breadcrumbs::for('login-link.request', function (BreadcrumbTrail $trail) {
    $trail->push(__('Email me a login link'), route('login-link.request'));
});

Breadcrumbs::for('login-link.show', function (BreadcrumbTrail $trail, string $token) {
    $trail->push(__('Login'), route('login-link.show', $token));
});

Breadcrumbs::for('password.request', function (BreadcrumbTrail $trail) {
    $trail->push(__('Forgot password'), route('password.request'));
});

Breadcrumbs::for('password.reset', function (BreadcrumbTrail $trail, string $entity) {
    $trail->push(__('Reset password'), route('password.reset', $entity));
});

Breadcrumbs::for('password.edit', function (BreadcrumbTrail $trail) {
    $trail->parent('home');
    $trail->push(__('Change password'), route('password.edit'));
});

Breadcrumbs::for('two-factor.edit', function (BreadcrumbTrail $trail) {
    $trail->parent('home');
    $trail->push(__('Two-factor authentication'), route('two-factor.edit'));
});

Breadcrumbs::for('two-factor.challenge', function (BreadcrumbTrail $trail) {
    $trail->push(__('Two-factor authentication'), route('two-factor.challenge'));
});

Breadcrumbs::for('dashboard', function (BreadcrumbTrail $trail) {
    $trail->parent('home');
    $trail->push(__('Dashboard'), route('dashboard'));
});

Breadcrumbs::for('claim-account.index', function (BreadcrumbTrail $trail) {
    $trail->parent('home');
    $trail->push(__('Set up your own account'), route('claim-account.index'));
});

Breadcrumbs::for('search', function (BreadcrumbTrail $trail) {
    $trail->parent('home');
    $trail->push(__('Search'), route('search'));
});

Breadcrumbs::for('notifications.index', function (BreadcrumbTrail $trail) {
    $trail->parent('home');
    $trail->push(__('Notifications'), route('notifications.index'));
});

Breadcrumbs::for('settings.edit', function (BreadcrumbTrail $trail) {
    $trail->parent('home');
    $trail->push(__('Settings'), route('settings.edit'));
});

Breadcrumbs::for('settings.monitoring', function (BreadcrumbTrail $trail) {
    $trail->parent('settings.edit');
    $trail->push(__('Monitoring'), route('settings.monitoring'));
});

Breadcrumbs::for('settings.monitoring.logs', function (BreadcrumbTrail $trail) {
    $trail->parent('settings.monitoring');
    $trail->push(__('Application log'), route('settings.monitoring.logs'));
});

Breadcrumbs::for('settings.test-reminder.create', function (BreadcrumbTrail $trail) {
    $trail->parent('settings.edit');
    $trail->push(__('Test reminder'), route('settings.test-reminder.create'));
});

Breadcrumbs::for('feature-flags.edit', function (BreadcrumbTrail $trail) {
    $trail->parent('home');
    $trail->push(__('Feature flags'), route('feature-flags.edit'));
});

Breadcrumbs::for('settings.membermojo', function (BreadcrumbTrail $trail) {
    $trail->parent('settings.edit');
    $trail->push(__('Import from Membermojo'), route('settings.membermojo'));
});

Breadcrumbs::for('settings.import', function (BreadcrumbTrail $trail) {
    $trail->parent('settings.edit');
    $trail->push(__('Import from Pollererer'), route('settings.import'));
});

$auto_entity = function (string $route_prefix, string $index_label, string $create_label, string $parent = 'home'): void {
    Breadcrumbs::for($route_prefix.'.index', function (BreadcrumbTrail $trail) use ($route_prefix, $index_label, $parent) {
        $trail->parent($parent);
        $trail->push(__($index_label), route($route_prefix.'.index'));
    });

    Breadcrumbs::for($route_prefix.'.create', function (BreadcrumbTrail $trail) use ($route_prefix, $create_label) {
        $trail->parent($route_prefix.'.index');
        $trail->push(__($create_label), route($route_prefix.'.create'));
    });

    Breadcrumbs::for($route_prefix.'.show', function (BreadcrumbTrail $trail, Model $entity) use ($route_prefix) {
        auth()->user()?->cannot('viewAny', $entity::class) ? $trail->parent('home') : $trail->parent($route_prefix.'.index');
        $trail->push($entity->name, route($route_prefix.'.show', $entity));
    });

    Breadcrumbs::for($route_prefix.'.edit', function (BreadcrumbTrail $trail, Model $entity) use ($route_prefix) {
        $trail->parent($route_prefix.'.show', $entity);
        $trail->push(__('Edit'), route($route_prefix.'.edit', $entity));
    });
};

$auto_entity('composers', 'Composers', 'New composer');
$auto_entity('dresscodes', 'Dress codes', 'New dress code', 'settings.edit');
$auto_entity('ensembles', 'Ensembles', 'New ensemble', 'settings.edit');
$auto_entity('instrumentfamilys', 'Instrument families', 'New instrument family', 'settings.edit');
$auto_entity('locations', 'Locations', 'New location', 'settings.edit');
$auto_entity('pieces', 'Pieces', 'New piece');
$auto_entity('setlists', 'Setlists', 'New setlist');
$auto_entity('setupgroups', 'Setup groups', 'New setup group', 'settings.edit');
$auto_entity('terms', 'Terms', 'New term', 'settings.edit');
$auto_entity('users', 'Users', 'New user');

Breadcrumbs::for('users.password.edit', function (BreadcrumbTrail $trail, User $user) {
    $trail->parent('users.show', $user);
    $trail->push(__('Set password'), route('users.password.edit', $user));
});

Breadcrumbs::for('memberships.edit', function (BreadcrumbTrail $trail, UserEnsemble $membership) {
    $trail->parent('users.show', $membership->user);
    $trail->push(__('Edit membership'), route('memberships.edit', $membership));
});

Breadcrumbs::for('ensembles.members.index', function (BreadcrumbTrail $trail, Ensemble $ensemble) {
    $trail->parent('ensembles.show', $ensemble);
    $trail->push(__('Members'), route('ensembles.members.index', $ensemble));
});

Breadcrumbs::for('ensembles.seating-plan.show', function (BreadcrumbTrail $trail, Ensemble $ensemble) {
    $trail->parent('ensembles.show', $ensemble);
    $trail->push(__('Seating plan'), route('ensembles.seating-plan.show', $ensemble));
});

Breadcrumbs::for('attendance.index', function (BreadcrumbTrail $trail) {
    $trail->parent('home');
    $trail->push(__('Attendance updates'), route('attendance.index'));
});

Breadcrumbs::for('attendance.poll.show', function (BreadcrumbTrail $trail, Ensemble $ensemble, Term $term) {
    auth()->user()?->cannot('viewAny', Attendance::class) ? $trail->parent('home') : $trail->parent('attendance.index');
    $trail->push($ensemble->name.': '.$term->name, route('attendance.poll.show', [$ensemble, $term]));
});

Breadcrumbs::for('attendance.poll.history', function (BreadcrumbTrail $trail, Ensemble $ensemble, Term $term, User $user) {
    $trail->parent('attendance.poll.show', $ensemble, $term);
    $trail->push($user->name, route('attendance.poll.history', [$ensemble, $term, $user]));
});

Breadcrumbs::for('attendance.register.index', function (BreadcrumbTrail $trail) {
    $trail->parent('home');
    $trail->push(__('Upcoming rehearsals'), route('attendance.register.index'));
});

Breadcrumbs::for('attendance.register.show', function (BreadcrumbTrail $trail, Ensemble $ensemble, TermDate $term_date) {
    $trail->parent('attendance.register.index');
    $trail->push($ensemble->name.': '.$term_date->date_label, route('attendance.register.show', [$ensemble, $term_date]));
});

Breadcrumbs::for('term-dates.show', function (BreadcrumbTrail $trail, TermDate $term_date) {
    auth()->user()?->can('view', $term_date->term) ? $trail->parent('terms.show', $term_date->term) : $trail->parent('home');
    $trail->push($term_date->display_name, route('term-dates.show', $term_date));
});
