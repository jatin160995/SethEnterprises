<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    /**
     * Creates the owner and one staff login from OWNER_* / STAFF_* in .env.
     * A missing password is generated and printed once, so no password lives in the code.
     */
    public function run(): void
    {
        foreach (['owner' => 'Owner', 'staff' => 'Counter Staff'] as $role => $name) {
            $prefix = strtoupper($role);
            $password = env("{$prefix}_PASSWORD");
            if (blank($password)) {
                $password = Str::password(16, symbols: false);
                $this->command?->warn("{$name} password (save it now, or set {$prefix}_PASSWORD in .env): {$password}");
            }

            User::updateOrCreate(['email' => env("{$prefix}_EMAIL", "{$role}@example.test")], [
                'name' => $name,
                'role' => $role,
                'password' => $password,
            ]);
        }

        if (env('SEED_SAMPLE_CATALOG', true)) {
            $this->call(SampleCatalogSeeder::class);
        }
    }
}
