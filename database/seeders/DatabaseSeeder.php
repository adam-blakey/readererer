<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(SetupGroupSeeder::class);
        $this->call(UserSeeder::class);
        $this->call(InstrumentFamilySeeder::class);
        $this->call(EnsembleSeeder::class);
        $this->call(LocationSeeder::class);
        $this->call(TermSeeder::class);
        $this->call(AttendanceSeeder::class);
        $this->call(EmailLogSeeder::class);
        $this->call(RegisterEntrySeeder::class);
    }
}
