<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\Billing\Ledger;
use App\Support\Nanodollars;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Creates the reviewer accounts listed in the README. Safe to run more than once.
     */
    public function run(): void
    {
        $this->user('admin@example.com', 'Admin', env('SEED_ADMIN_PASSWORD') ?: 'password', isAdmin: true);
        $this->user('demo@example.com', 'Demo User', env('SEED_DEMO_PASSWORD') ?: 'password');
    }

    private function user(string $email, string $name, string $password, bool $isAdmin = false): User
    {
        $user = User::query()->firstOrNew(['email' => $email]);

        if (! $user->exists) {
            // is_admin is deliberately not mass-assignable.
            $user->forceFill([
                'name' => $name,
                'password' => $password,
                'email_verified_at' => now(),
                'is_admin' => $isAdmin,
            ])->save();

            // Starting credits so reviewers can generate straight away.
            app(Ledger::class)->purchase($user, Nanodollars::fromUsd('5.00'));
        }

        return $user;
    }
}
