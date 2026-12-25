<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AuditEntry;
use App\Models\CustodyTransfer;
use App\Models\User;
use App\Services\AuditChainService;
use App\Services\CustodyTransferService;
use App\Support\Role;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CustodyTransferServiceTest extends TestCase
{
    use RefreshDatabase;

    private CustodyTransferService $service;
    private Asset $asset;
    private User $storeKeeper;
    private User $sender;
    private User $receiver;
    private User $outsider;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-16 10:00:00'));

        $this->service = app(CustodyTransferService::class);

        $category = AssetCategory::create(['name' => 'X-Ray']);
        $this->asset = Asset::create([
            'asset_category_id' => $category->id,
            'name' => 'X-Ray 01',
            'serial_number' => 'XR-F07-01',
            'lifecycle_state' => 'commissioned',
        ]);

        $this->storeKeeper = $this->user(Role::STORE_KEEPER);
        $this->sender = $this->user(Role::STORE_KEEPER);
        $this->receiver = $this->user(Role::ENGINEER);
        $this->outsider = $this->user(Role::DEPARTMENT_USER);
        $this->actingAs($this->storeKeeper);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_it_completes_only_after_both_sender_and_receiver_confirm(): void
    {
        $transfer = $this->service->initiate($this->asset, $this->sender, $this->receiver, $this->storeKeeper);

        $this->assertSame(CustodyTransfer::STATUS_PENDING, $transfer->status);
        $this->assertNull($transfer->sender_confirmed_at);
        $this->assertNull($transfer->receiver_confirmed_at);

        $transfer = $this->service->confirmSender($transfer, $this->sender);

        $this->assertSame(CustodyTransfer::STATUS_PENDING, $transfer->status);
        $this->assertNotNull($transfer->sender_confirmed_at);
        $this->assertNull($transfer->receiver_confirmed_at);

        $transfer = $this->service->confirmReceiver($transfer, $this->receiver);

        $this->assertSame(CustodyTransfer::STATUS_COMPLETED, $transfer->status);
        $this->assertNotNull($transfer->completed_at);
        $this->assertSame($this->receiver->id, (int) $this->asset->fresh()->custodian_id);
    }

    public function test_receiver_can_confirm_first_and_sender_completes_it(): void
    {
        $transfer = $this->service->initiate($this->asset, $this->sender, $this->receiver, $this->storeKeeper);

        $transfer = $this->service->confirmReceiver($transfer, $this->receiver);

        $this->assertSame(CustodyTransfer::STATUS_PENDING, $transfer->status);
        $this->assertNotNull($transfer->receiver_confirmed_at);

        $transfer = $this->service->confirmSender($transfer, $this->sender);

        $this->assertSame(CustodyTransfer::STATUS_COMPLETED, $transfer->status);
    }

    public function test_same_person_cannot_be_sender_and_receiver(): void
    {
        $this->expectException(ValidationException::class);

        $this->service->initiate($this->asset, $this->sender, $this->sender, $this->storeKeeper);
    }

    public function test_only_the_designated_sender_can_confirm_sender(): void
    {
        $transfer = $this->service->initiate($this->asset, $this->sender, $this->receiver, $this->storeKeeper);

        $this->expectException(AuthorizationException::class);

        $this->service->confirmSender($transfer, $this->outsider);
    }

    public function test_only_the_designated_receiver_can_confirm_receiver(): void
    {
        $transfer = $this->service->initiate($this->asset, $this->sender, $this->receiver, $this->storeKeeper);

        $this->expectException(AuthorizationException::class);

        $this->service->confirmReceiver($transfer, $this->outsider);
    }

    public function test_sender_cannot_confirm_twice(): void
    {
        $transfer = $this->service->initiate($this->asset, $this->sender, $this->receiver, $this->storeKeeper);
        $transfer = $this->service->confirmSender($transfer, $this->sender);

        $this->expectException(ValidationException::class);

        $this->service->confirmSender($transfer, $this->sender);
    }

    public function test_sender_must_match_current_custodian_when_set(): void
    {
        $this->asset->update(['custodian_id' => $this->outsider->id]);

        $this->expectException(ValidationException::class);

        $this->service->initiate($this->asset->fresh(), $this->sender, $this->receiver, $this->storeKeeper);
    }

    public function test_cannot_create_a_second_pending_transfer_for_the_same_asset(): void
    {
        $this->service->initiate($this->asset, $this->sender, $this->receiver, $this->storeKeeper);

        $this->expectException(ValidationException::class);

        $this->service->initiate($this->asset->fresh(), $this->sender, $this->receiver, $this->storeKeeper);
    }

    public function test_retired_asset_cannot_be_transferred(): void
    {
        $this->asset->update(['lifecycle_state' => 'retired']);

        $this->expectException(ValidationException::class);

        $this->service->initiate($this->asset->fresh(), $this->sender, $this->receiver, $this->storeKeeper);
    }

    public function test_it_records_audit_events_and_keeps_the_chain_valid(): void
    {
        $transfer = $this->service->initiate($this->asset, $this->sender, $this->receiver, $this->storeKeeper);
        $this->service->confirmSender($transfer, $this->sender);
        $this->service->confirmReceiver($transfer, $this->receiver);

        $events = AuditEntry::query()->orderBy('sequence')->pluck('event_type')->all();

        $this->assertContains('custody_transfer.initiated', $events);
        $this->assertContains('custody_transfer.sender_confirmed', $events);
        $this->assertContains('custody_transfer.receiver_confirmed', $events);
        $this->assertContains('custody_transfer.completed', $events);
        $this->assertTrue(app(AuditChainService::class)->verify()['valid']);
    }

    public function test_custody_transfer_page_can_initiate_and_confirm_over_http(): void
    {
        $this->get(route('custody-transfers.index'))
            ->assertOk()
            ->assertSee('Custody Transfers');

        $this->post(route('custody-transfers.store'), [
            'asset_id' => $this->asset->id,
            'from_user_id' => $this->sender->id,
            'to_user_id' => $this->receiver->id,
            'acting_user_id' => $this->outsider->id,
        ])->assertSessionHas('success');

        $transfer = CustodyTransfer::sole();
        $this->assertSame($this->storeKeeper->id, (int) $transfer->created_by);

        $this->actingAs($this->outsider);
        $this->post(route('custody-transfers.sender-confirm', $transfer), [
            'acting_user_id' => $this->sender->id,
        ])->assertSessionHas('error');

        $this->actingAs($this->sender);
        $this->post(route('custody-transfers.sender-confirm', $transfer))->assertSessionHas('success');
        $this->actingAs($this->receiver);
        $this->post(route('custody-transfers.receiver-confirm', $transfer))->assertSessionHas('success');

        $this->assertSame(CustodyTransfer::STATUS_COMPLETED, $transfer->fresh()->status);
        $this->assertSame($this->receiver->id, (int) $this->asset->fresh()->custodian_id);
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->role = $role;
        $user->save();

        return $user;
    }
}