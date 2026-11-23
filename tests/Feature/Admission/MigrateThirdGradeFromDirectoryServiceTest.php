<?php

namespace Tests\Feature\Admission;

use App\Console\Commands\temporal\MigrateThirdGradeFromDirectoryService;
use App\Enums\EnrollmentStatus;
use App\Models\AcademicYear;
use App\Models\Address;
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

    private const OLD_TUTOR_CURP = 'BBBB800101MOCRXXA2';

    private const NEW_TUTOR_CURP = 'CCCC750505HOCRXXA3';

    private const SECONDARY_CURP = 'DDDD900101MOCRXXA4';

    private string $path = '';

    protected function tearDown(): void
    {
        if ($this->path !== '' && is_file($this->path)) {
            unlink($this->path);
        }
        parent::tearDown();
    }

    public function test_primary_and_address_are_compared_without_writing(): void
    {
        [$year, $group] = $this->period('3°');
        $student = $this->makeStudent(self::STUDENT_CURP, 'ALUMNO', 'PRUEBA');
        $this->enroll($student, $year, $group);
        $address = Address::query()->create($this->address('CALLE VIEJA', '1', '68000'));
        $student->profile->update(['address_id' => $address->id]);
        $primary = $this->link($student, self::OLD_TUTOR_CURP, 'TUTOR', 'VIEJO', 'PRUEBA', '5500000001', 'TIA', primary: true);

        $this->path = $this->writeBook([$this->sampleRow(self::STUDENT_CURP, self::NEW_TUTOR_CURP, 'PRINCIPAL', [
            'street' => 'CALLE FICTICIA',
            's_name' => 'SECUNDARIO',
            's_paterno' => 'LISTA',
            's_materno' => 'PRUEBA',
            's_kinship' => 'PADRE',
            's_phone' => '5500000003',
        ])]);

        $preview = app(MigrateThirdGradeFromDirectoryService::class)->preview($this->path, $year->id);

        $this->assertSame(0, $preview['applied']);
        $this->assertSame('no coinciden', $preview['primary_compare'][0]['match']);
        $this->assertContains('CURP', $preview['primary_compare'][0]['diffs']);
        $this->assertSame('no coinciden', $preview['address_compare'][0]['match']);
        $this->assertSame('se agregaría', $preview['secondary_review'][0]['situation']);
        $this->assertSame('CALLE VIEJA', $address->fresh()->street_name);
        $this->assertSame(self::OLD_TUTOR_CURP, $primary->profile->fresh()->national_id);
        $this->assertCount(1, $student->fresh()->guardians);
    }

    public function test_matching_primary_and_address_are_reported_as_coinciden(): void
    {
        [$year, $group] = $this->period('3°');
        $student = $this->makeStudent(self::STUDENT_CURP, 'ALUMNO', 'PRUEBA');
        $this->enroll($student, $year, $group);
        $address = Address::query()->create([
            'street_type' => 'CALLE',
            'street_name' => 'CALLE FICTICIA',
            'house_number' => '100',
            'neighborhood_type' => 'COLONIA',
            'neighborhood_name' => 'COLONIA PRUEBA',
            'postal_code' => '68000',
            'city' => 'CIUDAD PRUEBA',
            'state' => 'Oaxaca',
        ]);
        $student->profile->update(['address_id' => $address->id]);
        $this->link($student, self::NEW_TUTOR_CURP, 'PRINCIPAL', 'NUEVO', 'TUTOR', '5500000002', 'MADRE', primary: true);

        $this->path = $this->writeBook([$this->sampleRow(self::STUDENT_CURP, self::NEW_TUTOR_CURP, 'PRINCIPAL')]);

        $preview = app(MigrateThirdGradeFromDirectoryService::class)->preview($this->path, $year->id);

        $this->assertSame('coinciden', $preview['primary_compare'][0]['match']);
        $this->assertSame([], $preview['primary_compare'][0]['diffs']);
        $this->assertSame('coinciden', $preview['address_compare'][0]['match']);
        $this->assertSame([], $preview['secondary_review']);
    }

    public function test_apply_adds_missing_secondary_and_does_not_touch_existing_one(): void
    {
        [$year, $group] = $this->period('3°');
        $without = $this->makeStudent(self::STUDENT_CURP, 'ALUMNO', 'PRUEBA');
        $this->enroll($without, $year, $group);
        $this->link($without, self::OLD_TUTOR_CURP, 'TUTOR', 'VIEJO', 'PRUEBA', '5500000001', 'MADRE', primary: true);

        $with = $this->makeStudent('EEEE130202HOCRXXA5', 'OTRO', 'PRUEBA');
        $this->enroll($with, $year, $group);
        $this->link($with, self::NEW_TUTOR_CURP, 'PRINCIPAL', 'NUEVO', 'TUTOR', '5500000002', 'MADRE', primary: true);
        $secondary = $this->link($with, self::SECONDARY_CURP, 'SECUNDARIO', 'BASE', 'PRUEBA', '5500000004', 'TIA', secondary: true);
        $other = $this->link($with, 'IIII700101HOCRXXA9', 'OTRO', 'TUTOR', 'EXTRA', '5500000008', 'TIO');

        $this->path = $this->writeBook([
            $this->sampleRow(self::STUDENT_CURP, self::OLD_TUTOR_CURP, 'TUTOR', [
                'g_paterno' => 'VIEJO',
                'g_materno' => 'PRUEBA',
                'phone' => '5500000001',
                's_name' => 'NUEVO',
                's_paterno' => 'SEC',
                's_materno' => 'PRUEBA',
                's_kinship' => 'PADRE',
                's_phone' => '5500000003',
            ]),
            $this->sampleRow('EEEE130202HOCRXXA5', self::NEW_TUTOR_CURP, 'PRINCIPAL', [
                's_name' => 'OTRO',
                's_paterno' => 'LISTA',
                's_materno' => 'PRUEBA',
                's_kinship' => 'PADRE',
                's_phone' => '5500000003',
            ]),
        ]);

        $result = app(MigrateThirdGradeFromDirectoryService::class)->apply($this->path, $year->id);

        $this->assertSame(1, $result['applied']);
        $situations = array_column($result['secondary_review'], 'situation');
        $this->assertContains('agregado', $situations);
        $this->assertContains('ya tiene', $situations);

        $without->refresh()->load('guardians.profile');
        $added = $without->guardians->first(fn (Guardian $guardian) => (bool) $guardian->pivot->is_secondary);
        $this->assertNotNull($added);
        $this->assertSame('NUEVO', $added->profile->first_name);
        $this->assertSame('5500000003', $added->profile->phone_number);
        $this->assertStringStartsWith('NO_ESPECIFICADO', $added->profile->national_id);

        $secondary->profile->refresh();
        $this->assertSame('SECUNDARIO', $secondary->profile->first_name);
        $this->assertSame('5500000004', $secondary->profile->phone_number);

        $withReview = collect($result['secondary_review'])->firstWhere('student', 'OTRO PRUEBA');
        $this->assertStringContainsString('OTRO TUTOR EXTRA', $withReview['other_tutors']);
        $this->assertSame('OTRO', $other->profile->fresh()->first_name);
    }

    public function test_tutor_linked_to_first_or_second_grade_is_only_listed(): void
    {
        [$year, $third] = $this->period('3°');
        $first = $this->groupFor($year, '1°');

        $firstChild = $this->makeStudent('FFFF120303HOCRXXA6', 'NINO', 'PRUEBA');
        $this->enroll($firstChild, $year, $first);
        $firstTutor = $this->link($firstChild, self::NEW_TUTOR_CURP, 'TUTOR', 'PRIMERO', 'PRUEBA', '5500000002', 'MADRE', primary: true);

        $thirdFromFirst = $this->makeStudent(self::STUDENT_CURP, 'ALUMNO', 'PRUEBA');
        $this->enroll($thirdFromFirst, $year, $third);
        $old = $this->link($thirdFromFirst, self::OLD_TUTOR_CURP, 'TUTOR', 'VIEJO', 'PRUEBA', '5500000001', 'TIA', primary: true);
        $oldAddress = Address::query()->create($this->address('NO TOCAR', '9', '68000'));
        $thirdFromFirst->profile->update(['address_id' => $oldAddress->id]);

        $this->path = $this->writeBook([$this->sampleRow(self::STUDENT_CURP, self::NEW_TUTOR_CURP, 'TUTOR')]);

        $result = app(MigrateThirdGradeFromDirectoryService::class)->apply($this->path, $year->id);

        $this->assertSame(0, $result['applied']);
        $this->assertCount(1, $result['pending_lower']);
        $this->assertSame('TUTOR', $firstTutor->profile->fresh()->first_name);
        $this->assertSame('TUTOR', $old->profile->fresh()->first_name);
        $this->assertSame('NO TOCAR', $oldAddress->fresh()->street_name);
        $this->assertNotEmpty($result['primary_compare']);
        $this->assertNotEmpty($result['address_compare']);
    }

    public function test_primary_without_curp_is_compared_to_current_db_primary_and_address_is_not_written(): void
    {
        [$year, $group] = $this->period('3°');
        $student = $this->makeStudent(self::STUDENT_CURP, 'ALUMNO', 'PRUEBA');
        $this->enroll($student, $year, $group);
        $address = Address::query()->create($this->address('CALLE COMPARTIDA', '10', '68000'));
        $student->profile->update(['address_id' => $address->id]);
        $tutor = $this->link($student, self::OLD_TUTOR_CURP, 'PRINCIPAL', 'NUEVO', 'TUTOR', '5500000002', 'MADRE', primary: true);

        $empty = $this->makeStudent('FFFF120303HOCRXXA6', 'SIN', 'TUTOR');
        $this->enroll($empty, $year, $group);

        $this->path = $this->writeBook([
            $this->sampleRow(self::STUDENT_CURP, 'CCCC750505HOCRXX', 'PRINCIPAL', [
                'street' => 'CALLE NUEVA',
            ]),
            $this->sampleRow('FFFF120303HOCRXXA6', '', 'SIN CURP'),
        ]);

        $result = app(MigrateThirdGradeFromDirectoryService::class)->apply($this->path, $year->id);

        $this->assertSame(0, $result['applied']);
        $this->assertCount(2, $result['missing_tutor_curp']);
        $matched = collect($result['missing_tutor_curp'])->firstWhere('student', 'ALUMNO PRUEBA');
        $this->assertSame('coinciden (sin CURP en Excel)', $matched['match']);
        $this->assertSame('CALLE COMPARTIDA', $address->fresh()->street_name);
        $this->assertSame(self::OLD_TUTOR_CURP, $tutor->profile->fresh()->national_id);
        $this->assertSame(0, $empty->fresh()->guardians()->count());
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
     * @return array<string, string>
     */
    private function address(string $street, string $number, string $postal): array
    {
        return [
            'street_type' => 'CALLE',
            'street_name' => $street,
            'house_number' => $number,
            'neighborhood_type' => 'COLONIA',
            'neighborhood_name' => 'COLONIA PRUEBA',
            'postal_code' => $postal,
            'city' => 'CIUDAD PRUEBA',
            'state' => 'Oaxaca',
        ];
    }

    /**
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    private function sampleRow(string $studentCurp, string $tutorCurp, string $tutorName, array $overrides = []): array
    {
        return array_merge([
            'student' => 'ALUMNO DE PRUEBA',
            'curp' => $studentCurp,
            'group' => 'A',
            'street_type' => 'CALLE',
            'street' => 'CALLE FICTICIA',
            'interior' => '',
            'exterior' => '100',
            'settlement_type' => 'COLONIA',
            'settlement' => 'COLONIA PRUEBA',
            'city' => 'CIUDAD PRUEBA',
            'g_paterno' => 'NUEVO',
            'g_materno' => 'TUTOR',
            'g_name' => $tutorName,
            'g_curp' => $tutorCurp,
            'kinship' => 'MADRE',
            'phone' => '5500000002',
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
                'K' => $row['street_type'],
                'L' => $row['street'],
                'M' => $row['interior'],
                'N' => $row['exterior'],
                'O' => $row['settlement_type'],
                'P' => $row['settlement'],
                'Q' => $row['city'],
                'R' => $row['g_paterno'],
                'S' => $row['g_materno'],
                'T' => $row['g_name'],
                'U' => $row['g_curp'],
                'V' => $row['kinship'],
                'W' => $row['phone'],
                'X' => $row['s_paterno'],
                'Y' => $row['s_materno'],
                'Z' => $row['s_name'],
                'AA' => $row['s_kinship'],
                'AB' => $row['s_phone'],
                'AC' => $row['notes'] ?? '',
            ] as $column => $value) {
                $active->setCellValueExplicit($column.$r, $value, DataType::TYPE_STRING);
            }
        }

        (new Xlsx($sheet))->save($path);

        return $path;
    }
}
