<?php

namespace Tests\Feature;

use App\Models\AssetCategory;
use App\Models\AuditEntry;
use App\Models\OperatorAuthorization;
use App\Models\RosterShift;
use App\Models\User;
use App\Services\AuditChainService;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class OperatorManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $supervisor;

    private User $operator;

    private AssetCategory $category;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-15 08:00:00'));

        $this->supervisor = User::factory()->create(['role' => Role::SUPERVISOR]);
        $this->operator = User::factory()->create(['role' => Role::DEPARTMENT_USER, 'name' => 'Op One']);
        $this->category = AssetCategory::create(['name' => 'X-Ray']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_supervisor_can_grant_and_revoke_authorization_with_audit(): void
    {
        $this->actingAs($this->supervisor)
            ->post(route('operators.authorizations.store'), [
                'user_id' => $this->operator->id,
                'asset_category_id' => $this->category->id,
                'valid_from' => '2026-12-15 08:00:00',
                'valid_to' => '2027-06-15 18:00:00',
            ])
            ->assertRedirect(route('operators.index'))
            ->assertSessionHas('success');

        $auth = OperatorAuthorization::firstOrFail();

        // Overlapping duplicate for same operator + category is rejected
        $this->actingAs($this->supervisor)
            ->from(route('operators.index'))
            ->post(route('operators.authorizations.store'), [
                'user_id' => $this->operator->id,
                'asset_category_id' => $this->category->id,
                'valid_from' => '2027-01-01 08:00:00',
                'valid_to' => '2027-07-01 18:00:00',
            ])
            ->assertSessionHasErrors('asset_category_id');

        $this->actingAs($this->supervisor)
            ->delete(route('operators.authorizations.destroy', $auth))
            ->assertRedirect(route('operators.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseCount('operator_authorizations', 0);
        $this->assertSame([
            'operator.authorization_granted',
            'operator.authorization_revoked',
        ], AuditEntry::query()->orderBy('sequence')->pluck('event_type')->all());
        $this->assertTrue(app(AuditChainService::class)->verify()['valid']);
    }

    public function test_adjacent_shifts_are_allowed_but_overlapping_shifts_are_rejected(): void
    {
        $this->actingAs($this->supervisor)
            ->post(route('operators.shifts.store'), [
                'user_id' => $this->operator->id,
                'start_time' => '2026-12-16 08:00:00',
                'end_time' => '2026-12-16 12:00:00',
            ])
            ->assertRedirect(route('operators.index'))
            ->assertSessionHas('success');

        // Exact handover boundary [12:00, 16:00) is allowed
        $this->actingAs($this->supervisor)
            ->post(route('operators.shifts.store'), [
                'user_id' => $this->operator->id,
                'start_time' => '2026-12-16 12:00:00',
                'end_time' => '2026-12-16 16:00:00',
            ])
            ->assertRedirect(route('operators.index'))
            ->assertSessionHas('success');

        // Overlapping shift [11:00, 13:00) is rejected
        $this->actingAs($this->supervisor)
            ->from(route('operators.index'))
            ->post(route('operators.shifts.store'), [
                'user_id' => $this->operator->id,
                'start_time' => '2026-12-16 11:00:00',
                'end_time' => '2026-12-16 13:00:00',
            ])
            ->assertSessionHasErrors('start_time');

        $this->assertDatabaseCount('roster_shifts', 2);

        $shift = RosterShift::firstOrFail();
        $this->actingAs($this->supervisor)
            ->delete(route('operators.shifts.destroy', $shift))
            ->assertRedirect(route('operators.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseCount('roster_shifts', 1);
    }

    public function test_unauthorized_roles_cannot_manage_authorizations_or_shifts(): void
    {
        $existingAuth = OperatorAuthorization::create([
            'user_id' => $this->operator->id,
            'asset_category_id' => $this->category->id,
            'valid_from' => now(),
            'valid_to' => now()->addMonth(),
        ]);
        $existingShift = RosterShift::create([
            'user_id' => $this->operator->id,
            'start_time' => now()->addDay(),
            'end_time' => now()->addDay()->addHours(4),
        ]);

        foreach ([Role::DEPARTMENT_USER, Role::ENGINEER, Role::STORE_KEEPER, Role::AUDITOR] as $role) {
            $user = User::factory()->create(['role' => $role]);

            $this->actingAs($user)
                ->post(route('operators.authorizations.store'), [
                    'user_id' => $this->operator->id,
                    'asset_category_id' => $this->category->id,
                    'valid_from' => '2028-01-01 08:00:00',
                    'valid_to' => '2028-02-01 08:00:00',
                ])
                ->assertForbidden();

            $this->actingAs($user)
                ->delete(route('operators.authorizations.destroy', $existingAuth))
                ->assertForbidden();

            $this->actingAs($user)
                ->post(route('operators.shifts.store'), [
                    'user_id' => $this->operator->id,
                    'start_time' => '2028-01-01 08:00:00',
                    'end_time' => '2028-01-01 12:00:00',
                ])
                ->assertForbidden();

            $this->actingAs($user)
                ->delete(route('operators.shifts.destroy', $existingShift))
                ->assertForbidden();
        }
    }
}
