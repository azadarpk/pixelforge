<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\Billing\Ledger;
use App\Support\Nanodollars;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Creates the reviewer accounts listed in the README. Safe to run on every boot:
     * existing accounts (and their balances) are left untouched.
     */
    public function run(): void
    {
        $this->user('admin@example.com', 'Admin', $this->password('ADMIN_PASSWORD'), isAdmin: true);
        $this->user('demo@example.com', 'Demo User', $this->password('DEMO_PASSWORD'));
    }

    /**
     * ADMIN_PASSWORD / DEMO_PASSWORD (SEED_* kept for older .env files). The "password"
     * default is only for local use: production must set real ones.
     */
    private function password(string $name): string
    {
        $password = env($name) ?: env('SEED_'.$name);

        if (! $password && app()->isProduction()) {
            throw new \RuntimeException("Set {$name} before seeding production.");
        }

        return $password ?: 'password';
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
