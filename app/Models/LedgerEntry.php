<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\LedgerType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only: rows are never updated or deleted. Only App\Services\Billing\Ledger writes them.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $generation_id
 * @property LedgerType $type
 * @property int $amount_nano
 * @property CarbonImmutable $created_at
 */
class LedgerEntry extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'type' => LedgerType::class,
            'amount_nano' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Generation, $this> */
    public function generation(): BelongsTo
    {
        return $this->belongsTo(Generation::class);
    }
}
