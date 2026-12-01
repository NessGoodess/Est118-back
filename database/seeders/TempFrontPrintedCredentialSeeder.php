<?php

namespace Database\Seeders;

use App\Enums\CredentialHolderKind;
use App\Enums\CredentialPrintReason;
use App\Enums\CredentialSideStatus;
use App\Enums\EnrollmentStatus;
use App\Enums\PrintBatchStrategy;
use App\Enums\StaffStatus;
use App\Enums\TeacherStatus;
use App\Models\CardDesign;
use App\Models\CredentialPrint;
use App\Models\Enrollment;
use App\Models\Guardian;
use App\Models\Staff;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * TEMPORAL: tarjetas con frente impreso y reverso pendiente para probar
 * el modal de volteo y el banner por audiencia.
 *
 * php artisan db:seed --class="Database\\Seeders\\TempFrontPrintedCredentialSeeder"
 *
 * No se llama desde DatabaseSeeder. No crea trabajos en cola (así salen en pending).
 */
class TempFrontPrintedCredentialSeeder extends Seeder
{
    private const STUDENTS = 6;

    private const TEACHERS = 3;

    private const STAFF = 2;

    private const GUARDIANS = 3;

    public function run(): void
    {
        $userId = User::query()->value('id');
        $now = now();

        $this->seedStudents($userId, $now);
        $this->seedPeople(
            CredentialHolderKind::Teachers,
            Teacher::query()->where('status', TeacherStatus::ACTIVE)->with('profile')->limit(self::TEACHERS)->get(),
            $userId,
            $now
        );
        $this->seedPeople(
            CredentialHolderKind::Staff,
            Staff::query()->where('status', StaffStatus::ACTIVE)->with('profile')->limit(self::STAFF)->get(),
            $userId,
            $now
        );
        $this->seedPeople(
            CredentialHolderKind::Guardians,
            Guardian::query()->with('profile')->limit(self::GUARDIANS)->get(),
            $userId,
            $now
        );
    }

    private function seedStudents(?int $userId, $now): void
    {
        $groupId = Enrollment::query()
            ->where('status', EnrollmentStatus::Active)
            ->selectRaw('class_group_id, count(*) as n')
            ->groupBy('class_group_id')
            ->orderByDesc('n')
            ->value('class_group_id');

        if (! $groupId) {
            $this->command?->warn('Temp fronts: no hay alumnos activos.');

            return;
        }

        $enrollments = Enrollment::query()
            ->where('class_group_id', $groupId)
            ->where('status', EnrollmentStatus::Active)
            ->with('student')
            ->limit(self::STUDENTS)
            ->get();

        $openIds = CredentialPrint::query()->open()->whereNotNull('student_id')->pluck('student_id');
        $picked = $enrollments->filter(fn (Enrollment $e) => $e->student && ! $openIds->contains($e->student_id));
        if ($picked->isEmpty()) {
            $this->command?->warn('Temp fronts: los alumnos del grupo ya tienen tarjeta abierta.');

            return;
        }

        $design = $this->designFor(CredentialHolderKind::Students);
        $batchUuid = (string) Str::uuid();

        foreach ($picked as $enrollment) {
            CredentialPrint::query()->create([
                'student_id' => $enrollment->student_id,
                'profile_id' => $enrollment->student->profile_id,
                'kind' => CredentialHolderKind::Students,
                'academic_year_id' => $enrollment->academic_year_id,
                'card_design_id' => $design?->id,
                'faces_mode' => 'double',
                'front_status' => CredentialSideStatus::Printed,
                'back_status' => CredentialSideStatus::Pending,
                'strategy' => PrintBatchStrategy::FrontsThenBacks,
                'batch_uuid' => $batchUuid,
                'reason' => CredentialPrintReason::Initial,
                'created_by' => $userId,
                'front_printed_at' => $now->copy()->subMinutes(5),
            ]);
        }

        $this->command?->info("Temp fronts: {$picked->count()} alumnos (grupo {$groupId}) lote {$batchUuid}");
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Teacher|Staff|Guardian>  $holders
     */
    private function seedPeople(CredentialHolderKind $kind, $holders, ?int $userId, $now): void
    {
        if ($holders->isEmpty()) {
            $this->command?->warn("Temp fronts: no hay {$kind->value}.");

            return;
        }

        $openProfiles = CredentialPrint::query()
            ->open()
            ->where('kind', $kind)
            ->pluck('profile_id');
        $picked = $holders->filter(fn ($h) => $h->profile_id && ! $openProfiles->contains($h->profile_id));
        if ($picked->isEmpty()) {
            $this->command?->warn("Temp fronts: {$kind->value} ya tienen tarjeta abierta.");

            return;
        }

        $design = $this->designFor($kind);
        $batchUuid = (string) Str::uuid();

        foreach ($picked as $holder) {
            CredentialPrint::query()->create([
                'student_id' => null,
                'profile_id' => $holder->profile_id,
                'kind' => $kind,
                'card_design_id' => $design?->id,
                'faces_mode' => 'double',
                'front_status' => CredentialSideStatus::Printed,
                'back_status' => CredentialSideStatus::Pending,
                'strategy' => PrintBatchStrategy::FrontsThenBacks,
                'batch_uuid' => $batchUuid,
                'reason' => CredentialPrintReason::Initial,
                'created_by' => $userId,
                'front_printed_at' => $now->copy()->subMinutes(3),
            ]);
        }

        $this->command?->info("Temp fronts: {$picked->count()} {$kind->value} lote {$batchUuid}");
    }

    private function designFor(CredentialHolderKind $kind): ?CardDesign
    {
        return CardDesign::query()
            ->where('is_active', true)
            ->where('audience', $kind->value)
            ->orderByDesc('is_default')
            ->first();
    }
}
