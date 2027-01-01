<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CompanyEmployeeLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_employee_can_be_linked_only_to_an_active_member_of_the_company(): void
    {
        $admin = $this->createMember($this->firstCompany);
        $member = $this->createMember($this->firstCompany, 'viewer');
        $former = $this->createMember($this->firstCompany, 'viewer');
        $former->memberships()->update(['is_active' => false]);
        $elsewhere = $this->createMember($this->secondCompany);
        $missing = User::max('id') + 1;
        $this->actingAs($admin, 'sanctum');

        $employeeId = $this->postJson('/api/v1/employees', $this->employee($member->id))
            ->assertCreated()
            ->assertJsonPath('data.user_id', $member->id)
            ->json('data.id');

        $refusals = [];

        foreach ([$former->id, $elsewhere->id, $missing] as $userId) {
            $refusals[] = $this->postJson('/api/v1/employees', $this->employee($userId))->assertUnprocessable()->json();
            $refusals[] = $this->putJson("/api/v1/employees/{$employeeId}", ['user_id' => $userId])->assertUnprocessable()->json();
        }

        $this->assertCount(1, array_unique($refusals, SORT_REGULAR));
        $this->assertSame([$member->id], Employee::pluck('user_id')->all());

        $this->putJson("/api/v1/employees/{$employeeId}", ['user_id' => null])->assertOk()->assertJsonPath('data.user_id', null);
    }

    /**
     * @return array<string, mixed>
     */
    private function employee(int $userId): array
    {
        return [
            'user_id' => $userId,
            'full_name' => 'Sita Rai',
            'gender' => 'female',
            'marital_status' => 'single',
            'ssf_registration_status' => 'not_registered',
        ];
    }
}
