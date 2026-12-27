<?php

use App\Casts\Encrypted;
use App\Enums\AttendanceStatus;
use App\Enums\Color;
use App\Enums\RegisterStatus;
use App\Http\Middleware\AddSecurityHeaders;
use App\Models\Ensemble;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/** The secret link to a user's calendar feed, or their ensemble's for a shared login. The token is random (a v4 UUID), not ordered or derived from the ID, so links cannot be guessed; it is made the first time it is needed. */
function calendar_feed_url(User $user): string
{
    if ($user->calendar_token === null) {
        $user->forceFill(['calendar_token' => (string) Str::uuid()])->saveQuietly();
    }

    return route('calendar.feed', $user->calendar_token);
}

function logo_url(): string
{
    $logo = config('app.readererer_logo');

    return filled($logo) ? AddSecurityHeaders::allowImage(asset($logo)) : Vite::asset('resources/images/readererer-long-logo.svg');
}

/** The logo for the dark theme, or null when the light theme's logo serves both. */
function logo_dark_url(): ?string
{
    $logo = config('app.readererer_logo_dark');

    return match (true) {
        filled($logo) => AddSecurityHeaders::allowImage(asset($logo)),
        blank(config('app.readererer_logo')) => Vite::asset('resources/images/readererer-long-logo-dark.svg'),
        default => null,
    };
}

function favicon_url(): string
{
    $favicon = config('app.readererer_favicon');

    return filled($favicon) ? AddSecurityHeaders::allowImage(asset($favicon)) : Vite::asset('resources/images/favicon.png');
}

function google_login_enabled(): bool
{
    return config('app.readererer_google_login') && filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
}

/** The site's only ensemble while single-ensemble mode is on, else null. */
function single_ensemble(): ?Ensemble
{
    if (! config('app.readererer_single_ensemble')) {
        return null;
    }

    $ensembles = Ensemble::limit(2)->get();

    return $ensembles->count() === 1 ? $ensembles->first() : null;
}

const TABLE_SIZES = [10, 25, 50, 100];

function per_page(int $default = 10): int
{
    $user = request()->user();
    $route = request()->route()?->getName();
    $saved = $user && $route ? $user->setting('table_sizes', []) : [];
    $requested = request()->query('per_page');

    if (! in_array($requested, array_map('strval', TABLE_SIZES), true)) {
        return in_array($saved[$route] ?? null, TABLE_SIZES, true) ? $saved[$route] : $default;
    }

    if ($user && $route && ($saved[$route] ?? null) !== (int) $requested) {
        $user->putSetting('table_sizes', [...$saved, $route => (int) $requested]);
    }

    return (int) $requested;
}

function apply_terminology(string $line, array $terminology): string
{
    if ($terminology === []) {
        return $line;
    }

    $words = implode('|', array_map(fn ($word) => preg_quote($word, '/'), array_keys($terminology)));

    // The lookbehind skips :placeholders that share a word's name.
    return preg_replace_callback("/(?<![:\\w])($words)(?!\\w)/i", function ($match) use ($terminology) {
        $replacement = $terminology[Str::lower($match[0])];

        return match (true) {
            $match[0] === Str::upper($match[0]) => Str::upper($replacement),
            ctype_upper($match[0][0]) => Str::ucfirst($replacement),
            default => $replacement,
        };
    }, $line);
}

function get_route_name_from_model($model, $route = 'show'): string
{
    $class_name = get_class_name_from_model($model);

    return $class_name.'s.'.$route;
}

function get_class_name_from_model($model): string
{
    $class_path = get_class($model);
    $class_split = explode('\\', $class_path);

    return strtolower(end($class_split));
}

/** Turn a column name into a translated label ("setup_group" -> "Setup group"). */
function clean_attribute_name($dirty_attribute): string
{
    $clean_attribute = str_replace('_', ' ', $dirty_attribute);
    $clean_attribute = ucfirst($clean_attribute);

    return __($clean_attribute);
}

/** Table-header label for an attribute: the model's public `$column_labels` entry, else clean_attribute_name(). */
function column_label($model, $attribute): string
{
    if (property_exists($model, 'column_labels') && array_key_exists($attribute, $model->column_labels)) {
        return __($model->column_labels[$attribute]);
    }

    return clean_attribute_name($attribute);
}

