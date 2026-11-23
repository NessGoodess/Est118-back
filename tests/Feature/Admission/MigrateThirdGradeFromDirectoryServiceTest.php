<?php

namespace Tests\Feature\Admission;

use App\Console\Commands\temporal\MigrateThirdGradeFromDirectoryService;
use App\Enums\EnrollmentStatus;
use App\Models\AcademicYear;
use App\Models\ClassGroup;
use App\Models\Enrollment;
use App\Models\GradeLevel;
use App\Models\Guardian;
use App\Models\Profile;
use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class MigrateThirdGradeFromDirectoryServiceTest extends TestCase
{
    use RefreshDatabase;

    private const STUDENT_CURP = 'AAAA120101HOCRXXA1';

    private const PRIMARY_CURP = 'BBBB800101MOCRXXA2';

    private const OTHER_STUDENT_CURP = 'EEEE130202HOCRXXA5';

    private const SECONDARY_CURP = 'DDDD900101MOCRXXA4';

    private string $path = '';

    protected function tearDown(): void
    {
        if ($this->path !== '' && is_file($this->path)) {
            unlink($this->path);
        }
        parent::tearDown();
    }

    public function test_preview_adds_missing_secondary_without_touching_primary(): void
    {
        [$year, $group] = $this->period('3°');
        $student = $this->makeStudent(self::STUDENT_CURP, 'ALUMNO', 'PRUEBA');
        $this->enroll($student, $year, $group);
        $primary = $this->link($student, self::PRIMARY_CURP, 'TUTOR', 'VIEJO', 'PRUEBA', '5500000001', 'MADRE', primary: true);

        $this->path = $this->writeBook([$this->sampleRow(self::STUDENT_CURP, [
            's_name' => 'NUEVO',
            's_paterno' => 'SEC',
            's_materno' => 'PRUEBA',
            's_kinship' => 'PADRE',
            's_phone' => '5500000003',
        ])]);

        $preview = app(MigrateThirdGradeFromDirectoryService::class)->preview($this->path, $year->id);

        $this->assertSame(0, $preview['applied']);
        $this->assertCount(1, $preview['secondary_would_add']);
        $this->assertSame('se agregaría', $preview['secondary_would_add'][0]['situation']);
        $this->assertSame(self::PRIMARY_CURP, $primary->profile->fresh()->national_id);
        $this->assertCount(1, $student->fresh()->guardians);
    }

    public function test_apply_adds_missing_secondary_and_leaves_existing_untouched(): void
    {
        [$year, $group] = $this->period('3°');
        $without = $this->makeStudent(self::STUDENT_CURP, 'ALUMNO', 'PRUEBA');
        $this->enroll($without, $year, $group);
        $this->link($without, self::PRIMARY_CURP, 'TUTOR', 'VIEJO', 'PRUEBA', '5500000001', 'MADRE', primary: true);

        $with = $this->makeStudent(self::OTHER_STUDENT_CURP, 'OTRO', 'PRUEBA');
        $this->enroll($with, $year, $group);
        $this->link($with, 'CCCC750505HOCRXXA3', 'PRINCIPAL', 'NUEVO', 'TUTOR', '5500000002', 'MADRE', primary: true);
        $secondary = $this->link($with, self::SECONDARY_CURP, 'SECUNDARIO', 'BASE', 'PRUEBA', '5500000004', 'TIA', secondary: true);

        $this->path = $this->writeBook([
            $this->sampleRow(self::STUDENT_CURP, [
                's_name' => 'NUEVO',
                's_paterno' => 'SEC',
                's_materno' => 'PRUEBA',
                's_kinship' => 'PADRE',
                's_phone' => '5500000003',
            ]),
            $this->sampleRow(self::OTHER_STUDENT_CURP, [
                's_name' => 'OTRO',
                's_paterno' => 'LISTA',
                's_materno' => 'PRUEBA',
                's_kinship' => 'PADRE',
                's_phone' => '5500000099',
            ]),
        ]);

        $result = app(MigrateThirdGradeFromDirectoryService::class)->apply($this->path, $year->id);

        $this->assertSame(1, $result['applied']);
        $this->assertCount(1, $result['secondary_would_add']);
        $this->assertSame('agregado', $result['secondary_would_add'][0]['situation']);
        $this->assertCount(1, $result['secondary_already_has']);
        $this->assertSame('ya tiene (Excel difiere)', $result['secondary_already_has'][0]['situation']);

        $without->refresh()->load('guardians.profile');
        $added = $without->guardians->first(fn (Guardian $guardian) => (bool) $guardian->pivot->is_secondary);
        $this->assertNotNull($added);
        $this->assertSame('NUEVO', $added->profile->first_name);
        $this->assertSame('5500000003', $added->profile->phone_number);
        $this->assertStringStartsWith('NO_ESPECIFICADO', $added->profile->national_id);

        $secondary->profile->refresh();
        $this->assertSame('SECUNDARIO', $secondary->profile->first_name);
        $this->assertSame('5500000004', $secondary->profile->phone_number);
    }

    public function test_blocks_when_secondary_matches_tutor_of_another_student(): void
    {
        [$year, $group] = $this->period('3°');
        $student = $this->makeStudent(self::STUDENT_CURP, 'ALUMNO', 'PRUEBA');
        $this->enroll($student, $year, $group);
        $this->link($student, self::PRIMARY_CURP, 'TUTOR', 'VIEJO', 'PRUEBA', '5500000001', 'MADRE', primary: true);

        $other = $this->makeStudent(self::OTHER_STUDENT_CURP, 'OTRO', 'PRUEBA');
        $this->enroll($other, $year, $group);
        $this->link($other, 'CCCC750505HOCRXXA3', 'SHARED', 'NAME', 'PRUEBA', '5500000077', 'PADRE', primary: true);

        $this->path = $this->writeBook([$this->sampleRow(self::STUDENT_CURP, [
            's_name' => 'SHARED',
            's_paterno' => 'NAME',
            's_materno' => 'PRUEBA',
            's_kinship' => 'TIO',
            's_phone' => '5500000077',
        ])]);

        $result = app(MigrateThirdGradeFromDirectoryService::class)->apply($this->path, $year->id);

        $this->assertSame(0, $result['applied']);
        $this->assertCount(1, $result['secondary_blocked_match']);
        $this->assertSame('bloqueado por match', $result['secondary_blocked_match'][0]['situation']);
        $this->assertCount(1, $student->fresh()->guardians);
    }

    public function test_name_only_with_homonym_is_ambiguous(): void
    {
        [$year, $group] = $this->period('3°');
        $student = $this->makeStudent(self::STUDENT_CURP, 'ALUMNO', 'PRUEBA');
        $this->enroll($student, $year, $group);
        $this->link($student, self::PRIMARY_CURP, 'TUTOR', 'VIEJO', 'PRUEBA', '5500000001', 'MADRE', primary: true);

        $other = $this->makeStudent(self::OTHER_STUDENT_CURP, 'OTRO', 'PRUEBA');
        $this->enroll($other, $year, $group);
        $this->link($other, 'CCCC750505HOCRXXA3', 'SOLO', 'NOMBRE', 'PRUEBA', '5500000088', 'PADRE', primary: true);

        $this->path = $this->writeBook([$this->sampleRow(self::STUDENT_CURP, [
            's_name' => 'SOLO',
            's_paterno' => 'NOMBRE',
            's_materno' => 'PRUEBA',
            's_kinship' => 'TIO',
            's_phone' => '',
        ])]);

        $result = app(MigrateThirdGradeFromDirectoryService::class)->preview($this->path, $year->id);

        $this->assertCount(1, $result['secondary_ambiguous']);
        $this->assertSame('ambiguo', $result['secondary_ambiguous'][0]['situation']);
    }

    public function test_excel_without_secondary_is_listed(): void
    {
        [$year, $group] = $this->period('3°');
        $student = $this->makeStudent(self::STUDENT_CURP, 'ALUMNO', 'PRUEBA');
        $this->enroll($student, $year, $group);
        $this->link($student, self::PRIMARY_CURP, 'TUTOR', 'VIEJO', 'PRUEBA', '5500000001', 'MADRE', primary: true);

        $this->path = $this->writeBook([$this->sampleRow(self::STUDENT_CURP)]);

        $result = app(MigrateThirdGradeFromDirectoryService::class)->preview($this->path, $year->id);

        $this->assertCount(1, $result['secondary_excel_missing']);
        $this->assertSame('Excel sin secundario', $result['secondary_excel_missing'][0]['situation']);
    }

    /**
     * @return array{0: AcademicYear, 1: ClassGroup}
     */
    private function period(string $gradeName): array
    {
        $year = AcademicYear::factory()->create([
            'is_active' => true,
            'year_start' => '2026',
            'year_end' => '2027',
        ]);

        return [$year, $this->groupFor($year, $gradeName)];
    }

    private function groupFor(AcademicYear $year, string $gradeName): ClassGroup
    {
        $grade = GradeLevel::query()->firstOrCreate(['name' => $gradeName]);

        return ClassGroup::query()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'name' => 'A',
        ]);
    }

    private function makeStudent(string $curp, string $first, string $last): Student
    {
        $profile = Profile::query()->create([
            'national_id' => $curp,
            'first_name' => $first,
            'last_name' => $last,
            'gender' => 'M',
        ]);

        return Student::query()->create(['profile_id' => $profile->id]);
    }

    private function enroll(Student $student, AcademicYear $year, ClassGroup $group): void
    {
        Enrollment::query()->create([
            'student_id' => $student->id,
            'class_group_id' => $group->id,
            'academic_year_id' => $year->id,
            'status' => EnrollmentStatus::Active,
            'is_new_admission' => false,
        ]);
    }

    private function link(
        Student $student,
        string $curp,
        string $first,
        string $paterno,
        string $materno,
        string $phone,
        string $kinship,
        bool $primary = false,
        bool $secondary = false,
    ): Guardian {
        $profile = Profile::query()->create([
            'national_id' => $curp,
            'first_name' => $first,
            'last_name' => $paterno,
            'second_last_name' => $materno,
            'gender' => 'F',
            'phone_number' => $phone,
        ]);
        $guardian = Guardian::query()->create(['profile_id' => $profile->id, 'Kinship' => $kinship]);
        $student->guardians()->attach($guardian->id, [
            'relationship' => $kinship,
            'is_primary' => $primary,
            'is_secondary' => $secondary,
            'sort_order' => $primary ? 0 : ($secondary ? 1 : 2),
        ]);

        return $guardian;
    }

    /**
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private function sampleRow(string $studentCurp, array $overrides = []): array
    {
        return array_merge([
            'student' => 'ALUMNO DE PRUEBA',
            'curp' => $studentCurp,
            'group' => 'A',
            's_paterno' => '',
            's_materno' => '',
            's_name' => '',
            's_kinship' => '',
            's_phone' => '',
        ], $overrides);
    }

    /**
     * @param  list<array<string, string>>  $rows
     */
    private function writeBook(array $rows): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'migrate-third-'.uniqid().'.xlsx';
        $sheet = new Spreadsheet();
        $active = $sheet->getActiveSheet();
        $active->setTitle('DATOS GENERALES');
        foreach ([
            'D3' => 'DATOS DEL ALUMNO',
            'K3' => 'DIRECCIÓN',
            'R3' => 'DATOS DEL PADRE, MADRE O TUTOR',
            'X3' => 'DATOS DEL TUTOR SECUNDARIO',
            'AC3' => 'OBSERVACIONES',
            'D4' => 'NOMBRE COMPLETO',
            'E4' => 'CURP DEL ASPIRANTE',
            'F4' => 'GRUPO',
            'K4' => 'VIALIDAD',
            'L4' => 'NOMBRE DE LA VIALIDAD',
            'M4' => 'NÚMERO INTERIOR',
            'N4' => 'NÚMERO EXTERIOR',
            'O4' => 'ASENTAMIENTO',
            'P4' => 'NOMBRE DEL ASENTAMIENTO',
            'Q4' => 'MUNICIPIO',
            'R4' => 'APELLIDO PATERNO',
            'S4' => 'APELLIDO MATERNO',
            'T4' => 'NOMBRE',
            'U4' => 'CURP',
            'V4' => 'PARENTESCO',
            'W4' => 'NUMERO DE CONTACTO',
            'X4' => 'APELLIDO PATERNO',
            'Y4' => 'APELLIDO MATERNO',
            'Z4' => 'NOMBRE',
            'AA4' => 'PARENTESCO',
            'AB4' => 'TELEFONO',
        ] as $cell => $text) {
            $active->setCellValue($cell, $text);
        }

        foreach ($rows as $index => $row) {
            $r = $index + 5;
            foreach ([
                'D' => $row['student'],
                'E' => $row['curp'],
                'F' => $row['group'],
                'K' => 'CALLE',
                'L' => 'CALLE FICTICIA',
                'N' => '100',
                'O' => 'COLONIA',
                'P' => 'COLONIA PRUEBA',
                'Q' => 'CIUDAD PRUEBA',
                'R' => 'NUEVO',
                'S' => 'TUTOR',
                'T' => 'PRINCIPAL',
                'U' => self::PRIMARY_CURP,
                'V' => 'MADRE',
                'W' => '5500000002',
                'X' => $row['s_paterno'],
                'Y' => $row['s_materno'],
                'Z' => $row['s_name'],
                'AA' => $row['s_kinship'],
                'AB' => $row['s_phone'],
            ] as $column => $value) {
                $active->setCellValueExplicit($column.$r, $value, DataType::TYPE_STRING);
            }
        }

        (new Xlsx($sheet))->save($path);

        return $path;
    }
}
