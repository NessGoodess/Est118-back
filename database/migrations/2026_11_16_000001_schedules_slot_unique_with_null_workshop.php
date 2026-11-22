<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'sqlite') {
            if (Schema::hasIndex('schedules', 'schedules_desdoble_unique')) {
                Schema::table('schedules', function (Blueprint $table) {
                    $table->dropUnique('schedules_desdoble_unique');
                });
            }
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS schedules_slot_unique ON schedules (school_class_id, COALESCE(workshop_id, 0), day, start_time)');

            return;
        }

        // MySQL: el unique compuesto sostiene school_class_id (FK).
        // Índices simples primero; luego unique funcional (sin columna STORED:
        // generated columns sobre FK disparan error 1215).
        $needsSchoolClassIndex = ! $this->hasStandaloneColumnIndex('schedules', 'school_class_id');
        $needsWorkshopIndex = ! $this->hasStandaloneColumnIndex('schedules', 'workshop_id');

        if ($needsSchoolClassIndex || $needsWorkshopIndex) {
            Schema::table('schedules', function (Blueprint $table) use ($needsSchoolClassIndex, $needsWorkshopIndex) {
                if ($needsSchoolClassIndex) {
                    $table->index('school_class_id', 'schedules_school_class_id_index');
                }
                if ($needsWorkshopIndex) {
                    $table->index('workshop_id', 'schedules_workshop_id_index');
                }
            });
        }

        // Limpieza si un intento previo dejó workshop_key a medias.
        if (Schema::hasColumn('schedules', 'workshop_key')) {
            if (Schema::hasIndex('schedules', 'schedules_slot_unique')) {
                Schema::table('schedules', function (Blueprint $table) {
                    $table->dropUnique('schedules_slot_unique');
                });
            }
            Schema::table('schedules', function (Blueprint $table) {
                $table->dropColumn('workshop_key');
            });
        }

        if (! Schema::hasIndex('schedules', 'schedules_slot_unique')) {
            DB::statement(
                'CREATE UNIQUE INDEX schedules_slot_unique ON schedules (school_class_id, (IFNULL(workshop_id, 0)), day, start_time)'
            );
        }

        if (Schema::hasIndex('schedules', 'schedules_desdoble_unique')) {
            Schema::table('schedules', function (Blueprint $table) {
                $table->dropUnique('schedules_desdoble_unique');
            });
        }
    }

    public function down(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if (Schema::hasIndex('schedules', 'schedules_slot_unique')) {
            Schema::table('schedules', function (Blueprint $table) {
                $table->dropUnique('schedules_slot_unique');
            });
        }

        if ($driver !== 'sqlite') {
            if (Schema::hasColumn('schedules', 'workshop_key')) {
                Schema::table('schedules', function (Blueprint $table) {
                    $table->dropColumn('workshop_key');
                });
            }
            Schema::table('schedules', function (Blueprint $table) {
                if (Schema::hasIndex('schedules', 'schedules_school_class_id_index')) {
                    $table->dropIndex('schedules_school_class_id_index');
                }
                if (Schema::hasIndex('schedules', 'schedules_workshop_id_index')) {
                    $table->dropIndex('schedules_workshop_id_index');
                }
            });
        }

        if (! Schema::hasIndex('schedules', 'schedules_desdoble_unique')) {
            Schema::table('schedules', function (Blueprint $table) {
                $table->unique(
                    ['school_class_id', 'workshop_id', 'day', 'start_time'],
                    'schedules_desdoble_unique'
                );
            });
        }
    }

    /**
     * True si existe un índice de UNA sola columna sobre $column
     * (no cuenta uniques compuestos que solo la usan como prefijo).
     */
    private function hasStandaloneColumnIndex(string $table, string $column): bool
    {
        $indexes = DB::select(
            'SELECT INDEX_NAME
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = ?
               AND COLUMN_NAME = ?
               AND SEQ_IN_INDEX = 1',
            [$table, $column]
        );

        foreach ($indexes as $index) {
            $count = DB::selectOne(
                'SELECT COUNT(*) AS c
                 FROM information_schema.STATISTICS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = ?
                   AND INDEX_NAME = ?',
                [$table, $index->INDEX_NAME]
            );
            if ((int) ($count->c ?? 0) === 1) {
                return true;
            }
        }

        return false;
    }
};