function member_status_totals($members, $term_date, ?Ensemble $ensemble = null): array
{
    $assume_attending = config('app.readererer_assume_attending');

    $number_attending = 0;
    $number_not_attending = 0;
    $number_unknown = 0;

    foreach ($members as $member) {
        $attendance_value = $member->latestAttendanceFor($term_date, $ensemble)?->status ?? AttendanceStatus::Unknown;

        switch ($attendance_value) {
            case AttendanceStatus::Attending:
            case AttendanceStatus::Depping:
                $number_attending++;
                break;
            case AttendanceStatus::NotAttending:
                $number_not_attending++;
                break;
            case AttendanceStatus::Unknown:
                $number_unknown++;
                break;
        }
    }

    if ($assume_attending) {
        return [
            'attending' => $number_attending + $number_unknown,
            'not_attending' => $number_not_attending];
    } else {
        return [
            'attending' => $number_attending,
            'not_attending' => $number_not_attending,
            'unknown' => $number_unknown,
        ];
    }
}

function is_seat_row(mixed $row): bool
{
    return is_string($row) && preg_match('/^[A-Z]{1,10}$/', $row) === 1;
}

/** Seat row names from A up to the last valid one in `$rows`, in seating order, where Z is followed by AA. */
function seat_rows(iterable $rows): array
{
    $last = collect($rows)->filter(is_seat_row(...))->sortBy(fn ($row) => [strlen($row), $row])->last();

    if ($last === null) {
        return [];
    }

    $names = ['A'];

    while (end($names) !== $last) {
        $names[] = str_increment(end($names));
    }

    return $names;
}

/** Count register entries by status key; members of `$expected_members` with no entry count as unmarked. */
function register_status_totals($entries, int $expected_members): array
{
    $totals = [];
    foreach (RegisterStatus::cases() as $status) {
        $totals[$status->key()] = 0;
    }

    $counted = 0;

    foreach ($entries as $entry) {
        $status = $entry->status ?? RegisterStatus::Unmarked;
        $totals[$status->key()]++;
        $counted++;
    }

    $totals['unmarked'] += max(0, $expected_members - $counted);

    return $totals;
}

function get_validation_rules_for_model(Model $model): array
{
    $request_class = 'App\\Http\\Requests\\'.($model->exists ? 'Update' : 'Store').class_basename($model).'Request';

    if (! class_exists($request_class)) {
        return [];
    }

    // Rules that need request data missing here (no user or route) count as none.
    return rescue(fn () => $request_class::createFrom(request())->rules(), [], false);
}

function rules_require_attribute(array $rules, string $attribute): ?bool
{
    if (! array_key_exists($attribute, $rules)) {
        return null;
    }

    $attribute_rules = is_string($rules[$attribute]) ? explode('|', $rules[$attribute]) : Arr::wrap($rules[$attribute]);

    return in_array('required', $attribute_rules, true);
}

function get_create_fields(Model $dummy): array
{
    $columns = collect(Schema::getColumns($dummy->getTable()));
    $fillable = $dummy->getFillable();
    // getCasts() rather than casts(), so models declaring a `$casts` property are covered too.
    $casts = $dummy->getCasts();

    $rules = get_validation_rules_for_model($dummy);

    $fields = [];

    foreach ($fillable as $fillable_entry) {
        if (method_exists($dummy, $fillable_entry) && (($dummy->$fillable_entry() instanceof BelongsToMany) || ($dummy->$fillable_entry() instanceof BelongsTo))) {
            $belongsToRelation = $dummy->$fillable_entry();
            $relatedClass = $belongsToRelation->getRelated();
            $isBelongsToMany = ($dummy->$fillable_entry() instanceof BelongsToMany);

            $name = $fillable_entry;
            $type = 'class';
            $nullable = $isBelongsToMany || belongs_to_is_optional($belongsToRelation, $columns);
            $select_multiple = $isBelongsToMany;
            $default_option = null;
            $icon = call_or_default($dummy, 'getIconForAttribute', $name, 'pencil');
            // Sorted in PHP because `name` can be an accessor (User), not a column.
            $options = ($relatedClass instanceof User ? User::withoutSharedLogins()->get() : $relatedClass::all())->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();
        } else {
            $column = $columns->firstWhere('name', $fillable_entry) ?? null;
            if (! $column) {
                continue;
            }

            $name = $column['name'];
            $type_name = $column['type_name'];
            $type = map_database_type_to_html($name, $type_name, $casts);

            if ($type === 'enum' || $type === 'color') {
                $enum_class = get_enum_class_for_attribute($casts, $name);
                $options = get_enum_options($enum_class);
                $default_option = get_enum_default($enum_class, $column['default'] ?? null);
            } else {
                $options = [];
                $default_option = $column['default'] ?? null;
            }

            $nullable = $column['nullable'];
            $select_multiple = false;
            $icon = call_or_default($dummy, 'getIconForAttribute', $name, 'pencil');
        }

        $fields[$name] = [
            'label' => clean_attribute_name($name),
            'type' => $type,
            'required' => rules_require_attribute($rules, $name) ?? ! $nullable,
            'icon' => $icon,
            'value' => $dummy->$name,
            'options' => $options,
            'default_option' => $default_option,
            'select_multiple' => $select_multiple,
            'width' => 12,
        ];

    }

    return $fields;
}

