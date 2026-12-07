<?php

use App\Enums\AttendanceStatus;
use App\Enums\Color;
use App\Enums\UserRole;
use App\Models\Composer;
use App\Models\Ensemble;
use App\Models\SetupGroup;
use App\Models\Term;
use Illuminate\Support\Facades\Vite;

test('get_route_name_from_model builds the show route name by default', function () {
    expect(get_route_name_from_model(new Composer))->toBe('composers.show');
});

test('get_route_name_from_model builds other route names when asked', function () {
    expect(get_route_name_from_model(new Term, 'edit'))->toBe('terms.edit');
    expect(get_route_name_from_model(new Ensemble, 'index'))->toBe('ensembles.index');
});

test('get_class_name_from_model returns the lowercased base class name', function () {
    expect(get_class_name_from_model(new Composer))->toBe('composer');
    expect(get_class_name_from_model(new SetupGroup))->toBe('setupgroup');
});

test('clean_attribute_name replaces underscores and capitalises the first word', function () {
    expect(clean_attribute_name('first_name'))->toBe('First name');
    expect(clean_attribute_name('name'))->toBe('Name');
    expect(clean_attribute_name('emergency_contact_number'))->toBe('Emergency contact number');
});

test('column_label uses the model\'s column_labels map when the attribute is listed', function () {
    $term = new Term;

    expect(column_label($term, 'number_of_rehearsals'))->toBe('Rehearsals');
    expect(column_label($term, 'number_of_concerts'))->toBe('Concerts');
    expect(column_label($term, 'earliest_date'))->toBe('First date');
    expect(column_label($term, 'latest_date'))->toBe('Last date');
});

test('column_label falls back to the cleaned attribute name for unmapped attributes', function () {
    expect(column_label(new Term, 'name'))->toBe('Name');
    expect(column_label(new Term, 'created_at'))->toBe('Created at');
});

test('column_label falls back for models without a column_labels map', function () {
    expect(column_label(new Composer, 'first_name'))->toBe('First name');
});

test('call_or_default calls the method when it exists', function () {
    $setupGroup = new SetupGroup;

    expect(call_or_default($setupGroup, 'getIconForAttribute', 'week', 'pencil'))->toBe('calendar');
});

test('call_or_default falls back to the default when the method does not exist', function () {
    $composer = new Composer;

    expect(call_or_default($composer, 'getIconForAttribute', 'name', 'pencil'))->toBe('pencil');
});

test('call_or_default falls back to the default when the method returns null', function () {
    $setupGroup = new SetupGroup;

    expect(call_or_default($setupGroup, 'getIconForAttribute', 'no_such_attribute', 'pencil'))->toBe('pencil');
});

test('map_database_type_to_html ignores casts that are not enums and falls back to the database type', function () {
    expect(map_database_type_to_html('status', 'integer', ['status' => 'boolean']))->toBe('number');
    expect(map_database_type_to_html('status', 'varchar', ['other_column' => AttendanceStatus::class]))->toBe('text');
});

test('map_database_type_to_html maps a column with an enum cast to an enum field', function () {
    expect(map_database_type_to_html('status', 'integer', ['status' => AttendanceStatus::class]))->toBe('enum');
});

test('a column cast to the palette enum maps to the colour picker, whatever it is called', function () {
    expect(map_database_type_to_html('color', 'varchar', ['color' => Color::class]))->toBe('color');
    expect(map_database_type_to_html('highlight', 'varchar', ['highlight' => Color::class]))->toBe('color');
});

test('a column named color without the palette cast is not a colour field', function () {
    expect(map_database_type_to_html('color', 'varchar', []))->toBe('text');
});

test('an enum cast beats the image and email column name special cases', function () {
    expect(map_database_type_to_html('email', 'varchar', ['email' => Color::class]))->toBe('color');
});

test('map_database_type_to_html special-cases image, email and password column names', function () {
    expect(map_database_type_to_html('image', 'varchar', []))->toBe('image')
        ->and(map_database_type_to_html('email', 'varchar', []))->toBe('email')
        ->and(map_database_type_to_html('password', 'varchar', []))->toBe('password');
});

