<?php

namespace App\Console\Commands;

use Database\Seeders\PermissionSeeder;
use Illuminate\Console\Command;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class PermissionsAdmin extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'permissions:admin';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Registra permisos faltantes y reasigna todos al rol admin';

    /**
     * Execute the console command.
     *
     * Example: php artisan permissions:admin
     */
    public function handle(): void
    {
        if (! $this->confirm('Are you sure you want to continue?')) {
            $this->error('Operation cancelled');

            return;
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        foreach (PermissionSeeder::names() as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        $adminRole = Role::where('name', 'admin')->first();

        if (! $adminRole) {
            $this->error('Role "admin" not found');

            return;
        }

        $adminRole->syncPermissions(Permission::all());
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $this->info('Permissions registered and reassigned to admin');
    }
}
