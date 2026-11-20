<?php

declare(strict_types=1);

namespace App\Enums;

enum LedgerType: string
{
    case Purchase = 'purchase';
    case Reservation = 'reservation';
    case ReservationRelease = 'reservation_release';
    case Charge = 'charge';

    public function label(): string
    {
        return match ($this) {
            self::Purchase => 'Credit purchase',
            self::Reservation => 'Reserved for generation',
            self::ReservationRelease => 'Reservation released',
            self::Charge => 'Generation charge',
        };
    }
}
