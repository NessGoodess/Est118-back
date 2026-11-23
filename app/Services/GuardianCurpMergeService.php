<?php

namespace App\Services;

use App\Exceptions\GuardianCurpConflictException;
use App\Exceptions\GuardianMultiStudentConfirmationException;
use App\Models\Guardian;
use App\Models\Profile;
use App\Models\Student;
use App\Services\People\GuardianLinkageReportService;
use App\Services\People\PersonAddressService;
use App\Services\People\StudentGuardianPrimaryService;
use App\Support\Curp;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class GuardianCurpMergeService
{
    /**
     * @param  array{first_name: string, last_name: string, second_last_name?: string|null, national_id?: string|null, relationship?: string|null, email?: string|null, phone?: string|null}  $data
     */
    public function updateGuardianOrConflict(Student $student, Guardian $guardian, array $data): Student
    {
        $linked = $student->guardians()->whereKey($guardian->id)->exists();
        if (! $linked) {
            throw new RuntimeException('El tutor no está asociado a este alumno.');
        }

        $guardian->loadMissing('profile');
        $profile = $guardian->profile;
        if (! $profile) {
            throw new RuntimeException('El tutor no tiene perfil asociado.');
        }

        $curp = Curp::normalize($data['national_id'] ?? null);
        $derived = $curp === '' ? null : Curp::derive($curp);
        if ($curp !== '' && $derived === null) {
            throw new RuntimeException('La CURP del tutor no es válida.');
        }

        if ($curp !== '') {
            $other = Profile::query()
                ->where('national_id', $curp)
                ->where('id', '!=', $profile->id)
                ->with(['guardian.students.profile', 'teacher', 'staff', 'student'])
                ->first();

            if ($other) {
                $this->assertLinkableOrConflict($other, $this->canonicalGuardianPayload($profile));
            }
        }

        $second = array_key_exists('second_last_name', $data)
            ? trim((string) ($data['second_last_name'] ?? ''))
            : (string) ($profile->second_last_name ?? '');

        $profile->fill([
            'first_name' => trim($data['first_name']),
            'last_name' => trim($data['last_name']),
            'second_last_name' => $second !== '' ? $second : null,
            'email' => $data['email'] ?? null,
            'phone_number' => $data['phone'] ?? null,
            'national_id' => $curp === '' ? null : $curp,
            'birth_date' => $derived['birth_date'] ?? null,
            'gender' => $derived['gender'] ?? null,
        ]);
        $profile->save();

        $relationship = trim((string) ($data['relationship'] ?? ''));
        $pivot = [
            'relationship' => $relationship === '' ? null : $relationship,
        ];
        if (array_key_exists('sort_order', $data)) {
            $pivot['sort_order'] = (int) $data['sort_order'];
        }
        if (array_key_exists('is_primary', $data) || array_key_exists('is_secondary', $data)) {
            $wasPrimary = (bool) ($student->guardians()->whereKey($guardian->id)->first()?->pivot?->is_primary ?? false);
            $isPrimary = array_key_exists('is_primary', $data)
                ? (bool) $data['is_primary']
                : $wasPrimary;
            $isSecondary = array_key_exists('is_secondary', $data)
                ? (bool) $data['is_secondary']
                : (bool) ($student->guardians()->whereKey($guardian->id)->first()?->pivot?->is_secondary ?? false);

            // Primary wins if both are requested; roles are mutually exclusive.
            if ($isPrimary) {
                $isSecondary = false;
            }

            // Marking secondary clears primary — same as an explicit demotion.
            if ($isSecondary) {
                $isPrimary = false;
            }

            if ($wasPrimary && ! $isPrimary) {
                app(StudentGuardianPrimaryService::class)
                    ->assertCanClearPrimary((int) $student->id, (int) $guardian->id);
            }

            $pivot['is_primary'] = $isPrimary;
            $pivot['is_secondary'] = $isSecondary;

            if ($isPrimary) {
                DB::table('guardian_student')
                    ->where('student_id', $student->id)
                    ->where('guardian_id', '!=', $guardian->id)
                    ->update(['is_primary' => false]);
                DB::table('guardian_student')
                    ->where('student_id', $student->id)
                    ->where('guardian_id', $guardian->id)
                    ->update(['is_secondary' => false]);
            }

            if ($isSecondary) {
                DB::table('guardian_student')
                    ->where('student_id', $student->id)
                    ->where('guardian_id', '!=', $guardian->id)
                    ->update(['is_secondary' => false]);
                $pivot['is_primary'] = false;
            }
        }
        $student->guardians()->updateExistingPivot($guardian->id, $pivot);

        if (array_key_exists('address_mode', $data) && $data['address_mode'] !== null && $data['address_mode'] !== '') {
            $this->applyAddressMode($student, $profile, (string) $data['address_mode'], $data);
        }

        app(StudentGuardianPrimaryService::class)->ensureExactlyOne((int) $student->id);

        return app(StudentsService::class)->findForDetail($student->id);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function applyAddressMode(Student $student, Profile $profile, string $mode, array $data): void
    {
        $student->loadMissing('profile');
        $studentAddressId = $student->profile?->address_id
            ? (int) $student->profile->address_id
            : null;

        if ($mode === 'student') {
            if (! $studentAddressId) {
                throw ValidationException::withMessages([
                    'address_mode' => ['El alumno no tiene domicilio capturado.'],
                ]);
            }
            $profile->address_id = $studentAddressId;
            $profile->save();

            return;
        }

        if ($mode !== 'new') {
            return;
        }

        $addressData = is_array($data['address'] ?? null) ? $data['address'] : [];

        // If currently sharing the student's address, detach first so upsert creates a new row
        // instead of mutating the student's domicile.
        if ($studentAddressId && (int) ($profile->address_id ?? 0) === $studentAddressId) {
            $profile->address_id = null;
            $profile->save();
            $profile->unsetRelation('address');
        }

        app(PersonAddressService::class)->upsertFor($profile, $addressData);
    }

    /**
     * @param  array<string, mixed>  $pending
     */
    public function assertCurpFreeOrConflict(string $curp, array $pending): void
    {
        $normalized = Curp::normalize($curp);
        if ($normalized === '') {
            return;
        }

        $other = Profile::query()
            ->where('national_id', $normalized)
            ->with(['guardian.students.profile', 'teacher', 'staff', 'student'])
            ->first();

        if (! $other) {
            return;
        }

        $this->assertLinkableOrConflict($other, null, [
            'first_name' => $pending['first_name'] ?? null,
            'last_name' => $pending['last_name'] ?? null,
            'second_last_name' => $pending['second_last_name'] ?? null,
            'phone' => $pending['phone'] ?? null,
            'email' => $pending['email'] ?? null,
            'relationship' => $pending['relationship'] ?? null,
            'curp' => $normalized,
            'name' => trim(implode(' ', array_filter([
                $pending['first_name'] ?? null,
                $pending['last_name'] ?? null,
                $pending['second_last_name'] ?? null,
            ]))),
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $draft
     * @param  array<string, mixed>|null  $pending
     */
    private function assertLinkableOrConflict(Profile $other, ?array $draft = null, ?array $pending = null): void
    {
        if ($other->student) {
            throw new RuntimeException('Esa CURP pertenece a un alumno; no se puede asignar a un tutor.');
        }

        $isStaff = (bool) $other->staff;
        $isTeacher = (bool) $other->teacher;
        $isGuardian = (bool) $other->guardian;

        if (! $isGuardian && ! $isStaff && ! $isTeacher) {
            throw new RuntimeException('Esa CURP ya está registrada, pero no corresponde a un tutor.');
        }

        throw new GuardianCurpConflictException(
            $this->canonicalGuardianPayload($other),
            $draft,
            $pending,
            $this->conflictMessage($isStaff, $isTeacher, $isGuardian),
        );
    }

    private function conflictMessage(bool $isStaff, bool $isTeacher, bool $isGuardian): string
    {
        if (($isStaff || $isTeacher) && ! $isGuardian) {
            $parts = [];
            if ($isStaff) {
                $parts[] = 'personal';
            }
            if ($isTeacher) {
                $parts[] = 'maestro';
            }

            return 'Esa CURP pertenece a '.implode(' y ', $parts).' registrado. ¿Enlazar como tutor?';
        }

        return 'Esa CURP ya pertenece a otro tutor registrado.';
    }

    /**
     * Merge two guardians that share a CURP, choosing a survivor and field sources.
     *
     * @param  array{
     *   draft_guardian_id?: int|null,
     *   canonical_guardian_id?: int|null,
     *   canonical_profile_id?: int|null,
     *   survivor?: 'draft'|'canonical',
     *   field_sources?: array{name?: string, phone?: string, email?: string, address?: string},
     *   relationship?: string|null,
     *   pending?: array<string, mixed>|null,
     *   confirm_multi_student?: bool
     * }  $options
     */
    public function mergeGuardianByCurp(Student $student, array $options): Student
    {
        return DB::transaction(function () use ($student, $options) {
            $draftId = isset($options['draft_guardian_id']) ? (int) $options['draft_guardian_id'] : null;
            $survivorSide = ($options['survivor'] ?? 'canonical') === 'draft' ? 'draft' : 'canonical';
            $sources = $options['field_sources'] ?? [];
            $pending = is_array($options['pending'] ?? null) ? $options['pending'] : null;
            $relationship = trim((string) ($options['relationship'] ?? ''));
            $confirmed = (bool) ($options['confirm_multi_student'] ?? false);

            $canonical = $this->resolveCanonicalGuardian($options);

            $draft = null;
            if ($draftId) {
                $draft = Guardian::query()->with(['profile.address', 'students'])->find($draftId);
                if (! $draft) {
                    throw new RuntimeException('El tutor borrador no se encontró.');
                }
                if ($draft->id === $canonical->id) {
                    throw new RuntimeException('El tutor borrador y el canónico deben ser distintos.');
                }
            }

            $this->assertMultiStudentConfirmed($canonical, $draft, $confirmed);

            // Add-only conflict: attach canonical and optionally overwrite fields from pending.
            if (! $draft) {
                if ($pending) {
                    $this->applyPendingFieldsToProfile($canonical->profile, $pending, $sources);
                }
                $rel = $relationship !== ''
                    ? $relationship
                    : (string) ($pending['relationship'] ?? '');
                $rel = $rel === '' ? null : $rel;
                $alreadyLinked = $student->guardians()->where('guardians.id', $canonical->id)->exists();
                $student->guardians()->syncWithoutDetaching([
                    $canonical->id => $alreadyLinked
                        ? ['relationship' => $rel]
                        : $student->guardianAttachPivot($rel),
                ]);

                app(StudentGuardianPrimaryService::class)->normalizeRoles((int) $student->id);

                return app(StudentsService::class)->findForDetail($student->id);
            }

            if ($survivorSide === 'draft' && ! $draft) {
                throw new RuntimeException('No hay tutor borrador para conservar.');
            }

            $survivor = $survivorSide === 'draft' ? $draft : $canonical;
            $discard = $survivorSide === 'draft' ? $canonical : $draft;
            $survivorProfile = $survivor->profile;
            $discardProfile = $discard->profile;
            if (! $survivorProfile || ! $discardProfile) {
                throw new RuntimeException('Falta el perfil de uno de los tutores.');
            }

            $curp = Curp::normalize($canonical->profile?->national_id)
                ?: Curp::normalize($draft->profile?->national_id);
            if ($curp === '') {
                throw new RuntimeException('No hay CURP para fusionar.');
            }

            $nameSource = ($sources['name'] ?? $survivorSide) === 'draft' ? $draft->profile : $canonical->profile;
            $phoneSource = ($sources['phone'] ?? $survivorSide) === 'draft' ? $draft->profile : $canonical->profile;
            $emailSource = ($sources['email'] ?? $survivorSide) === 'draft' ? $draft->profile : $canonical->profile;
            $addressSide = $sources['address'] ?? 'none';

            // Move CURP off discard first to satisfy unique constraint.
            if ($discardProfile->national_id === $curp) {
                $discardProfile->national_id = null;
                $discardProfile->save();
            }

            $survivorProfile->fill([
                'first_name' => $nameSource->first_name,
                'last_name' => $nameSource->last_name,
                'second_last_name' => $nameSource->second_last_name,
                'phone_number' => $phoneSource->phone_number,
                'email' => $emailSource->email,
                'national_id' => $curp,
            ]);
            if ($addressSide === 'draft' && $draft->profile?->address_id) {
                $survivorProfile->address_id = $draft->profile->address_id;
            } elseif ($addressSide === 'canonical' && $canonical->profile?->address_id) {
                $survivorProfile->address_id = $canonical->profile->address_id;
            }
            $survivorProfile->save();

            $rel = $relationship;
            if ($rel === '') {
                $rel = (string) ($student->guardians()->whereKey($draft->id)->first()?->pivot?->relationship
                    ?? $student->guardians()->whereKey($canonical->id)->first()?->pivot?->relationship
                    ?? '');
            }

            // Reassign every student from discard onto survivor, keeping primary/secondary/sort.
            $affectedStudentIds = [];
            foreach ($discard->students as $linkedStudent) {
                $affectedStudentIds[] = (int) $linkedStudent->id;
                $pivotRel = $linkedStudent->pivot->relationship ?? $rel;
                $pivotRel = $pivotRel === '' ? null : $pivotRel;
                $discardPrimary = (bool) ($linkedStudent->pivot->is_primary ?? false);
                $discardSecondary = (bool) ($linkedStudent->pivot->is_secondary ?? false);
                $existingSurvivor = $linkedStudent->guardians()->where('guardians.id', $survivor->id)->first();
                if ($existingSurvivor) {
                    $keepPrimary = (bool) ($existingSurvivor->pivot->is_primary ?? false) || $discardPrimary;
                    $keepSecondary = (bool) ($existingSurvivor->pivot->is_secondary ?? false) || $discardSecondary;
                    if ($keepPrimary) {
                        $keepSecondary = false;
                    }
                    $linkedStudent->guardians()->syncWithoutDetaching([
                        $survivor->id => [
                            'relationship' => $pivotRel,
                            'is_primary' => $keepPrimary,
                            'is_secondary' => $keepSecondary,
                        ],
                    ]);
                } else {
                    $isPrimary = $discardPrimary;
                    $isSecondary = $discardSecondary && ! $isPrimary;
                    $linkedStudent->guardians()->syncWithoutDetaching([
                        $survivor->id => [
                            'relationship' => $pivotRel,
                            'is_primary' => $isPrimary,
                            'is_secondary' => $isSecondary,
                            'sort_order' => (int) ($linkedStudent->pivot->sort_order ?? 0),
                        ],
                    ]);
                }
                $linkedStudent->guardians()->detach($discard->id);
            }

            // Ensure current student is on survivor.
            $relNormalized = $rel === '' ? null : $rel;
            $existingOnStudent = $student->guardians()->where('guardians.id', $survivor->id)->exists();
            $student->guardians()->syncWithoutDetaching([
                $survivor->id => $existingOnStudent
                    ? ['relationship' => $relNormalized]
                    : $student->guardianAttachPivot($relNormalized),
            ]);
            $student->guardians()->detach($discard->id);
            $affectedStudentIds[] = (int) $student->id;

            $discard->refresh();
            if (! $discard->students()->exists()) {
                $orphanProfile = $discard->profile;
                $discard->delete();
                if ($orphanProfile) {
                    $hasOtherRoles = $orphanProfile->teacher()->exists()
                        || $orphanProfile->staff()->exists()
                        || $orphanProfile->student()->exists()
                        || $orphanProfile->guardian()->exists();
                    if (! $hasOtherRoles) {
                        $orphanProfile->delete();
                    }
                }
            }

            $primaries = app(StudentGuardianPrimaryService::class);
            foreach (array_unique($affectedStudentIds) as $affectedId) {
                $primaries->normalizeRoles($affectedId);
            }

            return app(StudentsService::class)->findForDetail($student->id);
        });
    }

    /**
     * Lookup a profile by CURP for pre-enrollment review (auth only).
     *
     * @return array{found: bool, profile?: array<string, mixed>}
     */
    public function lookupPersonByCurp(?string $curp): array
    {
        $normalized = Curp::normalize($curp);
        if ($normalized === '') {
            return ['found' => false, 'reason' => 'missing_curp'];
        }

        $profile = Profile::query()
            ->where('national_id', $normalized)
            ->with(['guardian.students.profile', 'teacher', 'staff', 'student'])
            ->first();

        if (! $profile) {
            return ['found' => false, 'reason' => 'not_found'];
        }

        return [
            'found' => true,
            'profile' => $this->canonicalGuardianPayload($profile),
        ];
    }

    /**
     * @param  array{
     *   canonical_guardian_id?: int|null,
     *   canonical_profile_id?: int|null
     * }  $options
     */
    private function resolveCanonicalGuardian(array $options): Guardian
    {
        $canonicalId = isset($options['canonical_guardian_id']) ? (int) $options['canonical_guardian_id'] : 0;
        if ($canonicalId > 0) {
            $canonical = Guardian::query()->with(['profile.address', 'students'])->find($canonicalId);
            if (! $canonical || ! $canonical->profile) {
                throw new RuntimeException('El tutor existente no se encontró.');
            }

            return $canonical;
        }

        $profileId = isset($options['canonical_profile_id']) ? (int) $options['canonical_profile_id'] : 0;
        if ($profileId <= 0) {
            throw new RuntimeException('Falta el tutor o perfil canónico.');
        }

        $profile = Profile::query()
            ->with(['student', 'teacher', 'staff', 'guardian', 'address'])
            ->find($profileId);
        if (! $profile) {
            throw new RuntimeException('El perfil existente no se encontró.');
        }
        if ($profile->student) {
            throw new RuntimeException('Esa CURP pertenece a un alumno; no se puede asignar a un tutor.');
        }
        if (! $profile->guardian && ! $profile->staff && ! $profile->teacher) {
            throw new RuntimeException('Esa CURP ya está registrada, pero no corresponde a un tutor.');
        }

        $guardian = Guardian::firstOrCreate(
            ['profile_id' => $profile->id],
            ['Kinship' => null],
        );
        $guardian->load(['profile.address', 'students']);

        return $guardian;
    }

    /**
     * @param  array<string, mixed>  $pending
     * @param  array<string, string>  $sources
     */
    private function applyPendingFieldsToProfile(Profile $profile, array $pending, array $sources): void
    {
        $preferPending = fn (string $field) => ($sources[$field] ?? 'draft') === 'draft';

        if ($preferPending('name')) {
            if (! empty($pending['first_name'])) {
                $profile->first_name = trim((string) $pending['first_name']);
            }
            if (array_key_exists('last_name', $pending)) {
                $profile->last_name = trim((string) $pending['last_name']);
            }
            if (array_key_exists('second_last_name', $pending)) {
                $profile->second_last_name = trim((string) ($pending['second_last_name'] ?? '')) ?: null;
            }
        }
        if ($preferPending('phone') && array_key_exists('phone', $pending)) {
            $profile->phone_number = ($pending['phone'] ?? null) ?: null;
        }
        if ($preferPending('email') && array_key_exists('email', $pending)) {
            $profile->email = ($pending['email'] ?? null) ?: null;
        }
        $profile->save();
    }

    /**
     * @return array<string, mixed>
     */
    private function canonicalGuardianPayload(Profile $profile): array
    {
        return app(GuardianLinkageReportService::class)->payloadForProfile($profile);
    }

    private function assertMultiStudentConfirmed(
        Guardian $canonical,
        ?Guardian $draft,
        bool $confirmed
    ): void {
        $report = app(GuardianLinkageReportService::class);
        $context = $report->payloadForGuardian($canonical);

        // After a draft+canonical merge, linked students can grow; use the union size.
        if ($draft) {
            $ids = $canonical->students->pluck('id')
                ->merge($draft->students->pluck('id'))
                ->unique()
                ->count();
            $context['linked_count'] = $ids;
            $context['requires_confirmation'] = $report->requiresConfirmation($ids);
        }

        if (! ($context['requires_confirmation'] ?? false) || $confirmed) {
            return;
        }

        throw new GuardianMultiStudentConfirmationException($context);
    }
}
