<?php

namespace App\Enums;

enum InventoryTransactionType: string
{
    case Purchase = 'purchase';
    case Sale = 'sale';
    case Return = 'return';
    case Adjustment = 'adjustment';
    case Damage = 'damage';
    case Transfer = 'transfer';
    case OpeningStock = 'opening_stock';
    case Reservation = 'reservation';
    case ReservationRelease = 'reservation_release';
}