function belongs_to_is_optional(BelongsTo $relation, Collection $columns): bool
{
    $column = $columns->firstWhere('name', $relation->getForeignKeyName());

    return (bool) ($column['nullable'] ?? false);
}

function call_or_default(object $object, string $method, mixed $argument, mixed $defaultValue = null): mixed
{
    if (method_exists($object, $method) && is_callable([$object, $method])) {
        return $object->$method($argument) ?? $defaultValue;
    }

    return $defaultValue;
}

/**
 * The enum class an attribute is cast to, or null.
 *
 * @return class-string<UnitEnum>|null
 */
function get_enum_class_for_attribute(array $casts, string $attribute): ?string
{
    $cast = $casts[$attribute] ?? null;

    return (is_string($cast) && enum_exists($cast)) ? $cast : null;
}

/**
 * Options for an enum field, keyed by the value the form posts (backing value, or case name for a pure enum).
 *
 * @param  class-string<UnitEnum>  $enum_class
 */
function get_enum_options(string $enum_class): array
{
    $options = [];

    foreach ($enum_class::cases() as $case) {
        $options[enum_case_value($case)] = enum_case_label($case);
    }

    return $options;
}

function enum_case_value(UnitEnum $case): string|int
{
    return ($case instanceof BackedEnum) ? $case->value : $case->name;
}

/** The enum's own label() for a case, else its name in words ("NotAttending" -> "Not attending"). */
function enum_case_label(UnitEnum $case): string
{
    if (method_exists($case, 'label')) {
        return $case->label();
    }

    return clean_attribute_name(Str::snake($case->name));
}

/**
 * The enum option value matching a column's database default, or null.
 *
 * @param  class-string<UnitEnum>  $enum_class
 */
function get_enum_default(string $enum_class, mixed $default): string|int|null
{
    if ($default === null || $default === '') {
        return null;
    }

    // Database defaults come back as strings, and SQLite quotes the string ones.
    $default = trim((string) $default, "'\"");

    foreach ($enum_class::cases() as $case) {
        if ((string) enum_case_value($case) === $default) {
            return enum_case_value($case);
        }
    }

    return null;
}

function map_database_type_to_html(string $name, string $db_type, array $casts): string
{
    $enum_class = get_enum_class_for_attribute($casts, $name);

    if ($enum_class !== null) {
        return ($enum_class === Color::class) ? 'color' : 'enum';
    }

    if ($name == 'image') {
        return 'image';
    } elseif ($name == 'email' || str_ends_with($name, '_email')) {
        return 'email';
    } elseif ($name == 'password') {
        return 'password';
    }

    $cast = $casts[$name] ?? '';

    // Encrypted columns are all `text`, whatever they hold, because the ciphertext is long.
    if ($cast === Encrypted::class.':date') {
        return 'date';
    } elseif ($cast === Encrypted::class && $name !== 'notes') {
        return 'text';
    }

    return match (strtolower($db_type)) {
        'text', 'longtext', 'mediumtext' => 'textarea',
        'integer', 'bigint', 'smallint', 'decimal', 'float' => 'number',
        'boolean', 'tinyint' => 'boolean',
        'date' => 'date',
        'datetime', 'timestamp' => 'datetime',
        default => 'text'
    };
}

function color_name_to_hex(mixed $name): ?string
{
    if ($name instanceof Color) {
        return $name->hex();
    }

    $enum = Color::tryFrom(strtolower((string) $name));

    return $enum?->hex();
}

