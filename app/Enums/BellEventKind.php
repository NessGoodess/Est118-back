<?php

namespace App\Enums;

enum BellEventKind: string
{
    case Entrance = 'entrance';
    case PeriodEnd = 'period_end';
    case Recess = 'recess';
    case Dismissal = 'dismissal';
    case Other = 'other';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
