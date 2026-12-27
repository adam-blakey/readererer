<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array COLUMNS = [
        'users' => [
            'phone_number', 'address_line1', 'address_line2', 'address_city', 'address_post_code',
            'emergency_contact_name', 'emergency_contact_number', 'emergency_contact_relationship',
            'emergency_contact_address_line1', 'emergency_contact_address_line2', 'emergency_contact_address_city', 'emergency_contact_address_post_code',
            'date_of_birth',
        ],
        'register_entries' => ['notes'],
        'attendances' => ['dep_name'],
        'email_recipients' => ['name', 'email'],
    ];

    // Encrypted values are longer than 255 characters, so the columns become text.
    public function up(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            Schema::table($table, function (Blueprint $blueprint) use ($columns) {
                foreach ($columns as $column) {
                    $blueprint->text($column)->nullable()->change();
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            Schema::table($table, function (Blueprint $blueprint) use ($columns) {
                foreach ($columns as $column) {
                    $column === 'date_of_birth' ? $blueprint->date($column)->nullable()->change() : $blueprint->string($column)->nullable()->change();
                }
            });
        }
    }
};
