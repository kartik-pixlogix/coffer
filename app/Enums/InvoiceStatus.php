<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where an invoice stands (D166). Only `draft` and `issued` are stored; the rest are worked
 * out from what has been received, credited and written off, and the due date.
 */
enum InvoiceStatus: string
{
    case Draft = 'draft';
    case Issued = 'issued';
    case Overdue = 'overdue';
    case PartPaid = 'part_paid';
    case Paid = 'paid';
    case Credited = 'credited';
    case WrittenOff = 'written_off';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Issued => 'Due',
            self::Overdue => 'Overdue',
            self::PartPaid => 'Part paid',
            self::Paid => 'Paid',
            self::Credited => 'Cancelled by credit note',
            self::WrittenOff => 'Written off',
        };
    }

    /** The StatusPill tone. */
    public function tone(): string
    {
        return match ($this) {
            self::Draft => 'neutral',
            self::Issued, self::PartPaid => 'info',
            self::Overdue => 'neg',
            self::Paid => 'pos',
            self::Credited, self::WrittenOff => 'warn',
        };
    }
}
