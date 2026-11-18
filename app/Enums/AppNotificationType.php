<?php

namespace App\Enums;

enum AppNotificationType: string
{
    case PreEnrollmentCreated = 'pre_enrollment.created';
    case ScheduleImportCompleted = 'schedules.import_completed';

    public function label(): string
    {
        return match ($this) {
            self::PreEnrollmentCreated => 'Nueva preinscripción',
            self::ScheduleImportCompleted => 'Horarios importados',
        };
    }
}
