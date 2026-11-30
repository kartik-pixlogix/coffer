<?php

declare(strict_types=1);

namespace App\Enums;

/** How a client paid an invoice (D169). Razorpay receipts are recorded by its webhook. */
enum PaymentMethod: string
{
    case Bank = 'bank';
    case Upi = 'upi';
    case Razorpay = 'razorpay';
    case Cheque = 'cheque';
    case Cash = 'cash';

    public function label(): string
    {
        return match ($this) {
            self::Bank => 'Bank transfer',
            self::Upi => 'UPI',
            self::Razorpay => 'Razorpay',
            self::Cheque => 'Cheque',
            self::Cash => 'Cash',
        };
    }
}
