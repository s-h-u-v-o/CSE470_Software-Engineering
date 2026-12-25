<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\GapFinding;
use App\Models\Receiving;
use App\Models\User;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

class GapFindingHttpTest extends TestCase
{
    use RefreshDatabase;

    private User $supervisor;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-20 12:00:00'));
        $this->supervisor = $this->user(Role::SUPERVISOR);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_findings_page_shows_open_findings_and_rule_status(): void
    {
        $this->finding('G1', null);
        $this->finding('G3', now());

        $this->actingAs($this->supervisor)
            ->get(route('findings.index'))
            ->assertOk()
            ->assertSee('Active rule codes')
            ->assertSee('G1, G2, G3, G4, G5, G6, G7, G8, G9, G10')
            ->assertDontSee('G6 is not enabled')
            ->assertSee('Open')
            ->assertDontSee('Resolved '.now()->format('M d, Y H:i'));

        $this->actingAs($this->supervisor)
            ->get(route('findings.index', ['status' => 'resolved']))
            ->assertOk()
            ->assertSee('Resolved '.now()->format('M d, Y H:i'));
    }

    public function test_supervisor_can_scan_and_persist_findings(): void
    {
        $category = AssetCategory::create(['name' => 'X-Ray']);
        $asset = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'Crated X-Ray',
            'serial_number' => 'XR-GAP-01',
            'lifecycle_state' => 'received_crated',
        ]);
        Receiving::create([
            'asset_id' => $asset->id,
            'received_by' => $this->supervisor->id,
            'received_date' => now()->subDays(31),
        ]);

        $this->actingAs($this->supervisor)
            ->post(route('findings.scan'))
            ->assertRedirect(route('findings.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('gap_findings', [
            'code' => 'G1',
            'subject_type' => 'asset',
            'subject_id' => $asset->id,
            'resolved_at' => null,
        ]);
    }

    public function test_only_supervisors_and_administrators_can_run_a_gap_scan(): void
    {
        $engineer = $this->user(Role::ENGINEER);

        $this->actingAs($engineer)
            ->post(route('findings.scan'))
            ->assertForbidden();
    }

    private function finding(string $code, ?Carbon $resolvedAt): GapFinding
    {
        $now = now();

        return GapFinding::create([
            'code' => $code,
            'fingerprint' => hash('sha256', Str::random(20)),
            'subject_type' => 'asset',
            'subject_id' => 1,
            'message' => "Finding {$code}",
            'records' => ['asset_id' => 1],
            'next_step' => 'Review the record.',
            'first_detected_at' => $now->copy()->subDay(),
            'last_seen_at' => $now,
            'resolved_at' => $resolvedAt,
        ]);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->role = $role;
        $user->save();

        return $user;
    }
}
