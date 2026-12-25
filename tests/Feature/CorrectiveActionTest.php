<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AuditEntry;
use App\Models\CorrectiveAction;
use App\Models\GapFinding;
use App\Models\Ticket;
use App\Models\User;
use App\Services\AuditChainService;
use App\Services\CorrectiveActionService;
use App\Services\GapDetector;
use App\Services\Gaps\RepeatedFailuresRule;
use App\Support\Role;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class CorrectiveActionTest extends TestCase
{
    use RefreshDatabase;

    private Asset $asset;
    private User $reporter;
    private User $supervisor;
    private User $engineer;
    private CorrectiveActionService $actions;
    private GapDetector $detector;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00'));
        config([
            'gaps.repeated_failure_threshold' => 3,
            'gaps.repeated_failure_window_days' => 90,
        ]);

        $category = AssetCategory::create(['name' => 'X-Ray']);
        $this->asset = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'X-Ray 01',
            'serial_number' => 'XR-F23-01',
            'lifecycle_state' => 'installed',
        ]);
        $this->reporter = $this->user(Role::DEPARTMENT_USER);
        $this->supervisor = $this->user(Role::SUPERVISOR);
        $this->engineer = $this->user(Role::ENGINEER);
        $this->actions = app(CorrectiveActionService::class);
        $this->detector = app(GapDetector::class);
        $this->actingAs($this->supervisor);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_g9_counts_tickets_per_asset_and_includes_the_exact_window_boundary(): void
    {
        $first = $this->ticket($this->asset, now()->subDays(10));
        $second = $this->ticket($this->asset, now()->subDays(5));
        $boundary = $this->ticket($this->asset, now()->subDays(90));
        $this->ticket($this->asset, now()->subDays(91));

        $otherAsset = $this->asset('XR-F23-02');
        $this->ticket($otherAsset, now()->subDays(2));
        $this->ticket($otherAsset, now()->subDays(1));

        $findings = $this->g9Findings();

        $this->assertCount(1, $findings);
        $this->assertSame($this->asset->id, $findings[0]->subjectId);
        $this->assertSame([$first->id, $second->id, $boundary->id], $findings[0]->records['ticket_ids']);
        $this->assertStringContainsString('3 failure tickets', $findings[0]->message);
    }

    public function test_g9_stays_silent_below_threshold_and_after_an_action_covers_the_cohort(): void
    {
        collect(range(1, 2))->each(fn () => $this->ticket($this->asset, now()->subDays(2)));
        $this->assertSame([], $this->g9Findings());

        $this->ticket($this->asset, now()->subDay());
        $finding = $this->scanAndGetG9Finding();
        $this->actions->createFromFinding(
            $finding,
            $this->supervisor,
            $this->engineer,
            'Repeated issue',
            null,
            'Inspect the asset',
        );

        $this->assertSame([], $this->g9Findings());
    }

    public function test_supervisor_creates_action_and_assigned_engineer_completes_it_with_audited_history(): void
    {
        $tickets = collect(range(1, 3))->map(fn () => $this->ticket($this->asset, now()->subDays(2)));
        $finding = $this->scanAndGetG9Finding();

        $action = $this->actions->createFromFinding(
            $finding,
            $this->supervisor,
            $this->engineer,
            'Repeated image artefacts',
            'Suspected cooling instability',
            'Inspect the cooling assembly and document test results',
        );

        $this->assertSame(CorrectiveAction::STATUS_OPEN, $action->status);
        $this->assertSame($this->engineer->id, $action->owner_id);
        $this->assertEqualsCanonicalizing($tickets->pluck('id')->all(), $action->tickets()->pluck('tickets.id')->all());
        $this->assertNotNull($finding->fresh()->resolved_at);

        $action = $this->actions->start($action, $this->engineer);
        $this->assertSame(CorrectiveAction::STATUS_IN_PROGRESS, $action->status);
        $this->assertNotNull($action->started_at);

        $action = $this->actions->complete($action, $this->engineer, 'Cooling assembly replaced; verification image passed.');
        $this->assertSame(CorrectiveAction::STATUS_COMPLETED, $action->status);
        $this->assertNotNull($action->completed_at);
        $this->assertSame('Cooling assembly replaced; verification image passed.', $action->outcome);
        $this->assertSame(3, AuditEntry::count());
        $this->assertSame(
            ['corrective_action.created', 'corrective_action.started', 'corrective_action.completed'],
            AuditEntry::query()->orderBy('sequence')->pluck('event_type')->all()
        );
        $this->assertTrue(app(AuditChainService::class)->verify()['valid']);
    }

    public function test_new_failure_after_an_action_is_not_hidden_by_the_old_ticket_cohort(): void
    {
        $oldTickets = collect(range(1, 3))->map(fn () => $this->ticket($this->asset, now()->subDays(3)));
        $finding = $this->scanAndGetG9Finding();
        $this->actions->createFromFinding(
            $finding,
            $this->supervisor,
            $this->engineer,
            'Recurring image issue',
            null,
            'Inspect and repair the image detector',
        );

        $newTicket = $this->ticket($this->asset, now());
        $newFindings = $this->g9Findings();

        $this->assertCount(1, $newFindings);
        $this->assertEqualsCanonicalizing(
            $oldTickets->pluck('id')->push($newTicket->id)->all(),
            $newFindings[0]->records['ticket_ids']
        );
    }

    public function test_g9_scans_are_idempotent_and_a_new_cohort_creates_a_new_finding(): void
    {
        collect(range(1, 3))->each(fn () => $this->ticket($this->asset, now()->subDays(2)));
        $this->detector->scan();
        $this->detector->scan();
        $this->assertSame(1, GapFinding::query()->where('code', 'G9')->count());

        $finding = GapFinding::query()->where('code', 'G9')->whereNull('resolved_at')->firstOrFail();
        $this->actions->createFromFinding(
            $finding,
            $this->supervisor,
            $this->engineer,
            'Repeated issue',
            null,
            'Inspect the asset',
        );
        $this->ticket($this->asset, now());

        $this->detector->scan();
        $this->detector->scan();

        $this->assertSame(2, GapFinding::query()->where('code', 'G9')->count());
        $this->assertSame(1, GapFinding::query()->where('code', 'G9')->whereNull('resolved_at')->count());
    }

    public function test_stale_finding_cannot_create_action_for_a_changed_cohort(): void
    {
        collect(range(1, 3))->each(fn () => $this->ticket($this->asset, now()->subDays(2)));
        $finding = $this->scanAndGetG9Finding();
        $this->ticket($this->asset, now());

        try {
            $this->actions->createFromFinding(
                $finding,
                $this->supervisor,
                $this->engineer,
                'Repeated issue',
                null,
                'Inspect the asset',
            );
            $this->fail('Expected stale cohort validation to fail.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('finding_id', $exception->errors());
        }

        $this->assertSame(0, CorrectiveAction::count());
        $this->assertNull($finding->fresh()->resolved_at);
        $this->assertSame(0, AuditEntry::count());
    }

    public function test_only_supervisors_create_actions_and_only_the_owner_or_supervisor_updates_them(): void
    {
        collect(range(1, 3))->each(fn () => $this->ticket($this->asset, now()->subDays(2)));
        $finding = $this->scanAndGetG9Finding();
        $otherEngineer = $this->user(Role::ENGINEER);

        try {
            $this->actions->createFromFinding(
                $finding,
                $this->reporter,
                $this->engineer,
                'Repeated issue',
                null,
                'Inspect the asset',
            );
            $this->fail('Expected unauthorized creation to fail.');
        } catch (AuthorizationException) {
            $this->assertSame(0, CorrectiveAction::count());
        }

        $action = $this->actions->createFromFinding(
            $finding,
            $this->supervisor,
            $this->engineer,
            'Repeated issue',
            null,
            'Inspect the asset',
        );

        $this->expectException(AuthorizationException::class);
        $this->actions->start($action, $otherEngineer);
    }

    public function test_http_creation_uses_the_authenticated_supervisor_not_a_posted_actor_id(): void
    {
        collect(range(1, 3))->each(fn () => $this->ticket($this->asset, now()->subDays(2)));
        $finding = $this->scanAndGetG9Finding();

        $this->actingAs($this->reporter)
            ->post(route('corrective-actions.store'), [
                'finding_id' => $finding->id,
                'acting_user_id' => $this->supervisor->id,
                'owner_id' => $this->engineer->id,
                'problem_statement' => 'Recurring image issue',
                'planned_response' => 'Inspect the cooling assembly',
            ])
            ->assertForbidden();

        $this->assertSame(0, CorrectiveAction::count());

        $this->actingAs($this->supervisor)
            ->post(route('corrective-actions.store'), [
                'finding_id' => $finding->id,
                'acting_user_id' => $this->reporter->id,
                'owner_id' => $this->engineer->id,
                'problem_statement' => 'Recurring image issue',
                'planned_response' => 'Inspect the cooling assembly',
            ])
            ->assertRedirect(route('corrective-actions.index'));

        $this->assertSame($this->supervisor->id, (int) CorrectiveAction::sole()->created_by);
    }

    public function test_corrective_action_owner_must_be_a_biomedical_engineer(): void
    {
        collect(range(1, 3))->each(fn () => $this->ticket($this->asset, now()->subDays(2)));
        $finding = $this->scanAndGetG9Finding();

        $this->expectException(ValidationException::class);
        $this->actions->createFromFinding(
            $finding,
            $this->supervisor,
            $this->reporter,
            'Repeated issue',
            null,
            'Inspect the asset',
        );
    }

    public function test_action_completion_requires_progress_and_a_non_empty_outcome(): void
    {
        collect(range(1, 3))->each(fn () => $this->ticket($this->asset, now()->subDays(2)));
        $action = $this->actions->createFromFinding(
            $this->scanAndGetG9Finding(),
            $this->supervisor,
            $this->engineer,
            'Repeated issue',
            null,
            'Inspect the asset',
        );

        try {
            $this->actions->complete($action, $this->engineer, 'Done');
            $this->fail('An open action cannot be completed directly.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }

        $action = $this->actions->start($action, $this->engineer);
        try {
            $this->actions->complete($action, $this->engineer, '  ');
            $this->fail('An outcome is required.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('outcome', $exception->errors());
        }

        $this->assertSame(CorrectiveAction::STATUS_IN_PROGRESS, $action->fresh()->status);
    }

    public function test_action_and_audit_entry_roll_back_together(): void
    {
        collect(range(1, 3))->each(fn () => $this->ticket($this->asset, now()->subDays(2)));
        $finding = $this->scanAndGetG9Finding();

        try {
            DB::transaction(function () use ($finding) {
                $this->actions->createFromFinding(
                    $finding,
                    $this->supervisor,
                    $this->engineer,
                    'Repeated issue',
                    null,
                    'Inspect the asset',
                );
                throw new RuntimeException('Force outer transaction rollback.');
            });
        } catch (RuntimeException $exception) {
            $this->assertSame('Force outer transaction rollback.', $exception->getMessage());
        }

        $this->assertSame(0, CorrectiveAction::count());
        $this->assertSame(0, AuditEntry::count());
        $this->assertNull($finding->fresh()->resolved_at);
    }

    public function test_corrective_action_page_can_scan_and_display_findings(): void
    {
        collect(range(1, 3))->each(fn () => $this->ticket($this->asset, now()->subDays(2)));

        $this->get(route('corrective-actions.index'))
            ->assertOk()
            ->assertSee('No open G9 findings');

        $this->actingAs($this->supervisor)->post(route('corrective-actions.scan'))
            ->assertRedirect(route('findings.index'))
            ->assertSessionHas('success');

        $this->get(route('corrective-actions.index'))
            ->assertOk()
            ->assertSee('Open G9 findings')
            ->assertSee('#1, #2, #3')
            ->assertSee('Create and assign corrective action');
    }

    private function scanAndGetG9Finding(): GapFinding
    {
        $this->detector->scan();

        return GapFinding::query()->where('code', 'G9')->whereNull('resolved_at')->firstOrFail();
    }

    private function g9Findings(): array
    {
        return array_values(array_filter(
            $this->detector->detect()['findings'],
            fn ($finding) => $finding->code === 'G9'
        ));
    }

    private function ticket(Asset $asset, Carbon $occurredAt): Ticket
    {
        return Ticket::create([
            'asset_id' => $asset->id,
            'reported_by' => $this->reporter->id,
            'state' => 'closed',
            'severity' => 'major',
            'description' => 'Recurring image issue',
            'occurred_at' => $occurredAt,
            'recorded_at' => now(),
        ]);
    }

    private function asset(string $serialNumber): Asset
    {
        return Asset::create([
            'asset_category_id' => $this->asset->asset_category_id,
            'name' => 'Other X-Ray',
            'serial_number' => $serialNumber,
            'lifecycle_state' => 'installed',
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
