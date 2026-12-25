<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AuditChainService;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AuditViewerHttpTest extends TestCase
{
    use RefreshDatabase;

    public function test_auditors_can_inspect_audit_events(): void
    {
        $auditor = $this->user(Role::AUDITOR);
        app(AuditChainService::class)->append('test.recorded', ['value' => 'visible'], $auditor);

        $this->actingAs($auditor)
            ->get(route('audit.index'))
            ->assertOk()
            ->assertSee('test.recorded')
            ->assertSee('visible')
            ->assertSee('Verify chain');
    }

    public function test_authorized_viewer_can_verify_chain_and_see_the_first_break(): void
    {
        $supervisor = $this->user(Role::SUPERVISOR);
        $audit = app(AuditChainService::class);
        $audit->append('test.first');
        $audit->append('test.second');

        $this->actingAs($supervisor)
            ->get(route('audit.index', ['verify' => 1]))
            ->assertOk()
            ->assertSee('Chain verified: 2 entries checked.');

        DB::table('audit_entries')
            ->where('sequence', 2)
            ->update(['payload' => json_encode(['forged' => true])]);

        $this->actingAs($supervisor)
            ->get(route('audit.index', ['verify' => 1]))
            ->assertOk()
            ->assertSee('Chain verification failed at sequence 2.')
            ->assertSee('contents no longer match');
    }

    public function test_only_auditors_supervisors_and_administrators_can_view_audit_events(): void
    {
        $engineer = $this->user(Role::ENGINEER);

        $this->actingAs($engineer)
            ->get(route('audit.index'))
            ->assertForbidden();
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->role = $role;
        $user->save();

        return $user;
    }
}
