<?php

namespace App\Http\Resources;

use App\Enums\PersonPhotoKind;
use App\Models\Guardian;
use App\Models\Student;
use App\Services\People\PersonPhotoPathService;
use App\Services\StudentPhotoPathService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Full expediente payload for GET/PATCH /students/{id}. */
class StudentDetailResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var \App\Models\Student $student */
        $student = $this->resource;
        $profile = $student->profile;
        $photos = app(StudentPhotoPathService::class);
        $currentEnrollment = $student->enrollments->where('status', 'active')->first();
        $address = $profile?->relationLoaded('address') ? $profile->address : null;
        $yearId = $currentEnrollment?->academic_year_id;
        $academicYear = $currentEnrollment?->classGroup?->academicYear;
        $workshopEnrollment = $yearId
            ? $student->workshopEnrollmentForYear((int) $yearId)
            : null;
        $assignedWorkshop = $workshopEnrollment?->status?->value === 'assigned'
            ? $workshopEnrollment
            : null;

        return [
            'student_info' => [
                'id' => $student->id,
                'credential_id' => $student->credential_id,
                'full_name' => $profile?->fullName() ?? '',
                'first_name' => $profile?->first_name,
                'last_name' => $profile?->last_name,
                'second_last_name' => $profile?->second_last_name,
                /** @compat legacy campo name */
                'name' => $profile?->fullName() ?? '',
                'national_id' => $profile?->national_id,
                'birth_date' => $profile?->birth_date,
                'gender' => $profile?->gender,
                'phone' => $profile?->phone_number,
                'phone_secondary' => $profile?->phone_second_number,
                'email' => $profile?->email,
                'profile_picture_filename' => $profile?->profile_picture,
                'profile_updated_at' => $profile?->updated_at,
            ],
            /** current | stale | missing | unknown */
            'photo_status' => $photos->freshnessForStudent($student, $academicYear),
            'photos' => $this->canSeeStudentPhotos($request) ? [
                'thumbnail_url' => $photos->signedUrl($student, 'thumb'),
                'profile_url' => $photos->signedUrl($student, 'profile'),
                'original_url' => $photos->signedUrl($student, 'original'),
            ] : null,
            'address_detail' => $address ? [
                'street_type' => $address->street_type,
                'street_name' => $address->street_name,
                'house_number' => $address->house_number,
                'unit_number' => $address->unit_number,
                'apartament_number' => $address->unit_number,
                'neighborhood_type' => $address->neighborhood_type,
                'neighborhood_name' => $address->neighborhood_name,
                'postal_code' => $address->postal_code,
                'city' => $address->city,
                'state' => $address->state,
            ] : null,
            'current_enrollment' => $currentEnrollment ? [
                'enrollment_id' => $currentEnrollment->id,
                'class_group_id' => $currentEnrollment->class_group_id,
                'academic_year_id' => optional($currentEnrollment->classGroup)->academic_year_id,
                'grade_level' => optional($currentEnrollment->classGroup?->gradeLevel)->name,
                'class_group' => optional($currentEnrollment->classGroup)->name,
                'academic_year' => optional($currentEnrollment->classGroup?->academicYear)->description,
                'recorded_at' => $currentEnrollment->created_at,
                'updated_at' => $currentEnrollment->updated_at,
                'is_new_admission' => $currentEnrollment->is_new_admission,
                'is_approved' => $currentEnrollment->is_approved,
                'promotion_result' => $currentEnrollment->promotion_result instanceof \BackedEnum
                    ? $currentEnrollment->promotion_result->value
                    : $currentEnrollment->promotion_result,
            ] : null,
            'current_workshop' => $assignedWorkshop ? [
                'workshop_id' => $assignedWorkshop->workshop_id,
                'name' => $assignedWorkshop->workshop?->name,
                'code' => $assignedWorkshop->workshop?->code,
                'source' => $assignedWorkshop->source instanceof \BackedEnum
                    ? $assignedWorkshop->source->value
                    : $assignedWorkshop->source,
                'status' => $assignedWorkshop->status instanceof \BackedEnum
                    ? $assignedWorkshop->status->value
                    : $assignedWorkshop->status,
                'notes' => $assignedWorkshop->notes,
            ] : ($workshopEnrollment ? [
                'workshop_id' => $workshopEnrollment->workshop_id,
                'name' => $workshopEnrollment->workshop?->name,
                'code' => $workshopEnrollment->workshop?->code,
                'source' => $workshopEnrollment->source instanceof \BackedEnum
                    ? $workshopEnrollment->source->value
                    : $workshopEnrollment->source,
                'status' => $workshopEnrollment->status instanceof \BackedEnum
                    ? $workshopEnrollment->status->value
                    : $workshopEnrollment->status,
                'notes' => $workshopEnrollment->notes,
            ] : null),
            'subjects' => $currentEnrollment
                ? $currentEnrollment->classGroup->schoolClasses
                    ->map(fn ($class) => $class->subject?->name)
                    ->filter()
                    ->unique()
                    ->values()
                : [],
            'all_enrollments' => $student->enrollments->sortByDesc('id')->values()->map(function ($enrollment) {
                return [
                    'id' => $enrollment->id,
                    'status' => $enrollment->status instanceof \BackedEnum
                        ? $enrollment->status->value
                        : (string) $enrollment->status,
                    'grade_level' => optional(optional($enrollment->classGroup)->gradeLevel)->name,
                    'class_group' => optional($enrollment->classGroup)->name,
                    'academic_year' => optional(optional($enrollment->classGroup)->academicYear)->description,
                    'is_new_admission' => $enrollment->is_new_admission,
                    'is_approved' => $enrollment->is_approved,
                    'promotion_result' => $enrollment->promotion_result instanceof \BackedEnum
                        ? $enrollment->promotion_result->value
                        : $enrollment->promotion_result,
                    'created_at' => $enrollment->created_at,
                    'updated_at' => $enrollment->updated_at,
                ];
            }),
            'guardians' => $student->guardians->map(
                fn ($guardian) => $this->guardianPayload(
                    $guardian,
                    $profile?->address_id ? (int) $profile->address_id : null
                )
            ),
            'siblings' => $student->relationLoaded('siblings')
                ? $student->siblings->map(function (Student $sibling) {
                    $enrollment = $sibling->relationLoaded('currentEnrollment')
                        ? $sibling->currentEnrollment
                        : null;

                    return [
                        'id' => $sibling->id,
                        'name' => $sibling->profile?->fullName() ?? '',
                        'curp' => strtoupper(trim((string) ($sibling->profile?->national_id ?? ''))),
                        'grade' => (string) ($enrollment?->classGroup?->gradeLevel?->name ?? ''),
                        'group' => (string) ($enrollment?->classGroup?->name ?? ''),
                    ];
                })->values()
                : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function guardianPayload(Guardian $guardian, ?int $studentAddressId = null): array
    {
        $profile = $guardian->profile;
        $birth = $profile?->birth_date ? Carbon::parse($profile->birth_date) : null;
        $address = $profile?->relationLoaded('address') ? $profile->address : null;
        $guardianAddressId = $profile?->address_id ? (int) $profile->address_id : null;

        return [
            'id' => $guardian->id,
            'name' => $profile?->fullName() ?? '',
            'first_name' => $profile?->first_name,
            'last_name' => $profile?->last_name,
            'second_last_name' => $profile?->second_last_name,
            'national_id' => $profile?->national_id,
            'relationship' => $guardian->pivot->relationship,
            'is_primary' => (bool) ($guardian->pivot->is_primary ?? false),
            'is_secondary' => (bool) ($guardian->pivot->is_secondary ?? false),
            'sort_order' => (int) ($guardian->pivot->sort_order ?? 0),
            'email' => $profile?->email,
            'phone' => $profile?->phone_number,
            'birth_date' => $birth?->toDateString(),
            'birth_year' => $birth?->year,
            'gender' => $profile?->gender,
            'age' => $birth?->age,
            'address_id' => $guardianAddressId,
            'shares_student_address' => $studentAddressId !== null
                && $guardianAddressId !== null
                && $guardianAddressId === $studentAddressId,
            'address_detail' => $address ? [
                'street_type' => $address->street_type,
                'street_name' => $address->street_name,
                'house_number' => $address->house_number,
                'unit_number' => $address->unit_number,
                'apartament_number' => $address->unit_number,
                'neighborhood_type' => $address->neighborhood_type,
                'neighborhood_name' => $address->neighborhood_name,
                'postal_code' => $address->postal_code,
                'city' => $address->city,
                'state' => $address->state,
            ] : null,
            'photos' => app(PersonPhotoPathService::class)->currentUrls(PersonPhotoKind::Guardians, $guardian->id),
        ];
    }

    private function canSeeStudentPhotos(Request $request): bool
    {
        $user = $request->user();

        return $user
            && ($user->can('view student photos') || $user->can('manage student photos'));
    }
}
