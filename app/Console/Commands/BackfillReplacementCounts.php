<?php

namespace App\Console\Commands;

use App\Models\CredentialReprintRequest;
use Illuminate\Console\Command;

class BackfillReplacementCounts extends Command
{
    protected $signature = 'credentials:backfill-replacement-counts
                            {--year= : Solo este academic_year_id}';

    protected $description = 'Recalcula Repuesto # del seguimiento a partir de reimpresiones ya impresas';

    public function handle(): int
    {
        $year = $this->option('year');
        $yearId = $year !== null && $year !== '' ? (int) $year : null;

        $written = CredentialReprintRequest::backfillReplacementCounts($yearId);

        $this->info($written === 1
            ? '1 alumno/ciclo actualizado.'
            : "{$written} alumnos/ciclos actualizados.");

        return self::SUCCESS;
    }
}