test('map_database_type_to_html maps database types to html input types', function (string $dbType, string $expected) {
    expect(map_database_type_to_html('some_column', $dbType, []))->toBe($expected);
})->with([
    ['text', 'textarea'],
    ['longtext', 'textarea'],
    ['mediumtext', 'textarea'],
    ['integer', 'number'],
    ['bigint', 'number'],
    ['smallint', 'number'],
    ['decimal', 'number'],
    ['float', 'number'],
    ['boolean', 'boolean'],
    ['tinyint', 'boolean'],
    ['date', 'date'],
    ['datetime', 'datetime'],
    ['timestamp', 'datetime'],
    ['varchar', 'text'],
    ['VARCHAR', 'text'],
]);

test('get_enum_class_for_attribute returns the enum class behind an enum cast', function () {
    expect(get_enum_class_for_attribute(['color' => Color::class], 'color'))->toBe(Color::class);
});

test('get_enum_class_for_attribute returns null for missing and non-enum casts', function () {
    expect(get_enum_class_for_attribute([], 'color'))->toBeNull();
    expect(get_enum_class_for_attribute(['created_at' => 'datetime'], 'created_at'))->toBeNull();
    expect(get_enum_class_for_attribute(['name' => 'App\Models\Composer'], 'name'))->toBeNull();
});

test('get_enum_options keys the options by backing value', function () {
    expect(get_enum_options(UserRole::class))->toBe([
        0 => 'Guest',
        1 => 'Ensemble',
        2 => 'Member',
        3 => 'Moderator',
        4 => 'Admin',
    ]);
});

test('enum_case_label humanises multi-word case names', function () {
    expect(enum_case_label(AttendanceStatus::NotAttending))->toBe('Not attending');
    expect(enum_case_label(AttendanceStatus::Unknown))->toBe('Unknown');
});

test('enum_case_label prefers the enum\'s own label method', function () {
    expect(enum_case_label(Color::Teal))->toBe(Color::Teal->label());
});

test('get_enum_default resolves a database default to the matching case value', function () {
    expect(get_enum_default(UserRole::class, '2'))->toBe(UserRole::Member->value);
    expect(get_enum_default(Color::class, 'teal'))->toBe(Color::Teal->value);
});

test('get_enum_default unquotes string defaults', function () {
    expect(get_enum_default(Color::class, "'teal'"))->toBe(Color::Teal->value);
});

test('get_enum_default returns null when there is no matching case', function () {
    expect(get_enum_default(Color::class, null))->toBeNull();
    expect(get_enum_default(Color::class, ''))->toBeNull();
    expect(get_enum_default(Color::class, 'beige'))->toBeNull();
    expect(get_enum_default(UserRole::class, '99'))->toBeNull();
});

test('color_name_to_hex maps known Tabler colour names to hex values', function (string $name, string $hex) {
    expect(color_name_to_hex($name))->toBe($hex);
})->with([
    ['blue', '#066fd1'],
    ['azure', '#4299e1'],
    ['indigo', '#4263eb'],
    ['purple', '#ae3ec9'],
    ['pink', '#d6336c'],
    ['red', '#d63939'],
    ['orange', '#f76707'],
    ['yellow', '#f59f00'],
    ['lime', '#74b816'],
    ['green', '#2fb344'],
    ['teal', '#0ca678'],
    ['cyan', '#17a2b8'],
]);

test('color_name_to_hex is case-insensitive', function () {
    expect(color_name_to_hex('Blue'))->toBe('#066fd1');
    expect(color_name_to_hex('RED'))->toBe('#d63939');
});

test('unhandled_error_messages keeps only the messages no field would show', function () {
    $errors = view_errors([
        'name' => ['The name field is required.'],
        'password' => ['Too short.', 'Too obvious.'],
    ]);

    expect(unhandled_error_messages($errors, ['name', 'email']))->toBe(['Too short.', 'Too obvious.']);
});

