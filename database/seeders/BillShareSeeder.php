<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class BillShareSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            ['slug' => 'bills.view_archive', 'name' => 'View All Sales & Purchase Bills Archive', 'module' => 'bills'],
            ['slug' => 'bills.share', 'name' => 'Upload Standalone Bills & Share Bills with Clients', 'module' => 'bills'],
        ];

        foreach ($permissions as $perm) {
            Permission::updateOrCreate(['slug' => $perm['slug']], $perm);
        }

        $permIds = Permission::whereIn('slug', array_column($permissions, 'slug'))->pluck('id')->all();

        foreach (['admin', 'accountant'] as $roleSlug) {
            if ($role = Role::where('slug', $roleSlug)->first()) {
                $role->permissions()->syncWithoutDetaching($permIds);
            }
        }
    }
}
