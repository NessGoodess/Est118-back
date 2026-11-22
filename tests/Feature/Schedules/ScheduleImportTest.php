<?php

namespace Tests\Feature\Schedules;

use App\Enums\AdmissionWorkshop;
use App\Models\AcademicYear;
use App\Models\ClassGroup;
use App\Models\GradeLevel;
use App\Models\Profile;
use App\Models\Schedule;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\User;
use App\Models\Workshop;
use App\Models\WorkshopOffering;
use App\Notifications\ScheduleImportCompletedNotification;
use App\Services\Schedules\ScheduleImportService;
use Database\Seeders\filler\SubjectSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ScheduleImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_import_creates_regular_and_workshop_schedules(): void
    {
        $year = $this->seedYearWithGroup('2°', 'A');
        Subject::query()->firstOrCreate(['name' => 'Español']);
        $this->tecnologia();
        $workshops = $this->seedWorkshops($year);

        $this->makeTeacher('Raymundo', 'Cruz Islas');

        $summary = app(ScheduleImportService::class)->import(
            academicYearId: $year->id,
            gruposPath: $this->writeGruposFixture(),
            docentesPath: $this->writeDocentesFixture(),
            dryRun: false,
        );

        $this->assertGreaterThanOrEqual(2, $summary->created);
        $this->assertTrue(Schedule::query()->where('schedule_type', 'regular')->exists());
        $this->assertTrue(
            Schedule::query()
                ->where('schedule_type', 'workshop')
                ->where('workshop_id', $workshops['DISENO']->id)
                ->exists()
        );
    }

    public function test_import_reads_institutional_split_time_columns(): void
    {
        $year = $this->seedYearWithGroup('1°', 'A');
        Subject::query()->firstOrCreate(['name' => 'Español']);
        Subject::query()->firstOrCreate(['name' => 'Formación Cívica y Ética']);
        $this->tecnologia();
        $workshops = $this->seedWorkshops($year);
        $this->makeTeacher('Raymundo', 'Cruz Islas');

        $grupos = new Spreadsheet;
        $sheet = $grupos->getActiveSheet();
        $sheet->setTitle('1A');
        $sheet->setCellValue('A12', 'HORA');
        $sheet->setCellValue('C12', 'LUNES');
        $sheet->setCellValue('E12', 'HORA');
        $sheet->setCellValue('G12', 'MARTES');
        $sheet->setCellValue('H12', 'MIÉRCOLES');
        $sheet->setCellValue('I12', 'JUEVES');
        $sheet->setCellValue('J12', 'VIERNES');
        $sheet->setCellValue('A13', '7:00 - 7:45');
        $sheet->setCellValue('C13', 'FORM. CIV. Y ÉTICA');
        $sheet->setCellValue('E13', '7:00 - 7:50');
        $sheet->setCellValue('G13', 'ESPAÑOL');
        $sheet->setCellValue('A21', '10:15 - 11:00');
        $sheet->setCellValue('C21', 'TECNOLOGÍA');
        $gruposPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'grupos-institucional.xlsx';
        (new Xlsx($grupos))->save($gruposPath);

        $docentes = new Spreadsheet;
        $docSheet = $docentes->getActiveSheet();
        $docSheet->setTitle('Raymundo');
        $docSheet->setCellValue('L9', 'TALLER DE: Dibujo');
        $docSheet->setCellValue('A13', 'DISEÑO INDUSTRIAL');
        $docSheet->setCellValue('A17', 'HORA');
        $docSheet->setCellValue('C17', 'LUNES');
        $docSheet->setCellValue('E17', 'HORA');
        $docSheet->setCellValue('H17', 'MARTES');
        $docSheet->setCellValue('J17', 'MIÉRCOLES');
        $docSheet->setCellValue('L17', 'JUEVES');
        $docSheet->setCellValue('A18', '7:00 - 7:45');
        $docSheet->setCellValue('C18', '1 DEF');
        $docSheet->setCellValue('E18', '10:15 - 11:00');
        $docSheet->setCellValue('H18', '1 A');
        $docentesPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'docentes-institucional.xlsx';
        (new Xlsx($docentes))->save($docentesPath);

        $summary = app(ScheduleImportService::class)->import(
            academicYearId: $year->id,
            gruposPath: $gruposPath,
            docentesPath: $docentesPath,
            dryRun: false,
        );

        $this->assertGreaterThanOrEqual(2, $summary->planned);
        $this->assertTrue(Schedule::query()->where('schedule_type', 'regular')->where('day', 'Lunes')->exists());
        $this->assertTrue(Schedule::query()->where('schedule_type', 'regular')->where('day', 'Martes')->exists());
        $this->assertTrue(
            Schedule::query()
                ->where('schedule_type', 'workshop')
                ->where('workshop_id', $workshops['DISENO']->id)
                ->where('day', 'Martes')
                ->exists()
        );
    }

    public function test_import_assigns_regular_teacher_from_academic_sheet(): void
    {
        $year = $this->seedYearWithGroup('2°', 'A');
        Subject::query()->firstOrCreate(['name' => 'Español']);
        $this->tecnologia();
        $this->seedWorkshops($year);
        $teacher = $this->makeTeacher('Esmeralda', 'Orozco');

        $summary = app(ScheduleImportService::class)->import(
            academicYearId: $year->id,
            gruposPath: $this->writeGruposFixture(),
            docentesPath: $this->writeAcademicDocentesFixture(),
            dryRun: false,
        );

        $this->assertGreaterThanOrEqual(1, $summary->teachersAssigned);
        $this->assertTrue(
            Schedule::query()
                ->where('schedule_type', 'regular')
                ->where('day', 'Lunes')
                ->where('teacher_id', $teacher->id)
                ->exists()
        );
    }

    public function test_import_skips_atencion_sheet_and_records_unmatched_teachers(): void
    {
        $year = $this->seedYearWithGroup('2°', 'A');
        Subject::query()->firstOrCreate(['name' => 'Español']);
        $this->tecnologia();
        $this->seedWorkshops($year);

        $ss = new Spreadsheet;
        $atencion = $ss->getActiveSheet();
        $atencion->setTitle('ATENCIÓN');
        $atencion->fromArray([
            ['Hora', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'],
            ['07:00-07:50', '2 A', '2 A', '2 A', '2 A', '2 A'],
        ]);
        $unknown = $ss->createSheet();
        $unknown->setTitle('Ximena');
        $unknown->fromArray([
            ['Hora', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'],
            ['07:00-07:50', '2 A', '2 A', '2 A', '2 A', '2 A'],
        ]);
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'docentes-unmatched.xlsx';
        (new Xlsx($ss))->save($path);

        $summary = app(ScheduleImportService::class)->import(
            academicYearId: $year->id,
            gruposPath: $this->writeGruposFixture(),
            docentesPath: $path,
            dryRun: true,
        );

        $this->assertContains('Ximena', $summary->unmatchedTeachers);
        $this->assertFalse($summary->canApply);
        $this->assertNotEmpty($summary->teachers['unmatched']);
        $this->assertFalse(collect($summary->unmatchedTeachers)->contains(
            fn (string $name) => str_contains(mb_strtolower($name), 'atenci')
        ));
    }

    public function test_import_matches_26_27_subject_aliases(): void
    {
        $year = $this->seedYearWithGroup('1°', 'A');
        Subject::query()->firstOrCreate(['name' => 'Matematicas']);
        Subject::query()->firstOrCreate(['name' => 'Educación Física']);
        $this->tecnologia();

        $ss = new Spreadsheet;
        $sheet = $ss->getActiveSheet();
        $sheet->setTitle('1A');
        $sheet->fromArray([
            ['Hora', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'],
            ['07:00-07:50', 'MATEMÁTICAS:', 'EDUC. FÍSICA:', 'TECNOLOGÍAS:', 'MATEMÁTICAS:', 'EDUC. FÍSICA:'],
        ]);
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'grupos-aliases.xlsx';
        (new Xlsx($ss))->save($path);

        $summary = app(ScheduleImportService::class)->import(
            academicYearId: $year->id,
            gruposPath: $path,
            dryRun: false,
        );

        $this->assertSame([], $summary->unmatchedSubjects);
        $this->assertGreaterThanOrEqual(4, $summary->created);
        $this->assertTrue(
            Schedule::query()->where('schedule_type', 'regular')->where('day', 'Lunes')->exists()
        );
        $this->assertFalse(
            Schedule::query()->where('schedule_type', 'regular')->where('day', 'Miércoles')->exists(),
            'Tecnología from the grupos file must not create a regular slot'
        );
    }

    public function test_http_import_requires_permission(): void
    {
        $year = $this->seedYearWithGroup('2°', 'A');
        $this->tecnologia();
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $this->post('/api/schedules/import', [
            'academic_year_id' => $year->id,
            'grupos' => $this->uploaded($this->writeGruposFixture(), 'grupos.xlsx'),
            'dry_run' => true,
        ], ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_http_import_validates_grupos_file(): void
    {
        $year = $this->seedYearWithGroup('2°', 'A');
        $this->tecnologia();
        Sanctum::actingAs($this->userWithImportPermission());

        $this->post('/api/schedules/import', [
            'academic_year_id' => $year->id,
            'dry_run' => true,
        ], ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_http_dry_run_returns_summary_without_persisting(): void
    {
        $year = $this->seedYearWithGroup('2°', 'A');
        Subject::query()->firstOrCreate(['name' => 'Español']);
        $this->tecnologia();
        Sanctum::actingAs($this->userWithImportPermission());

        $this->post('/api/schedules/import', [
            'academic_year_id' => $year->id,
            'grupos' => $this->uploaded($this->writeGruposFixture(), 'grupos.xlsx'),
            'dry_run' => true,
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.dry_run', true)
            ->assertJsonPath('data.created', 0)
            ->assertJsonPath('data.can_apply', true)
            ->assertJsonStructure(['data' => ['subjects' => ['matched', 'ambiguous', 'unmatched'], 'catalog' => ['subjects', 'teachers']]]);

        $this->assertSame(0, Schedule::query()->count());
    }

    public function test_http_write_persists_and_notifies(): void
    {
        Notification::fake();
        $year = $this->seedYearWithGroup('2°', 'A');
        Subject::query()->firstOrCreate(['name' => 'Español']);
        $this->tecnologia();
        $actor = $this->userWithImportPermission();
        $other = $this->userWithImportPermission();
        Sanctum::actingAs($actor);

        $this->post('/api/schedules/import', [
            'academic_year_id' => $year->id,
            'grupos' => $this->uploaded($this->writeGruposFixture(), 'grupos.xlsx'),
            'dry_run' => false,
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.dry_run', false);

        $this->assertGreaterThan(0, Schedule::query()->count());
        Notification::assertSentTo($other, ScheduleImportCompletedNotification::class);
        Notification::assertNotSentTo($actor, ScheduleImportCompletedNotification::class);
    }

    public function test_import_expands_merged_subject_cells(): void
    {
        $year = $this->seedYearWithGroup('2°', 'A');
        Subject::query()->firstOrCreate(['name' => 'Español']);
        $this->tecnologia();

        $ss = new Spreadsheet;
        $sheet = $ss->getActiveSheet();
        $sheet->setTitle('2A');
        $sheet->fromArray([
            ['Hora', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'],
            ['07:00-07:50', 'Español', '', '', '', ''],
            ['07:50-08:40', '', '', '', '', ''],
        ]);
        $sheet->mergeCells('B2:B3');
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'grupos-merged.xlsx';
        (new Xlsx($ss))->save($path);

        $summary = app(ScheduleImportService::class)->import(
            academicYearId: $year->id,
            gruposPath: $path,
            dryRun: false,
        );

        $this->assertSame(2, Schedule::query()->where('schedule_type', 'regular')->count());
        $this->assertTrue(Schedule::query()->where('start_time', '07:00:00')->exists());
        $this->assertTrue(Schedule::query()->where('start_time', '07:50:00')->exists());
        $this->assertGreaterThanOrEqual(2, $summary->created);
    }

    public function test_import_does_not_pick_ambiguous_teachers(): void
    {
        $year = $this->seedYearWithGroup('2°', 'A');
        Subject::query()->firstOrCreate(['name' => 'Español']);
        $this->tecnologia();
        $this->makeTeacher('Alejandro', 'García');
        $this->makeTeacher('Alejandro', 'López');

        $ss = new Spreadsheet;
        $sheet = $ss->getActiveSheet();
        $sheet->setTitle('Alejandro');
        $sheet->fromArray([
            ['Hora', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'],
            ['07:00-07:50', '2 A', '2 A', '2 A', '2 A', '2 A'],
        ]);
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'docentes-ambiguo.xlsx';
        (new Xlsx($ss))->save($path);

        $summary = app(ScheduleImportService::class)->import(
            academicYearId: $year->id,
            gruposPath: $this->writeGruposFixture(),
            docentesPath: $path,
            dryRun: true,
        );

        $this->assertFalse($summary->canApply);
        $this->assertNotEmpty($summary->teachers['ambiguous']);
        $this->assertSame('Alejandro', $summary->teachers['ambiguous'][0]['excel']);
        $this->assertCount(2, $summary->teachers['ambiguous'][0]['candidates']);
        $this->assertSame(0, Schedule::query()->whereNotNull('teacher_id')->count());
    }

    public function test_import_ignores_inactive_teacher_with_same_name(): void
    {
        $year = $this->seedYearWithGroup('2°', 'A');
        Subject::query()->firstOrCreate(['name' => 'Español']);
        $this->tecnologia();
        $active = $this->makeTeacher('Alejandro', 'García');
        $inactive = $this->makeTeacher('Alejandro', 'López', 'inactive');

        $ss = new Spreadsheet;
        $sheet = $ss->getActiveSheet();
        $sheet->setTitle('Alejandro');
        $sheet->fromArray([
            ['Hora', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'],
            ['07:00-07:50', '2 A', '2 A', '2 A', '2 A', '2 A'],
        ]);
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'docentes-baja.xlsx';
        (new Xlsx($ss))->save($path);

        $summary = app(ScheduleImportService::class)->import(
            academicYearId: $year->id,
            gruposPath: $this->writeGruposFixture(),
            docentesPath: $path,
            dryRun: false,
        );

        $this->assertTrue($summary->canApply);
        $this->assertSame([], $summary->teachers['ambiguous']);
        $this->assertNotContains($inactive->id, collect($summary->catalog['teachers'])->pluck('id'));
        $this->assertTrue(
            Schedule::query()->where('teacher_id', $active->id)->exists()
        );
        $this->assertFalse(
            Schedule::query()->where('teacher_id', $inactive->id)->exists()
        );
    }

    public function test_import_matches_second_given_name(): void
    {
        $year = $this->seedYearWithGroup('2°', 'A');
        Subject::query()->firstOrCreate(['name' => 'Español']);
        $this->tecnologia();
        $teacher = $this->makeTeacher('Juan Carlos', 'Ramírez');

        $ss = new Spreadsheet;
        $sheet = $ss->getActiveSheet();
        $sheet->setTitle('Carlos');
        $sheet->fromArray([
            ['Hora', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'],
            ['07:00-07:50', '2 A', '2 A', '2 A', '2 A', '2 A'],
        ]);
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'docentes-segundo-nombre.xlsx';
        (new Xlsx($ss))->save($path);

        $summary = app(ScheduleImportService::class)->import(
            academicYearId: $year->id,
            gruposPath: $this->writeGruposFixture(),
            docentesPath: $path,
            dryRun: false,
        );

        $this->assertTrue($summary->canApply);
        $this->assertGreaterThanOrEqual(1, $summary->teachersAssigned);
        $this->assertTrue(
            Schedule::query()->where('teacher_id', $teacher->id)->exists()
        );
    }

    public function test_import_apply_uses_teacher_map_and_rejects_unresolved(): void
    {
        $year = $this->seedYearWithGroup('2°', 'A');
        Subject::query()->firstOrCreate(['name' => 'Español']);
        $this->tecnologia();
        $teacher = $this->makeTeacher('Laura', 'Méndez');
        Sanctum::actingAs($this->userWithImportPermission());

        $ss = new Spreadsheet;
        $sheet = $ss->getActiveSheet();
        $sheet->setTitle('Ximena');
        $sheet->fromArray([
            ['Hora', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'],
            ['07:00-07:50', '2 A', '2 A', '2 A', '2 A', '2 A'],
        ]);
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'docentes-map.xlsx';
        (new Xlsx($ss))->save($path);
        $grupos = $this->uploaded($this->writeGruposFixture(), 'grupos.xlsx');

        $this->post('/api/schedules/import', [
            'academic_year_id' => $year->id,
            'grupos' => $grupos,
            'docentes' => $this->uploaded($path, 'docentes.xlsx'),
            'dry_run' => false,
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('data.can_apply', false);

        $this->assertSame(0, Schedule::query()->count());

        $this->post('/api/schedules/import', [
            'academic_year_id' => $year->id,
            'grupos' => $this->uploaded($this->writeGruposFixture(), 'grupos.xlsx'),
            'docentes' => $this->uploaded($path, 'docentes.xlsx'),
            'dry_run' => false,
            'teacher_map' => json_encode(['Ximena' => $teacher->id], JSON_THROW_ON_ERROR),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.can_apply', true);

        $this->assertTrue(Schedule::query()->where('teacher_id', $teacher->id)->exists());
    }

    public function test_reimport_does_not_duplicate_regular_slots(): void
    {
        $year = $this->seedYearWithGroup('2°', 'A');
        Subject::query()->firstOrCreate(['name' => 'Español']);
        $this->tecnologia();
        $path = $this->writeGruposFixture();

        app(ScheduleImportService::class)->import($year->id, $path, dryRun: false);
        $first = Schedule::query()->count();
        $this->assertGreaterThan(0, $first);

        $summary = app(ScheduleImportService::class)->import($year->id, $path, dryRun: false);

        $this->assertSame($first, Schedule::query()->count());
        $this->assertSame(0, $summary->created);
        $this->assertGreaterThan(0, $summary->skipped);
    }

    public function test_dry_run_reports_group_conflicts(): void
    {
        $year = $this->seedYearWithGroup('2°', 'A');
        Subject::query()->firstOrCreate(['name' => 'Español']);
        Subject::query()->firstOrCreate(['name' => 'Historia']);
        $this->tecnologia();

        $ss = new Spreadsheet;
        $sheet = $ss->getActiveSheet();
        $sheet->setTitle('2A');
        $sheet->fromArray([
            ['Hora', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'],
            ['07:00-08:00', 'Español', 'Español', 'Español', 'Español', 'Español'],
            ['07:30-08:30', 'Historia', 'Historia', 'Historia', 'Historia', 'Historia'],
        ]);
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'grupos-conflicto.xlsx';
        (new Xlsx($ss))->save($path);

        $summary = app(ScheduleImportService::class)->import(
            academicYearId: $year->id,
            gruposPath: $path,
            dryRun: true,
        );

        $this->assertFalse($summary->canApply);
        $this->assertNotEmpty($summary->conflicts);
        $this->assertSame('group', $summary->conflicts[0]['type']);
        $this->assertSame(0, Schedule::query()->count());
    }

    public function test_dry_run_blocks_regular_vs_workshop_same_group(): void
    {
        $year = $this->seedYearWithGroup('2°', 'A');
        Subject::query()->firstOrCreate(['name' => 'Español']);
        $this->tecnologia();
        $this->seedWorkshops($year);
        $this->makeTeacher('Raymundo', 'Cruz Islas');

        $grupos = new Spreadsheet;
        $sheet = $grupos->getActiveSheet();
        $sheet->setTitle('2A');
        $sheet->fromArray([
            ['Hora', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'],
            ['10:00-12:00', 'Español', 'Español', 'Español', 'Español', 'Español'],
        ]);
        $gruposPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'grupos-regular-vs-taller.xlsx';
        (new Xlsx($grupos))->save($gruposPath);

        $summary = app(ScheduleImportService::class)->import(
            academicYearId: $year->id,
            gruposPath: $gruposPath,
            docentesPath: $this->writeDocentesFixture(),
            dryRun: true,
        );

        $groupConflicts = array_values(array_filter(
            $summary->conflicts,
            fn (array $c): bool => ($c['type'] ?? '') === 'group'
        ));

        $this->assertNotEmpty($groupConflicts);
        $this->assertFalse($summary->canApply);
        $this->assertSame(0, Schedule::query()->count());
    }

    public function test_dry_run_allows_multiple_workshops_same_group(): void
    {
        $year = $this->seedYearWithGroup('2°', 'A');
        $this->tecnologia();
        $this->seedWorkshops($year);
        $this->makeTeacher('Raymundo', 'Cruz Islas');
        $this->makeTeacher('Nubia', 'Rivas');

        $grupos = new Spreadsheet;
        $sheet = $grupos->getActiveSheet();
        $sheet->setTitle('2A');
        $sheet->fromArray([
            ['Hora', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'],
            ['10:00-12:00', 'Tecnología', 'Tecnología', 'Tecnología', 'Tecnología', 'Tecnología'],
        ]);
        $gruposPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'grupos-multi-taller.xlsx';
        (new Xlsx($grupos))->save($gruposPath);

        $docentes = new Spreadsheet;
        $docentes->removeSheetByIndex(0);
        $ray = $docentes->createSheet();
        $ray->setTitle('Raymundo Cruz');
        $ray->fromArray([
            ['TALLER DE: Diseño Industrial', '', '', '', '', ''],
            ['Hora', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'],
            ['10:00-12:00', '2 A', '2 A', '2 A', '2 A', '2 A'],
        ]);
        $nubia = $docentes->createSheet();
        $nubia->setTitle('Nubia Rivas');
        $nubia->fromArray([
            ['TALLER DE: Informática', '', '', '', '', ''],
            ['Hora', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'],
            ['10:00-12:00', '2 A', '2 A', '2 A', '2 A', '2 A'],
        ]);
        $docentesPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'docentes-multi-taller.xlsx';
        (new Xlsx($docentes))->save($docentesPath);

        $summary = app(ScheduleImportService::class)->import(
            academicYearId: $year->id,
            gruposPath: $gruposPath,
            docentesPath: $docentesPath,
            dryRun: true,
        );

        $groupConflicts = array_values(array_filter(
            $summary->conflicts,
            fn (array $c): bool => ($c['type'] ?? '') === 'group'
        ));

        $this->assertSame([], $groupConflicts);
        $this->assertGreaterThanOrEqual(2, $summary->planned);
        $this->assertTrue($summary->canApply);
    }

    public function test_parse_letter_block_ignores_aula_suffix(): void
    {
        $reader = app(\App\Services\Schedules\Excel\ScheduleWorkbookReader::class);

        $this->assertSame(
            ['grade' => '1', 'letters' => ['H']],
            $reader->parseLetterBlock('1H Aula de Medios')
        );
        $this->assertSame(
            ['grade' => '1', 'letters' => ['A', 'B', 'C']],
            $reader->parseLetterBlock('1 ABC Aula de Medios')
        );
        $this->assertSame(
            ['grade' => '2', 'letters' => ['H']],
            $reader->parseLetterBlock('2H Taller')
        );
        $this->assertSame(
            ['grade' => '1', 'letters' => ['A']],
            $reader->parseLetterBlock('1° A')
        );
    }

    public function test_mixed_workshop_sheet_maps_informatica_and_diseno(): void
    {
        $year = AcademicYear::factory()->create(['is_active' => true]);
        $grade = GradeLevel::create(['name' => '1°']);
        foreach (['A', 'B', 'C', 'H'] as $letter) {
            ClassGroup::create([
                'academic_year_id' => $year->id,
                'grade_level_id' => $grade->id,
                'name' => $letter,
            ]);
        }
        $this->tecnologia();
        $workshops = $this->seedWorkshops($year);
        $this->makeTeacher('Nubia', 'Rivas');

        $grupos = new Spreadsheet;
        $g = $grupos->getActiveSheet();
        $g->setTitle('1A');
        $g->fromArray([
            ['Hora', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'],
            ['12:30-13:20', 'Ciencias', 'Ciencias', 'Ciencias', 'Ciencias', 'Ciencias'],
        ]);
        Subject::query()->firstOrCreate(['name' => 'Ciencias I (Biología)']);
        // Alias ciencias by grade — SubjectMatcher needs Ciencias I for 1°
        $gruposPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'grupos-nubia.xlsx';
        (new Xlsx($grupos))->save($gruposPath);

        $docentes = new Spreadsheet;
        $docentes->removeSheetByIndex(0);
        $sheet = $docentes->createSheet();
        $sheet->setTitle('Nubia Rivas');
        // Encabezado estilo captura: Informática 1A/B/C + Diseño 1H
        $sheet->fromArray([
            ['INFORMÁTICA', '1° A', '1° B', '1° C', '', ''],
            ['DISEÑO INDUSTRIAL', '1° H', '2° H', '3° H', '', ''],
            ['Hora', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'],
            ['10:50-11:40', '1 ABC Aula de Medios', '1 ABC Aula de Medios', '', '', ''],
            ['12:30-13:20', '1H Taller', '1H Aula de Medios', '1H Taller', '', ''],
        ]);
        $docentesPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'docentes-nubia.xlsx';
        (new Xlsx($docentes))->save($docentesPath);

        $summary = app(ScheduleImportService::class)->import(
            academicYearId: $year->id,
            gruposPath: $gruposPath,
            docentesPath: $docentesPath,
            dryRun: false,
        );

        $this->assertGreaterThan(0, $summary->created);

        $disenoAt1230 = Schedule::query()
            ->where('schedule_type', 'workshop')
            ->where('workshop_id', $workshops['DISENO']->id)
            ->where('day', 'Martes')
            ->where('start_time', '12:30:00')
            ->whereHas('schoolClass.classGroup', fn ($q) => $q->where('name', 'A'))
            ->count();
        $this->assertSame(0, $disenoAt1230, '1H Aula de Medios no debe crear Diseño en 1° A');

        $disenoH = Schedule::query()
            ->where('schedule_type', 'workshop')
            ->where('workshop_id', $workshops['DISENO']->id)
            ->where('day', 'Martes')
            ->where('start_time', '12:30:00')
            ->whereHas('schoolClass.classGroup', fn ($q) => $q->where('name', 'H'))
            ->count();
        $this->assertSame(1, $disenoH);

        $infoA = Schedule::query()
            ->where('schedule_type', 'workshop')
            ->where('workshop_id', $workshops['INFORMATICA']->id)
            ->where('day', 'Martes')
            ->where('start_time', '10:50:00')
            ->whereHas('schoolClass.classGroup', fn ($q) => $q->where('name', 'A'))
            ->count();
        $this->assertSame(1, $infoA);
    }

    public function test_dry_run_allows_teacher_workshop_desdoble_def(): void
    {
        $year = AcademicYear::factory()->create(['is_active' => true]);
        $grade = GradeLevel::create(['name' => '2°']);
        foreach (['D', 'E', 'F'] as $letter) {
            ClassGroup::create([
                'academic_year_id' => $year->id,
                'grade_level_id' => $grade->id,
                'name' => $letter,
            ]);
        }
        $this->tecnologia();
        $this->seedWorkshops($year);
        $this->makeTeacher('Raymundo', 'Cruz Islas');

        $grupos = new Spreadsheet;
        $sheet = $grupos->getActiveSheet();
        $sheet->setTitle('2D');
        $sheet->fromArray([
            ['Hora', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'],
            ['07:00-07:50', 'Tecnología', 'Tecnología', 'Tecnología', 'Tecnología', 'Tecnología'],
        ]);
        $gruposPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'grupos-def.xlsx';
        (new Xlsx($grupos))->save($gruposPath);

        $docentes = new Spreadsheet;
        $doc = $docentes->getActiveSheet();
        $doc->setTitle('Raymundo Cruz');
        $doc->fromArray([
            ['TALLER DE: Diseño Industrial', '', '', '', '', ''],
            ['Hora', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'],
            ['10:00-12:00', '2 DEF', '2 DEF', '2 DEF', '2 DEF', '2 DEF'],
        ]);
        $docentesPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'docentes-def.xlsx';
        (new Xlsx($docentes))->save($docentesPath);

        $summary = app(ScheduleImportService::class)->import(
            academicYearId: $year->id,
            gruposPath: $gruposPath,
            docentesPath: $docentesPath,
            dryRun: true,
        );

        $teacherConflicts = array_values(array_filter(
            $summary->conflicts,
            fn (array $c): bool => ($c['type'] ?? '') === 'teacher'
        ));

        $this->assertSame([], $teacherConflicts);
        $this->assertGreaterThanOrEqual(3, $summary->planned);
        $this->assertTrue($summary->canApply);
    }

    public function test_dry_run_against_listas_excel_26_27(): void
    {
        $root = dirname(base_path());
        $grupos = $root.DIRECTORY_SEPARATOR.'listasExcel'.DIRECTORY_SEPARATOR.'HORARIOS GRUPOS 26 - 27 real.xlsx';
        $docentes = $root.DIRECTORY_SEPARATOR.'listasExcel'.DIRECTORY_SEPARATOR.'HORARIOS DOCENTES 26 - 27 REAL.xlsx';
        if (! is_file($grupos) || ! is_file($docentes)) {
            $this->markTestSkipped('Excel 26-27 no está en listasExcel.');
        }

        @ini_set('memory_limit', '512M');
        $year = AcademicYear::factory()->create(['is_active' => true, 'year_start' => '2026', 'year_end' => '2027']);
        foreach (['1°', '2°', '3°'] as $gradeName) {
            $grade = GradeLevel::create(['name' => $gradeName]);
            foreach (['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'] as $letter) {
                ClassGroup::create([
                    'academic_year_id' => $year->id,
                    'grade_level_id' => $grade->id,
                    'name' => $letter,
                ]);
            }
        }
        (new SubjectSeeder)->run();
        $this->seedWorkshops($year);
        $this->makeTeacher('Joel', 'Pérez');
        $this->makeTeacher('Araceli', 'Villanueva');

        $summary = app(ScheduleImportService::class)->import(
            academicYearId: $year->id,
            gruposPath: $grupos,
            docentesPath: $docentes,
            dryRun: true,
        );

        $this->assertGreaterThan(0, $summary->planned);
        $this->assertSame(0, Schedule::query()->count());
        $this->assertNotContains('ATENCIÓN', $summary->unmatchedTeachers);
        $this->assertNotContains('ATENCION', $summary->unmatchedTeachers);
    }

    private function seedYearWithGroup(string $gradeName, string $letter): AcademicYear
    {
        $year = AcademicYear::factory()->create(['is_active' => true]);
        $grade = GradeLevel::create(['name' => $gradeName]);
        ClassGroup::create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'name' => $letter,
        ]);

        return $year;
    }

    private function tecnologia(): Subject
    {
        return Subject::query()->firstOrCreate(
            ['code' => 'TECNOLOGIA'],
            ['name' => 'Tecnología']
        );
    }

    /**
     * @return array<string, Workshop>
     */
    private function seedWorkshops(AcademicYear $year): array
    {
        $map = [];
        foreach (AdmissionWorkshop::cases() as $case) {
            $workshop = Workshop::query()->updateOrCreate(
                ['code' => $case->code()],
                ['name' => $case->value, 'is_active' => true]
            );
            WorkshopOffering::query()->updateOrCreate(
                ['workshop_id' => $workshop->id, 'academic_year_id' => $year->id],
                ['capacity' => 10, 'is_open_for_intake' => true]
            );
            $map[$case->code()] = $workshop;
        }

        return $map;
    }

    private function makeTeacher(string $first, string $last, string $status = 'active'): Teacher
    {
        $profile = Profile::create([
            'national_id' => strtoupper(fake()->unique()->bothify('????######H?????##')),
            'first_name' => $first,
            'last_name' => $last,
            'gender' => 'O',
        ]);

        return Teacher::create(['profile_id' => $profile->id, 'status' => $status]);
    }

    private function userWithImportPermission(): User
    {
        $user = User::factory()->create();
        Permission::findOrCreate('import schedules', 'web');
        $user->givePermissionTo('import schedules');

        return $user;
    }

    private function uploaded(string $path, string $name): UploadedFile
    {
        return new UploadedFile($path, $name, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function writeGruposFixture(): string
    {
        $ss = new Spreadsheet;
        $sheet = $ss->getActiveSheet();
        $sheet->setTitle('2A');
        $sheet->fromArray([
            ['Hora', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'],
            ['07:00-07:50', 'Español', 'Español', 'Español', 'Español', 'Español'],
            ['10:00-12:00', 'Tecnología', 'Tecnología', 'Tecnología', 'Tecnología', 'Tecnología'],
        ]);
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'grupos-fixture.xlsx';
        (new Xlsx($ss))->save($path);

        return $path;
    }

    private function writeDocentesFixture(): string
    {
        $ss = new Spreadsheet;
        $sheet = $ss->getActiveSheet();
        $sheet->setTitle('Raymundo Cruz');
        $sheet->fromArray([
            ['TALLER DE: Diseño Industrial', '', '', '', '', ''],
            ['Hora', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'],
            ['10:00-12:00', '2 A', '2 A', '2 A', '2 A', '2 A'],
        ]);
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'docentes-fixture.xlsx';
        (new Xlsx($ss))->save($path);

        return $path;
    }

    private function writeAcademicDocentesFixture(): string
    {
        $ss = new Spreadsheet;
        $sheet = $ss->getActiveSheet();
        $sheet->setTitle('Esmeralda');
        $sheet->fromArray([
            ['Hora', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes'],
            ['07:00-07:50', '2 A', '2 A', '2 A', '2 A', '2 A'],
        ]);
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'docentes-academico-fixture.xlsx';
        (new Xlsx($ss))->save($path);

        return $path;
    }
}
