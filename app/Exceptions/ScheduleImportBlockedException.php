<?php

namespace App\Exceptions;

use App\Services\Schedules\ScheduleImportSummary;
use RuntimeException;

class ScheduleImportBlockedException extends RuntimeException
{
    public function __construct(
        public readonly ScheduleImportSummary $summary,
        string $message = 'Resuelve coincidencias y conflictos antes de aplicar.',
    ) {
        parent::__construct($message);
    }
}