function color_name_to_css_class(mixed $name): ?string
{
    if ($name instanceof Color) {
        return $name->cssClass();
    }

    $enum = Color::tryFrom(strtolower((string) $name));

    return $enum?->cssClass();
}

function login_url(Request $request): string
{
    $route = $request->route();

    if (! $request->isMethod('GET') || ! $route?->getName()) {
        return route('login');
    }

    return route('login', [
        'redirect' => $route->getName(),
        'parameters' => array_merge($request->query(), $route->originalParameters()),
    ]);
}

/**
 * Masks email addresses, and drops the SQL and bindings that Laravel adds to query exception messages,
 * so text can leave the site without members' details.
 */
function redact_personal_data(string $text): string
{
    return preg_replace(['/ \(Connection: .*\)$/s', '/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/'], ['', '[email]'], $text);
}

/** Backslash-escapes the characters Markdown treats as syntax, so text from the database stays text in a Markdown email. */
function markdown_escape(?string $text): string
{
    return preg_replace('/[\\\\`*_\[\]()!#|~:@]|(?<=www)\./', '\\\\$0', (string) $text);
}

/** The PHP date format for a time of day, following the site's 12- or 24-hour setting. */
function time_format(): string
{
    return config('app.readererer_twenty_four_hour_clock') ? 'H:i' : 'g:ia';
}

/** Turns a 12-hour time such as "7:30pm" into "19:30"; anything else is returned unchanged for validation to judge. */
function normalise_time(?string $time): ?string
{
    if (preg_match('/^\s*(\d{1,2}):(\d{2})\s*([ap])\.?m\.?\s*$/i', (string) $time, $match) && $match[1] >= 1 && $match[1] <= 12) {
        return sprintf('%02d:%s', $match[1] % 12 + (strtolower($match[3]) === 'p' ? 12 : 0), $match[2]);
    }

    return $time;
}

/** Runs normalise_time() over the given fields of each row, such as the term form's dates. */
function normalise_row_times(array $rows, array $fields): array
{
    return array_map(fn ($row) => is_array($row) ? array_map(normalise_time(...), Arr::only($row, $fields)) + $row : $row, $rows);
}

/** Gives each term date row its type (a concert when it names ensembles, if not given) and keeps only that type's ensemble fields (a rehearsal named as one, or with an empty ensemble list, clears its concert ensembles; a row naming neither leaves them alone); a single-ensemble site's concert plays its one ensemble. */
function normalise_date_types(array $rows): array
{
    return array_map(function ($row) {
        if (! is_array($row)) {
            return $row;
        }
        $clearsEnsembles = isset($row['type']) || array_key_exists('ensemble_ids', $row);
        $row['type'] ??= empty($row['ensemble_ids']) ? 'rehearsal' : 'concert';
        if ($row['type'] === 'concert') {
            unset($row['rehearsal_ensemble_ids'], $row['rehearsal_ensemble_options']);
            if (empty($row['ensemble_ids']) && ($single = single_ensemble())) {
                $row['ensemble_ids'] = [$single->id];
            }
        } elseif ($row['type'] === 'rehearsal') {
            unset($row['ensemble_ids']);
            if ($clearsEnsembles) {
                $row['ensemble_ids'] = [];
            }
        }

        return $row;
    }, $rows);
}

/** Shows a stored "H:i" time in the site's 12- or 24-hour format; anything else is returned unchanged. */
function display_time(?string $time): ?string
{
    return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $time) ? Carbon\Carbon::createFromFormat('H:i', $time)->format(time_format()) : $time;
}

/** Logs a stored value that cannot be read, once an hour each, by where it is and never what it holds. */
function log_unreadable_value(string $column, mixed $id = null): void
{
    if (Cache::add("unreadable:$column:$id", true, now()->addHour())) {
        Log::error('A stored value is corrupted and cannot be read', ['column' => $column, 'id' => $id]);
    }
}

/** The attribute that makes a submit button show a spinner and the given text while its form is sent. */
function loading_text(string $text): HtmlString
{
    return new HtmlString('data-loading-text="'.e($text).'"');
}

/** Deletes the files in a folder on the `local` disk that were last changed more than the given number of seconds ago. */
function delete_old_files(string $folder, int $seconds): void
{
    $disk = Storage::disk('local');
    $disk->delete(array_filter($disk->files($folder), fn (string $path) => $disk->lastModified($path) < now()->getTimestamp() - $seconds));
}
