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

    public function test_apply_writes_primary_and_address_and_does_not_create_a_secondary(): void
    {
        [$year, $group] = $this->period('3°');
        $student = $this->makeStudent(self::STUDENT_CURP, 'ALUMNO', 'PRUEBA');
        $this->enroll($student, $year, $group);
        $address = Address::query()->create($this->address('CALLE VIEJA', '1', '68000'));
        $student->profile->update(['address_id' => $address->id]);
        $primary = $this->link($student, self::OLD_TUTOR_CURP, 'TUTOR', 'VIEJO', 'PRUEBA', '5500000001', 'TIA', primary: true);

        $this->path = $this->writeBook([[
            'student' => 'ALUMNO DE PRUEBA',
            'curp' => self::STUDENT_CURP,
            'group' => 'A',
            'street_type' => 'PRIVADA',
            'street' => 'CALLE FICTICIA',
            'interior' => 'INTERIOR PRUEBA',
            'exterior' => 'S/N',
            'settlement_type' => 'FRACCIONAMIENTO',
            'settlement' => 'COLONIA PRUEBA',
            'city' => 'CIUDAD PRUEBA',
            'g_paterno' => 'NUEVO',
            'g_materno' => 'TUTOR',
            'g_name' => 'PRINCIPAL',
            'g_curp' => self::NEW_TUTOR_CURP,
            'kinship' => 'MADRE',
            'phone' => '5500000002',
            's_paterno' => 'LISTA',
            's_materno' => 'PRUEBA',
            's_name' => 'SECUNDARIO',
            's_kinship' => 'PADRE',
            's_phone' => '5500000003',
            'notes' => 'NOTA DE PRUEBA',
        ]]);

        $preview = app(MigrateThirdGradeFromDirectoryService::class)->preview($this->path, $year->id);
        $this->assertCount(1, $preview['plans']);
        $this->assertSame(0, $preview['applied']);
        $this->assertSame('completo', $preview['plans'][0]['completeness']);
        $this->assertSame('no tiene', $preview['secondary_review'][0]['situation']);
        $this->assertStringContainsString('SECUNDARIO', $preview['secondary_review'][0]['excel_secondary']);
        $this->assertStringContainsString('5500000003', $preview['secondary_review'][0]['excel_secondary']);
        $this->assertStringContainsString('NOTA DE PRUEBA', $preview['plans'][0]['note']);
        $this->assertSame('CALLE VIEJA', $address->fresh()->street_name);

        $applied = app(MigrateThirdGradeFromDirectoryService::class)->apply($this->path, $year->id);
        $this->assertSame(1, $applied['applied']);
        $this->assertSame([], $applied['problems']);
        $this->assertSame([], $applied['missing_tutor_curp']);

        $address->refresh();
        $this->assertSame('CALLE FICTICIA', $address->street_name);
        $this->assertSame('PRIVADA', $address->street_type);
        $this->assertSame('S/N', $address->house_number);
        $this->assertSame('INTERIOR PRUEBA', $address->unit_number);
        $this->assertSame('FRACCIONAMIENTO', $address->neighborhood_type);
        $this->assertSame('COLONIA PRUEBA', $address->neighborhood_name);
        $this->assertSame('CIUDAD PRUEBA', $address->city);
        $this->assertSame('68000', $address->postal_code);

        $primary->profile->refresh();
        $this->assertSame('PRINCIPAL', $primary->profile->first_name);
        $this->assertSame('NUEVO', $primary->profile->last_name);
        $this->assertSame('TUTOR', $primary->profile->second_last_name);
        $this->assertSame(self::NEW_TUTOR_CURP, $primary->profile->national_id);
        $this->assertSame('5500000002', $primary->profile->phone_number);
        $this->assertSame($address->id, $primary->profile->address_id);

        $student->refresh()->load('guardians');
        $this->assertCount(1, $student->guardians);
        $this->assertTrue((bool) $student->guardians->firstWhere('id', $primary->id)->pivot->is_primary);
        $this->assertNull($student->guardians->first(fn (Guardian $guardian) => (bool) $guardian->pivot->is_secondary));
    }

    public function test_existing_secondary_is_not_modified_and_is_listed_beside_the_excel_one(): void
    {
        [$year, $group] = $this->period('3°');
        $student = $this->makeStudent(self::STUDENT_CURP, 'ALUMNO', 'PRUEBA');
        $this->enroll($student, $year, $group);
        $this->link($student, self::OLD_TUTOR_CURP, 'TUTOR', 'VIEJO', 'PRUEBA', '5500000001', 'MADRE', primary: true);
        $secondary = $this->link($student, self::SECONDARY_CURP, 'SECUNDARIO', 'BASE', 'PRUEBA', '5500000004', 'TIA', secondary: true);

        $this->path = $this->writeBook([$this->sampleRow(self::STUDENT_CURP, self::NEW_TUTOR_CURP, 'PRINCIPAL', [
            's_paterno' => 'LISTA',
            's_materno' => 'PRUEBA',
            's_name' => 'OTRO',
            's_kinship' => 'PADRE',
            's_phone' => '5500000003',
        ])]);

        $result = app(MigrateThirdGradeFromDirectoryService::class)->apply($this->path, $year->id);

        $this->assertSame('ya tiene', $result['secondary_review'][0]['situation']);
        $this->assertStringContainsString('SECUNDARIO', $result['secondary_review'][0]['db_secondary']);
        $this->assertStringContainsString('OTRO', $result['secondary_review'][0]['excel_secondary']);
        $secondary->profile->refresh();
        $this->assertSame('SECUNDARIO', $secondary->profile->first_name);
        $this->assertSame('5500000004', $secondary->profile->phone_number);
        $this->assertSame(self::SECONDARY_CURP, $secondary->profile->national_id);
    }

    public function test_empty_exterior_stays_out_of_the_interior_and_star_secondary_is_ignored(): void
    {
        [$year, $group] = $this->period('3°');
        $student = $this->makeStudent(self::STUDENT_CURP, 'ALUMNO', 'PRUEBA');
        $this->enroll($student, $year, $group);

        $this->path = $this->writeBook([$this->sampleRow(self::STUDENT_CURP, self::NEW_TUTOR_CURP, 'PRINCIPAL', [
            'street_type' => 'AVENIDA',
            'street' => 'AVENIDA FICTICIA',
            'interior' => 'DEPTO PRUEBA',
            'exterior' => '',
            's_paterno' => '*',
        ])]);

        $result = app(MigrateThirdGradeFromDirectoryService::class)->apply($this->path, $year->id);
        $this->assertSame(1, $result['applied']);
        $this->assertContains('número exterior', $result['plans'][0]['missing']);
        $this->assertSame([], $result['secondary_review']);

        $student->refresh()->load('profile.address', 'guardians');
        $this->assertSame('SN', $student->profile->address->house_number);
        $this->assertSame('DEPTO PRUEBA', $student->profile->address->unit_number);
        $this->assertSame('00000', $student->profile->address->postal_code);
        $this->assertSame('Oaxaca', $student->profile->address->state);
        $this->assertCount(1, $student->guardians);
    }

    public function test_tutor_linked_to_first_or_second_grade_is_left_pending(): void
    {
        [$year, $third] = $this->period('3°');
        $first = $this->groupFor($year, '1°');
        $second = $this->groupFor($year, '2°');

        $firstChild = $this->makeStudent('FFFF120303HOCRXXA6', 'NINO', 'PRUEBA');
        $this->enroll($firstChild, $year, $first);
        $firstTutor = $this->link($firstChild, self::NEW_TUTOR_CURP, 'TUTOR', 'PRIMERO', 'PRUEBA', '5500000002', 'MADRE', primary: true);

        $thirdFromFirst = $this->makeStudent(self::STUDENT_CURP, 'ALUMNO', 'PRUEBA');
        $this->enroll($thirdFromFirst, $year, $third);
        $old = $this->link($thirdFromFirst, self::OLD_TUTOR_CURP, 'TUTOR', 'VIEJO', 'PRUEBA', '5500000001', 'TIA', primary: true);
        $oldAddress = Address::query()->create($this->address('NO TOCAR', '9', '68000'));
        $thirdFromFirst->profile->update(['address_id' => $oldAddress->id]);

        $secondChild = $this->makeStudent('GGGG120404HOCRXXA7', 'NINA', 'PRUEBA');
        $this->enroll($secondChild, $year, $second);
        $secondTutor = $this->link($secondChild, 'HHHH700101HOCRXXA8', 'TUTOR', 'SEGUNDO', 'PRUEBA', '5500000005', 'PADRE', primary: true);

        $thirdFromSecond = $this->makeStudent('EEEE130202HOCRXXA5', 'OTRO', 'PRUEBA');
        $this->enroll($thirdFromSecond, $year, $third);
        $thirdFromSecond->guardians()->attach($secondTutor->id, [
            'relationship' => 'PADRE',
            'is_primary' => true,
            'is_secondary' => false,
            'sort_order' => 0,
        ]);

        $this->path = $this->writeBook([
            $this->sampleRow(self::STUDENT_CURP, self::NEW_TUTOR_CURP, 'TUTOR'),
            $this->sampleRow('EEEE130202HOCRXXA5', 'HHHH700101HOCRXXA8', 'TUTOR'),
        ]);

        $result = app(MigrateThirdGradeFromDirectoryService::class)->apply($this->path, $year->id);

        $this->assertSame(0, $result['applied']);
        $this->assertCount(2, $result['pending_lower']);
        $this->assertSame('TUTOR', $firstTutor->profile->fresh()->first_name);
        $this->assertSame('TUTOR', $old->profile->fresh()->first_name);
        $this->assertSame('NO TOCAR', $oldAddress->fresh()->street_name);
        $this->assertSame('TUTOR', $secondTutor->profile->fresh()->first_name);
    }

    public function test_tutor_without_a_usable_curp_is_not_stored_and_is_listed(): void
    {
        [$year, $group] = $this->period('3°');
        $invalid = $this->makeStudent(self::STUDENT_CURP, 'ALUMNO', 'PRUEBA');
        $this->enroll($invalid, $year, $group);
        $shared = Address::query()->create($this->address('CALLE COMPARTIDA', '10', '68000'));
        $invalid->profile->update(['address_id' => $shared->id]);
        $other = $this->makeStudent('EEEE130202HOCRXXA5', 'OTRO', 'PRUEBA');
        $other->profile->update(['address_id' => $shared->id]);
        $tutor = $this->link($invalid, self::OLD_TUTOR_CURP, 'TUTOR', 'VIEJO', 'PRUEBA', '5500000001', 'MADRE', primary: true);

        $empty = $this->makeStudent('FFFF120303HOCRXXA6', 'SIN', 'TUTOR');
        $this->enroll($empty, $year, $group);

        $this->path = $this->writeBook([
            $this->sampleRow(self::STUDENT_CURP, 'CCCC750505HOCRXX', 'PRINCIPAL', [
                'phone' => '5500000009',
                'street' => 'CALLE NUEVA',
                's_name' => 'SECUNDARIO',
                's_paterno' => 'LISTA',
                's_materno' => 'PRUEBA',
                's_kinship' => 'PADRE',
                's_phone' => '5500000003',
            ]),
            $this->sampleRow('FFFF120303HOCRXXA6', '', 'SIN CURP'),
        ]);

        $result = app(MigrateThirdGradeFromDirectoryService::class)->apply($this->path, $year->id);

        $this->assertSame(0, $result['applied']);
        $this->assertSame([], $result['plans']);
        $this->assertCount(2, $result['missing_tutor_curp']);
        $this->assertSame(0, Guardian::query()->whereHas('profile', fn ($query) => $query->where('national_id', 'like', 'NO_ESPECIFICADO%'))->count());

        $tutor->profile->refresh();
        $this->assertSame(self::OLD_TUTOR_CURP, $tutor->profile->national_id);
        $this->assertSame('TUTOR', $tutor->profile->first_name);
        $this->assertSame('5500000001', $tutor->profile->phone_number);

        $shared->refresh();
        $this->assertSame('CALLE COMPARTIDA', $shared->street_name);
        $invalid->refresh()->load('profile.address');
        $this->assertNotSame($shared->id, $invalid->profile->address_id);
        $this->assertSame('CALLE NUEVA', $invalid->profile->address->street_name);
        $this->assertSame($shared->id, $other->profile->fresh()->address_id);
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
            'sort_order' => $primary ? 0 : 1,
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
