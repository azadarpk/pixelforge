<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\LedgerType;
use App\Models\Generation;
use App\Models\LedgerEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The only writer of ledger_entries and users.balance_nano. The balance is a cached
 * sum of the user's ledger entries; both change together under a lock on the user row.
 */
final class Ledger
{
    public function purchase(User $user, int $nano): void
    {
        if ($nano <= 0) {
            throw new InvalidArgumentException('A purchase must be positive.');
        }

        $this->write($user->id, null, LedgerType::Purchase, $nano);
    }

    /**
     * Holds the maximum estimated price so concurrent submissions can't overspend.
     *
     * @throws InsufficientBalanceException
     */
    public function reserve(Generation $generation, int $nano): bool
    {
        return $this->write($generation->user_id, $generation->id, LedgerType::Reservation, -$nano, requireFunds: true);
    }

    /** Gives back whatever was reserved for the generation. No reservation → no-op. */
    public function releaseReservation(Generation $generation): bool
    {
        $reserved = LedgerEntry::query()
            ->where('generation_id', $generation->id)
            ->where('type', LedgerType::Reservation)
            ->value('amount_nano');

        if ($reserved === null) {
            return false;
        }

        return $this->write($generation->user_id, $generation->id, LedgerType::ReservationRelease, -(int) $reserved);
    }

    public function charge(Generation $generation, int $nano): bool
    {
        return $this->write($generation->user_id, $generation->id, LedgerType::Charge, -$nano);
    }

    /**
     * Returns false (and writes nothing) if this generation already has an entry of
     * this type: each generation gets at most one reservation, release and charge.
     * The UNIQUE (generation_id, type) index backs this check up.
     */
    private function write(int $userId, ?int $generationId, LedgerType $type, int $amountNano, bool $requireFunds = false): bool
    {
        return DB::transaction(function () use ($userId, $generationId, $type, $amountNano, $requireFunds): bool {
            // Locking the user serialises every balance change for that user, so the
            // existence check below and the balance check can't race.
            $user = User::query()->whereKey($userId)->lockForUpdate()->firstOrFail();

            if ($generationId !== null && LedgerEntry::query()
                ->where('generation_id', $generationId)
                ->where('type', $type)
                ->exists()) {
                return false;
            }

            if ($requireFunds && $user->balance_nano + $amountNano < 0) {
                throw new InsufficientBalanceException($user->balance_nano, -$amountNano);
            }

            LedgerEntry::query()->create([
                'user_id' => $userId,
                'generation_id' => $generationId,
                'type' => $type,
                'amount_nano' => $amountNano,
            ]);

            User::query()->whereKey($userId)->increment('balance_nano', $amountNano);

            return true;
        });
    }
}
