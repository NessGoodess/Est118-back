<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schedules', function (Blueprint $table) {
            $table->dropUnique('schedules_desdoble_unique');
        });

        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'sqlite') {
            DB::statement('CREATE UNIQUE INDEX schedules_slot_unique ON schedules (school_class_id, COALESCE(workshop_id, 0), day, start_time)');

            return;
        }

        Schema::table('schedules', function (Blueprint $table) {
            $table->unsignedBigInteger('workshop_key')->nullable()->storedAs('IFNULL(workshop_id, 0)');
            $table->unique(['school_class_id', 'workshop_key', 'day', 'start_time'], 'schedules_slot_unique');
        });
    }

    public function down(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'sqlite') {
            Schema::table('schedules', function (Blueprint $table) {
                $table->dropUnique('schedules_slot_unique');
            });
        } else {
            Schema::table('schedules', function (Blueprint $table) {
                $table->dropUnique('schedules_slot_unique');
                $table->dropColumn('workshop_key');
            });
        }

        Schema::table('schedules', function (Blueprint $table) {
            $table->unique(
                ['school_class_id', 'workshop_id', 'day', 'start_time'],
                'schedules_desdoble_unique'
            );
        });
    }
};
