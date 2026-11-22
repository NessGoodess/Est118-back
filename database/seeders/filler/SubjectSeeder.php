<?php

namespace Database\Seeders\filler;

use App\Models\Subject;
use Illuminate\Database\Seeder;

class SubjectSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $subjects = [
            [
                'name' => 'Español',
                'code' => null,
                'description' => null,
                'weekly_hours' => 5,
                'aliases' => ['Español', 'Epañol'],
            ],
            [
                'name' => 'Socioemocional',
                'code' => null,
                'description' => null,
                'weekly_hours' => 1,
                'aliases' => ['Socioemocional', 'Socioemocionales'],
            ],
            [
                'name' => 'Matematicas',
                'code' => null,
                'description' => null,
                'weekly_hours' => 5,
                'aliases' => ['Matemáticas', 'Matematica'],
            ],
            [
                'name' => 'Ciencias I (Biología)',
                'code' => null,
                'description' => null,
                'weekly_hours' => 4,
                'aliases' => ['Ciencias', 'Biología'],
            ],
            [
                'name' => 'Ciencias III (Química)',
                'code' => null,
                'description' => null,
                'weekly_hours' => 4,
                'aliases' => ['Química'],
            ],
            [
                'name' => 'Ciencias II (Física)',
                'code' => null,
                'description' => null,
                'weekly_hours' => 4,
                'aliases' => ['Física'],
            ],
            [
                'name' => 'Historia',
                'code' => null,
                'description' => null,
                'weekly_hours' => 3,
                'aliases' => null,
            ],
            [
                'name' => 'Formación Cívica y Ética',
                'code' => null,
                'description' => null,
                'weekly_hours' => 3,
                'aliases' => ['FORM. CIV. ÉTICA', 'FORM. CIV. Y ÉTICA', 'FCyE'],
            ],
            [
                'name' => 'Geografía',
                'code' => null,
                'description' => null,
                'weekly_hours' => 3,
                'aliases' => ['Geografia'],
            ],
            [
                'name' => 'Inglés',
                'code' => null,
                'description' => null,
                'weekly_hours' => 3,
                'aliases' => ['Ingles'],
            ],
            [
                'name' => 'Artes',
                'code' => null,
                'description' => null,
                'weekly_hours' => 3,
                'aliases' => null,
            ],
            [
                'name' => 'Educación Física',
                'code' => null,
                'description' => null,
                'weekly_hours' => 2,
                'aliases' => ['Educ. Física', 'Ed. Física', 'Edufisica'],
            ],
            [
                'name' => 'Tecnología',
                'code' => 'TECNOLOGIA',
                'description' => 'Slot de aula para desdoble de talleres.',
                'weekly_hours' => null,
                'aliases' => ['Tecnologías'],
            ],
        ];

        foreach ($subjects as $subject) {
            $keys = $subject['code']
                ? ['code' => $subject['code']]
                : ['name' => $subject['name']];
            Subject::query()->updateOrCreate($keys, $subject);
        }
    }
}