test('unhandled_error_messages matches a rendered field by wildcard', function () {
    $errors = view_errors([
        'term_dates.0.start_datetime' => ['The start is required.'],
        'term_dates.0.venue' => ['The venue is required.'],
    ]);

    expect(unhandled_error_messages($errors, ['term_dates.*.start_datetime']))->toBe(['The venue is required.']);
});

test('unhandled_error_messages returns everything when no fields are rendered', function () {
    expect(unhandled_error_messages(view_errors(['name' => ['Required.']]), []))->toBe(['Required.']);
});

test('unhandled_error_messages returns nothing without an error bag', function () {
    expect(unhandled_error_messages(null, ['name']))->toBe([]);
});

test('logo_url falls back to the Readererer logo', function () {
    config(['app.readererer_logo' => null]);

    expect(logo_url())->toBe(Vite::asset('resources/images/readererer-long-logo.svg'));
});

test('logo_url uses the configured logo', function () {
    config(['app.readererer_logo' => 'https://example.com/logo.svg']);
    expect(logo_url())->toBe('https://example.com/logo.svg');

    config(['app.readererer_logo' => 'images/logo.png']);
    expect(logo_url())->toBe(asset('images/logo.png'));
});

test('apply_terminology swaps whole words and keeps their case', function () {
    $terminology = ['rehearsal' => 'practice', 'rehearsals' => 'practices', 'setup group' => 'crew'];

    expect(apply_terminology('Next rehearsal', $terminology))->toBe('Next practice')
        ->and(apply_terminology('Rehearsals this term', $terminology))->toBe('Practices this term')
        ->and(apply_terminology('REHEARSAL', $terminology))->toBe('PRACTICE')
        ->and(apply_terminology('Setup group for :rehearsal', $terminology))->toBe('Crew for :rehearsal')
        ->and(apply_terminology('Rehearsalroom', $terminology))->toBe('Rehearsalroom');
});

test('seat_rows counts from A to the last valid row, with Z followed by AA', function () {
    expect(seat_rows([]))->toBe([])
        ->and(seat_rows(['B', null, 'unassigned', 'a', 3]))->toBe(['A', 'B'])
        ->and(seat_rows(['AB', 'Z', 'C']))->toHaveCount(28)
        ->and(array_slice(seat_rows(['AB', 'Z']), -3))->toBe(['Z', 'AA', 'AB']);
});

test('times are formatted and read in the site\'s 12- or 24-hour format', function () {
    expect(time_format())->toBe('H:i')
        ->and(display_time('07:05'))->toBe('07:05');

    config(['app.readererer_twenty_four_hour_clock' => false]);

    expect(time_format())->toBe('g:ia')
        ->and(display_time('19:30'))->toBe('7:30pm')
        ->and(display_time('00:15'))->toBe('12:15am')
        ->and(display_time('25:00'))->toBe('25:00');
});

test('normalise_time turns 12-hour times into 24 hours and leaves anything else alone', function (?string $time, ?string $expected) {
    expect(normalise_time($time))->toBe($expected);
})->with([
    ['7:30pm', '19:30'],
    ['7:30 PM', '19:30'],
    ['12:05 a.m.', '00:05'],
    ['12:45pm', '12:45'],
    ['19:30', '19:30'],
    ['13:00pm', '13:00pm'],
    [null, null],
]);

test('markdown_escape leaves plain text alone and escapes Markdown syntax', function () {
    expect(markdown_escape('Ann O\'Brien-Smith'))->toBe('Ann O\'Brien-Smith')
        ->and(markdown_escape('[Log in](https://phish.example)'))->toBe('\[Log in\]\(https\://phish.example\)')
        ->and(markdown_escape('![](x) *a* _b_ `c` \\ www.x.com'))->toBe('\!\[\]\(x\) \*a\* \_b\_ \`c\` \\\\ www\.x.com')
        ->and(markdown_escape(null))->toBe('');
});
