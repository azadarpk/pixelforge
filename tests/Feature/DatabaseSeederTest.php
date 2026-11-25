<?php

use App\Models\LedgerEntry;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;

// The Render container seeds on every boot (SEED_ON_BOOT=true).
test('seeding twice creates each account and its starting credit once', function () {
    $this->seed(DatabaseSeeder::class);
    $this->seed(DatabaseSeeder::class);

    expect(User::query()->count())->toBe(2)
        ->and(LedgerEntry::query()->count())->toBe(2);

    $admin = User::query()->where('email', 'admin@example.com')->firstOrFail();
    expect($admin->is_admin)->toBeTrue()
        ->and($admin->balance_nano)->toBe(5_000_000_000);

    User::query()->each(fn (User $user) => assertBalanceMatchesLedger($user));
});

test('production seeding refuses the default password', function () {
    app()->detectEnvironment(fn () => 'production');

    // Directly, not via db:seed: that command asks for confirmation on production.
    app(DatabaseSeeder::class)->run();
})->throws(RuntimeException::class, 'Set ADMIN_PASSWORD');
