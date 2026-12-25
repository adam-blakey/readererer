<?php

use App\Models\Ensemble;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

test('the user ensemble unique index migration merges duplicate memberships', function () {
    $migration = require database_path('migrations/2026_12_18_000000_add_unique_index_to_user_ensemble_table.php');
    (require database_path('migrations/2026_12_21_000000_add_dates_to_user_ensemble_table.php'))->down();
    $family = make_instrument_family()->id;
    [$first, $second, $third] = Ensemble::factory()->count(3)->create()->modelKeys();
    $user = make_user()->id;
    $insert = fn (int $ensemble, ?int $instrument = null, ?string $row = null, ?int $column = null) => DB::table('user_ensemble')->insertGetId([
        'user_id' => $user, 'ensemble_id' => $ensemble, 'instrument_family_id' => $instrument, 'seat_row' => $row, 'seat_column' => $column,
    ]);

    $migration->down();
    $insert($first);
    $firstKept = $insert($first, $family);
    $insert($first, null, 'B', 3);
    $insert($second, $family);
    $secondKept = $insert($second, $family, 'A', 1);
    $thirdKept = $insert($third);
    $insert($third);

    $migration->up();

    expect(DB::table('user_ensemble')->orderBy('id')->get(['id', 'ensemble_id', 'instrument_family_id', 'seat_row', 'seat_column'])->map(fn ($row) => (array) $row)->all())->toBe([
        ['id' => $firstKept, 'ensemble_id' => $first, 'instrument_family_id' => $family, 'seat_row' => 'B', 'seat_column' => '3'],
        ['id' => $secondKept, 'ensemble_id' => $second, 'instrument_family_id' => $family, 'seat_row' => 'A', 'seat_column' => '1'],
        ['id' => $thirdKept, 'ensemble_id' => $third, 'instrument_family_id' => null, 'seat_row' => null, 'seat_column' => null],
    ]);
    expect(fn () => $insert($first))->toThrow(UniqueConstraintViolationException::class);
});
