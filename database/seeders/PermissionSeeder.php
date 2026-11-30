<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class PermissionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        foreach (self::names() as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        // Legacy names from older seeds
        foreach (['manage general attendance', 'create profile'] as $legacyName) {
            $legacy = Permission::where('name', $legacyName)->first();
            if ($legacy) {
                $legacy->delete();
            }
        }

        $adminRole = Role::findOrCreate('admin', 'web');
        Role::findOrCreate('user', 'web');
        Role::findOrCreate('pre-enrollment-admin', 'web');

        $teacherRole = Role::findOrCreate('teacher', 'web');
        $teacherRole->syncPermissions([
            'view attendance',
            'edit attendance',
            'view own schedules',
        ]);

        $staffRole = Role::findOrCreate('staff', 'web');
        $staffRole->syncPermissions([
            'view attendance',
            'edit attendance',
            'view group schedules',
        ]);

        $prefecturaRole = Role::findOrCreate('prefectura', 'web');
        $prefecturaRole->syncPermissions([
            'view general attendance',
            'view bell schedule',
            'manage bell schedule',
            'run bell kiosk',
        ]);

        $generalAttendanceRoles = Role::query()
            ->whereHas('permissions', fn ($query) => $query->where('name', 'view general attendance'))
            ->get();
        foreach ($generalAttendanceRoles as $role) {
            $role->givePermissionTo([
                'view bell schedule',
                'run bell kiosk',
            ]);
        }

        $adminRole->syncPermissions(Permission::all());

        // Roles that managed the whole pre-enrollment flow before the split
        // keep access to the admission enrollment process.
        $legacyAdmissionRoles = Role::query()
            ->whereHas('permissions', fn ($query) => $query->whereIn('name', [
                'edit pre-enrollments',
                'manage admission cycles',
            ]))
            ->get();

        foreach ($legacyAdmissionRoles as $role) {
            $role->givePermissionTo([
                'create pre-enrollments',
                'delete pre-enrollments',
                'view admission enrollment',
                'edit admission enrollment',
            ]);
        }

        $studentEditorRoles = Role::query()
            ->whereHas('permissions', fn ($query) => $query->where('name', 'edit students'))
            ->get();
        foreach ($studentEditorRoles as $role) {
            $role->givePermissionTo('edit student workshops');
        }

        $studentViewerRoles = Role::query()
            ->whereHas('permissions', fn ($query) => $query->where('name', 'view students'))
            ->get();
        foreach ($studentViewerRoles as $role) {
            $role->givePermissionTo('manage export templates');
        }

        // Roles that already publish announcements manage the rest of the CMS
        // (galleries, events and identity banners) without a manual re-assignment.
        $contentRoles = Role::query()
            ->whereHas('permissions', fn ($query) => $query->where('name', 'create announcements'))
            ->get();

        foreach ($contentRoles as $role) {
            $role->givePermissionTo([
                'create galleries',
                'view galleries',
                'edit galleries',
                'delete galleries',
                'create events',
                'view events',
                'edit events',
                'delete events',
                'create identity banners',
                'view identity banners',
                'edit identity banners',
                'delete identity banners',
                'create legal documents',
                'view legal documents',
                'edit legal documents',
                'delete legal documents',
            ]);
        }

        $this->command->info('Permissions and roles created successfully');
        $this->command->info('Admin role synced with all permissions.');
        $this->command->warn('Re-run or adjust other roles with: php artisan permissions:admin');
    }

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return [
            // Users
            'create users',
            'edit users',
            'delete users',
            'view users',

            // Students
            'view students',
            'create students',
            'edit students',
            'delete students',

            // Teachers
            'view teachers',
            'create teachers',
            'edit teachers',
            'delete teachers',
            'invite teacher accounts',

            // Staff
            'view staff',
            'create staff',
            'edit staff',
            'delete staff',
            'invite staff accounts',
            'view student photos',
            'manage student photos',

            // Teacher / staff badges (student cards keep view/edit students)
            'print credentials',

            // Credential reprint requests: reception asks, school control approves, comptroller charges
            'request credential reprints',
            'approve credential reprints',
            'register credential payments',

            // Admissions
            'view pre-enrollments',
            'create pre-enrollments',
            'edit pre-enrollments',
            'delete pre-enrollments',
            'view admission enrollment',
            'edit admission enrollment',
            'manage admission cycles',
            'manage re-enrollment',

            // Academic years (school calendar cycles)
            'view academic years',
            'create academic years',
            'delete academic years',

            // General attendance (NFC)
            'view general attendance',
            'manage nfc readings',
            'edit general attendance',

            // Class attendance / reports (sidebar)
            'view attendance',
            'edit attendance',
            'view own schedules',
            'view group schedules',
            'view all schedules',
            'import schedules',
            'view bell schedule',
            'manage bell schedule',
            'run bell kiosk',
            'view reports',

            // Announcements
            'create announcements',
            'view announcements',
            'edit announcements',
            'delete announcements',

            // Galleries (photo albums)
            'create galleries',
            'view galleries',
            'edit galleries',
            'delete galleries',

            // Events
            'create events',
            'view events',
            'edit events',
            'delete events',

            // Identity banners (home carousel)
            'create identity banners',
            'view identity banners',
            'edit identity banners',
            'delete identity banners',

            // Legal PDFs (privacy, school rules, internal photos notice)
            'create legal documents',
            'view legal documents',
            'edit legal documents',
            'delete legal documents',

            // Misc used by UI
            'manage settings',
            'view groups',
            'edit student workshops',
            'manage export templates',
        ];
    }
}
