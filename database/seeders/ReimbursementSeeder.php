<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class ReimbursementSeeder extends Seeder
{
    public function run(): void
    {
        $liabHeader = Account::where('code', '2000')->first();

        $accounts = [
            [
                'code' => '2340',
                'name' => 'Employee Expense Reimbursements Payable',
                'type' => 'liability',
                'sub_type' => 'current_liability',
                'normal_balance' => 'credit',
                'parent_id' => $liabHeader?->id,
                'is_system' => true,
                'is_control_account' => true,
            ],
            [
                'code' => '2350',
                'name' => 'Due to Director / Officer (Personal Payments)',
                'type' => 'liability',
                'sub_type' => 'current_liability',
                'normal_balance' => 'credit',
                'parent_id' => $liabHeader?->id,
                'is_system' => true,
                'is_control_account' => true,
            ],
        ];

        foreach ($accounts as $acc) {
            Account::updateOrCreate(['code' => $acc['code']], $acc);
        }

        $permissions = [
            ['slug' => 'reimbursements.view', 'name' => 'View Expense Reimbursements & Personal Payments', 'module' => 'reimbursements'],
            ['slug' => 'reimbursements.create', 'name' => 'Create Expense Claims & Personal Payments', 'module' => 'reimbursements'],
            ['slug' => 'reimbursements.approve', 'name' => 'Approve & Post Reimbursements / Director Payments', 'module' => 'reimbursements'],
            ['slug' => 'reimbursements.pay', 'name' => 'Settle Reimbursements & Due to Director', 'module' => 'reimbursements'],
        ];

        foreach ($permissions as $perm) {
            Permission::updateOrCreate(['slug' => $perm['slug']], $perm);
        }

        $permIds = Permission::whereIn('slug', array_column($permissions, 'slug'))->pluck('id', 'slug');

        if ($admin = Role::where('slug', 'admin')->first()) {
            $admin->permissions()->syncWithoutDetaching($permIds->values()->all());
        }
        if ($accountant = Role::where('slug', 'accountant')->first()) {
            $accountant->permissions()->syncWithoutDetaching($permIds->values()->all());
        }
        if ($salesOps = Role::where('slug', 'sales_ops')->first()) {
            $salesOps->permissions()->syncWithoutDetaching(
                $permIds->only(['reimbursements.view', 'reimbursements.create'])->values()->all()
            );
        }
        if ($viewer = Role::where('slug', 'viewer')->first()) {
            $viewer->permissions()->syncWithoutDetaching(
                $permIds->only(['reimbursements.view'])->values()->all()
            );
        }
    }
}
