<?php

namespace Tests\Feature;

use App\Application\Receiving\StoreGoodsReceiptAttachments;
use App\Domain\Shared\Enums\UserRole;
use App\Models\ControlDepartment;
use App\Models\ControlPool;
use App\Models\SapCommand;
use App\Models\SapDocument;
use App\Models\SapDocumentAttachment;
use App\Models\SapDocumentRelation;
use App\Models\User;
use App\Models\UserOperationalProfile;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class GoodsReceiptPostingTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-28 10:00:00');
        config()->set('sap.base_url', 'https://sap.test/b1s/v2');
        config()->set('sap.company_db', 'TEST_DB');
        config()->set('sap.company_databases', ['TEST_DB']);
        config()->set('sap.username', 'manager');
        config()->set('sap.password', 'secret');
        config()->set('sap.session.cache_store', 'array');
        config()->set('sap.object_types.purchase_order', 22);
        config()->set('sap.fields.web_created_by_user', 'U_UserWebSAP');
        config()->set('sap.documents.goods_receipt_attachments.disk', 'local');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_goods_receipt_posts_po_based_lines_to_sap_and_keeps_photo_in_portal(): void
    {
        Storage::fake('local');
        [$user, $purchaseOrder] = $this->operationalContext();
        $purchaseRequest = $this->purchaseRequestChain($purchaseOrder);
        $this->fakeSap();

        $response = $this->actingAs($user)->post(route('ready-to-receive.receive', $purchaseOrder), [
            'receipt_date' => '2026-10-28',
            'lines' => [['line_num' => 0, 'quantity' => 2]],
        ]);

        $response
            ->assertRedirect(route('ready-to-receive.show', $purchaseOrder))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'GRPO SAP 260003001 berhasil dibuat.');
        Http::assertSent(function (Request $request) use ($user): bool {
            if ($request->method() !== 'POST' || $request->url() !== 'https://sap.test/b1s/v2/PurchaseDeliveryNotes') {
                return false;
            }

            return $request['CardCode'] === 'S00682'
                && $request['DocDate'] === '2026-10-28'
                && $request['DocDueDate'] === '2026-10-28'
                && $request['TaxDate'] === '2026-10-28'
                && $request['U_UserWebSAP'] === $user->name
                && $request['DocumentLines'][0]['BaseType'] === 22
                && $request['DocumentLines'][0]['BaseEntry'] === 500
                && $request['DocumentLines'][0]['BaseLine'] === 0
                && (float) $request['DocumentLines'][0]['Quantity'] === 2.0
                && $request['DocumentLines'][0]['WarehouseCode'] === 'DMI-01'
                && ! isset($request['images'], $request['caption']);
        });
        $goodsReceipt = SapDocument::query()->where('document_type', 'GOODS_RECEIPT_PO')->sole();
        $this->assertSame(501, $goodsReceipt->sap_doc_entry);
        $this->assertSame('260003001', $goodsReceipt->sap_doc_num);
        $this->assertSame('BK8815FG', data_get($goodsReceipt->normalized_data, 'lines.0.vehicle_code'));
        $this->assertDatabaseHas('sap_document_relations', [
            'parent_document_id' => $purchaseOrder->id,
            'child_document_id' => $goodsReceipt->id,
            'relation_type' => 'GOODS_RECEIPT_PO',
            'discovered_by' => 'WEB_POST',
        ]);
        $this->assertDatabaseHas('sap_commands', [
            'command_type' => 'CREATE_GOODS_RECEIPT_PO',
            'sap_entity' => 'PurchaseDeliveryNotes',
            'status' => 'IN_SYNC',
            'sap_doc_entry' => 501,
        ]);
        $this->assertSame(0, SapDocumentAttachment::query()->count(), 'the GRPO request carries no photos');
        $purchaseOrder->refresh();
        $this->assertSame('CLOSED', $purchaseOrder->sap_business_status->value);
        $this->assertSame('RECEIVED', data_get($purchaseOrder->normalized_data, 'progress_status'));
        $purchaseRequest->refresh();
        $this->assertSame('FULLY_RECEIVED', data_get($purchaseRequest->normalized_data, 'progress_status'));
        $this->assertSame('260003001', data_get($purchaseRequest->normalized_data, 'goods_receipt_doc_num'));

        $this->actingAs($user)->post(route('ready-to-receive.attachments.store', $purchaseOrder), [
            'goods_receipt_id' => $goodsReceipt->id,
            'images' => [$this->fakeImage('barang.png')],
            'caption' => 'Barang diterima lengkap',
        ])->assertSessionHasNoErrors()
            ->assertSessionHas('status', '1 foto disimpan privat di portal untuk GRPO 260003001.');
        $attachment = SapDocumentAttachment::query()->sole();
        $this->assertSame($goodsReceipt->id, $attachment->sap_document_id);
        Storage::disk('local')->assertExists($attachment->path);
        $this->assertSame(1, $this->goodsReceiptPostCount());
    }

    public function test_a_failed_then_repeated_photo_upload_after_a_successful_grpo_never_posts_a_second_grpo(): void
    {
        Storage::fake('local');
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap();
        $this->actingAs($user)->post(route('ready-to-receive.receive', $purchaseOrder), [
            'receipt_date' => '2026-10-28',
            'lines' => [['line_num' => 0, 'quantity' => 2]],
        ])->assertSessionHasNoErrors();
        $goodsReceipt = SapDocument::query()->where('document_type', 'GOODS_RECEIPT_PO')->sole();
        $upload = fn (array $images) => $this->from(route('ready-to-receive.show', $purchaseOrder))
            ->actingAs($user)
            ->post(route('ready-to-receive.attachments.store', $purchaseOrder), [
                'goods_receipt_id' => $goodsReceipt->id,
                'images' => $images,
            ]);

        $upload([$this->fakeImage('terlalu-besar.png', 1500)])->assertSessionHasErrors('images.0');
        $this->assertSame(0, SapDocumentAttachment::query()->count());
        $upload([$this->fakeImage('barang.png')])->assertSessionHasNoErrors();
        $upload([$this->fakeImage('barang-lagi.png')])->assertSessionHasNoErrors();

        $this->assertSame(1, $this->goodsReceiptPostCount());
        $this->assertSame(1, SapDocument::query()->where('document_type', 'GOODS_RECEIPT_PO')->count());
        $this->assertSame(1, SapCommand::query()->where('command_type', 'CREATE_GOODS_RECEIPT_PO')->count());
        $this->assertSame([$goodsReceipt->id, $goodsReceipt->id], SapDocumentAttachment::query()->pluck('sap_document_id')->all());
    }

    public function test_browser_can_post_grpo_then_attach_preselected_photos_in_a_separate_request(): void
    {
        Storage::fake('local');
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap();

        $receiptResponse = $this->actingAs($user)->withHeaders(['Accept' => 'application/json'])
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [['line_num' => 0, 'quantity' => 2]],
            ]);

        $receiptResponse->assertOk()
            ->assertJsonPath('message', 'GRPO SAP 260003001 berhasil dibuat.')
            ->assertJsonPath('redirect_url', route('ready-to-receive.show', $purchaseOrder));
        $goodsReceipt = SapDocument::query()->where('document_type', 'GOODS_RECEIPT_PO')->sole();
        $receiptResponse->assertJsonPath('goods_receipt_id', $goodsReceipt->id);

        $this->actingAs($user)->withHeaders(['Accept' => 'application/json'])
            ->post(route('ready-to-receive.attachments.store', $purchaseOrder), [
                'goods_receipt_id' => $goodsReceipt->id,
                'images' => [$this->fakeImage('surat-jalan.png')],
            ])->assertOk()
            ->assertJsonPath('message', '1 foto disimpan privat di portal untuk GRPO 260003001.');

        $this->assertSame($goodsReceipt->id, SapDocumentAttachment::query()->sole()->sap_document_id);
        $this->assertSame(1, $this->goodsReceiptPostCount());
    }

    public function test_a_storage_failure_while_saving_photos_keeps_the_grpo_and_does_not_post_again(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap();
        $this->actingAs($user)->post(route('ready-to-receive.receive', $purchaseOrder), [
            'receipt_date' => '2026-10-28',
            'lines' => [['line_num' => 0, 'quantity' => 2]],
        ])->assertSessionHasNoErrors();
        $goodsReceipt = SapDocument::query()->where('document_type', 'GOODS_RECEIPT_PO')->sole();
        $this->mock(StoreGoodsReceiptAttachments::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('handle')->once()->andThrow(new RuntimeException('disk penuh')));

        $response = $this->from(route('ready-to-receive.show', $purchaseOrder))
            ->actingAs($user)
            ->post(route('ready-to-receive.attachments.store', $purchaseOrder), [
                'goods_receipt_id' => $goodsReceipt->id,
                'images' => [$this->fakeImage('barang.png')],
            ]);

        $response->assertRedirect(route('ready-to-receive.show', $purchaseOrder))
            ->assertSessionHasErrors(['images' => 'Foto penerimaan belum dapat disimpan. GRPO tidak dikirim ulang ke SAP; pilih foto lalu coba unggah kembali.']);
        $this->assertSame(1, $this->goodsReceiptPostCount());
        $this->assertSame(1, SapDocument::query()->where('document_type', 'GOODS_RECEIPT_PO')->count());
    }

    public function test_a_grpo_request_that_still_carries_photos_is_refused_before_sap_is_called(): void
    {
        Storage::fake('local');
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap();

        $response = $this->from(route('ready-to-receive.show', $purchaseOrder))
            ->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [['line_num' => 0, 'quantity' => 2]],
                'images' => [$this->fakeImage('barang.png')],
            ]);

        $response->assertRedirect(route('ready-to-receive.show', $purchaseOrder))->assertSessionHasErrors('images');
        $this->assertSame(0, $this->goodsReceiptPostCount());
        $this->assertDatabaseCount('sap_commands', 0);
        $this->assertSame(0, SapDocumentAttachment::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    private function goodsReceiptPostCount(): int
    {
        return collect(Http::recorded())
            ->filter(fn (array $exchange): bool => $exchange[0]->method() === 'POST'
                && $exchange[0]->url() === 'https://sap.test/b1s/v2/PurchaseDeliveryNotes')
            ->count();
    }

    public function test_repeated_submission_returns_existing_grpo_without_posting_twice(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap();
        $payload = [
            'receipt_date' => '2026-10-28',
            'lines' => [['line_num' => 0, 'quantity' => 2]],
        ];

        $this->actingAs($user)->post(route('ready-to-receive.receive', $purchaseOrder), $payload)->assertSessionHasNoErrors();
        $this->actingAs($user)->post(route('ready-to-receive.receive', $purchaseOrder), $payload)->assertSessionHasNoErrors();

        $purchaseDeliveryPosts = collect(Http::recorded())
            ->filter(fn (array $exchange): bool => $exchange[0]->method() === 'POST'
                && $exchange[0]->url() === 'https://sap.test/b1s/v2/PurchaseDeliveryNotes');
        $this->assertCount(1, $purchaseDeliveryPosts);
        $this->assertDatabaseCount('sap_documents', 2);
        $this->assertDatabaseCount('sap_document_relations', 1);
    }

    public function test_the_sender_owns_the_receipt_and_still_finds_it_in_the_history_after_the_po_is_closed(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap();

        $this->actingAs($user)->post(route('ready-to-receive.receive', $purchaseOrder), [
            'receipt_date' => '2026-10-28',
            'lines' => [['line_num' => 0, 'quantity' => 2]],
        ])->assertSessionHasNoErrors();

        $this->assertSame('CLOSED', $purchaseOrder->refresh()->sap_business_status->value);
        $this->assertSame($user->id, SapCommand::query()->sole()->requested_by);
        $goodsReceipt = SapDocument::query()->where('document_type', 'GOODS_RECEIPT_PO')->sole();
        $this->assertSame($user->id, $goodsReceipt->web_created_by);
        $this->withoutVite()->actingAs($user)->get(route('ready-to-receive.history'))
            ->assertOk()
            ->assertSee('260003001')
            ->assertSee('260001614')
            ->assertSee('Sekawan, CV');
        $this->withoutVite()->actingAs($user)->get(route('ready-to-receive.history.show', $goodsReceipt))
            ->assertOk()
            ->assertSee('260003001')
            ->assertSee('I02042');
    }

    public function test_a_rejected_post_keeps_its_sender_and_never_appears_in_the_history(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap(goodsReceiptRejection: 'Quantity falls below open quantity');

        $this->from(route('ready-to-receive.show', $purchaseOrder))->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [['line_num' => 0, 'quantity' => 2]],
            ])->assertSessionHasErrors('sap');

        $command = SapCommand::query()->sole();
        $this->assertSame('SAP_ERROR', $command->status->value);
        $this->assertSame($user->id, $command->requested_by);
        $this->withoutVite()->actingAs($user)->get(route('ready-to-receive.history'))
            ->assertOk()
            ->assertSee('data-history-empty', false)
            ->assertDontSee('data-goods-receipt-row=', false)
            ->assertDontSee('data-uncertain-own-receipts', false);
    }

    public function test_another_user_can_neither_repost_nor_see_a_receipt_that_someone_else_sent(): void
    {
        Storage::fake('local');
        [$sender, $purchaseOrder] = $this->operationalContext();
        $otherUser = User::factory()->create(['role' => UserRole::AdminOperational]);
        UserOperationalProfile::query()->create([
            'user_id' => $otherUser->id,
            'pool_id' => $purchaseOrder->pool_id,
            'department_id' => $purchaseOrder->department_id,
            'warehouse_code' => 'DMI-01',
        ]);
        $this->fakeSap();
        $payload = ['receipt_date' => '2026-10-28', 'lines' => [['line_num' => 0, 'quantity' => 2]]];
        $this->actingAs($sender)->post(route('ready-to-receive.receive', $purchaseOrder), $payload)
            ->assertSessionHasNoErrors();
        $goodsReceipt = SapDocument::query()->where('document_type', 'GOODS_RECEIPT_PO')->sole();
        $this->actingAs($sender)->post(route('ready-to-receive.attachments.store', $purchaseOrder), [
            'goods_receipt_id' => $goodsReceipt->id,
            'images' => [$this->fakeImage('surat-jalan.png')],
        ])->assertSessionHasNoErrors();
        $attachment = SapDocumentAttachment::query()->sole();

        $this->from(route('ready-to-receive.show', $purchaseOrder))->actingAs($otherUser)
            ->post(route('ready-to-receive.attachments.store', $purchaseOrder), [
                'goods_receipt_id' => $goodsReceipt->id,
                'images' => [$this->fakeImage('foto-lain.png')],
            ])->assertSessionHasErrors('goods_receipt_id');
        $this->assertSame(1, SapDocumentAttachment::query()->count());

        $response = $this->from(route('ready-to-receive.show', $purchaseOrder))->actingAs($otherUser)
            ->post(route('ready-to-receive.receive', $purchaseOrder), $payload);

        $response->assertSessionHasErrors(['lines' => 'Purchase Order sudah memiliki Goods Receipt PO dan tidak dapat diproses kembali melalui portal.'])
            ->assertSessionMissing('status');
        $this->assertCount(1, collect(Http::recorded())->filter(fn (array $exchange): bool => $exchange[0]->method() === 'POST'
            && $exchange[0]->url() === 'https://sap.test/b1s/v2/PurchaseDeliveryNotes'));
        $this->assertSame($sender->id, SapDocument::query()->where('document_type', 'GOODS_RECEIPT_PO')->sole()->web_created_by);
        $this->withoutVite()->actingAs($otherUser)->get(route('ready-to-receive.show', $purchaseOrder))
            ->assertOk()
            ->assertSee('data-goods-receipt-hidden', false)
            ->assertDontSee('260003001')
            ->assertDontSee('surat-jalan.png');
        $this->actingAs($otherUser)->get(route('document-attachments.show', $attachment))->assertForbidden();
        $this->withoutVite()->actingAs($sender)->get(route('ready-to-receive.show', $purchaseOrder))
            ->assertOk()
            ->assertSee('260003001')
            ->assertSee('surat-jalan.png');
    }

    public function test_goods_receipt_rejects_quantity_above_live_po_open_quantity(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap();

        $response = $this->from(route('ready-to-receive.show', $purchaseOrder))
            ->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [['line_num' => 0, 'quantity' => 3]],
            ]);

        $response
            ->assertRedirect(route('ready-to-receive.show', $purchaseOrder))
            ->assertSessionHasErrors('lines.0.quantity');
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://sap.test/b1s/v2/PurchaseDeliveryNotes');
        $this->assertDatabaseCount('sap_commands', 0);
        $this->assertDatabaseCount('sap_document_relations', 0);
    }

    public function test_goods_receipt_is_rejected_when_sap_already_has_a_grpo_for_the_purchase_order(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap(hasExistingGoodsReceipt: true);

        $response = $this->from(route('ready-to-receive.show', $purchaseOrder))
            ->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [['line_num' => 0, 'quantity' => 2]],
            ]);

        $response
            ->assertRedirect(route('ready-to-receive.show', $purchaseOrder))
            ->assertSessionHasErrors('lines');
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://sap.test/b1s/v2/PurchaseDeliveryNotes');
        $this->assertDatabaseCount('sap_commands', 0);
    }

    #[DataProvider('purchaseOrderAuthorizationStatusesHeldBackFromReceipt')]
    public function test_goods_receipt_is_not_posted_when_the_live_po_authorization_status_is_not_allowed(?string $authorizationStatus, string $expectedReason): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap(authorizationStatus: $authorizationStatus);

        $response = $this->from(route('ready-to-receive.show', $purchaseOrder))
            ->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [['line_num' => 0, 'quantity' => 2]],
            ]);

        $response->assertRedirect(route('ready-to-receive.show', $purchaseOrder))->assertSessionHasErrors('lines');
        $this->assertStringContainsString($expectedReason, $response->baseResponse->getSession()->get('errors')->getBag('default')->first('lines'));
        $this->assertNoGoodsReceiptWasPosted();
        $this->assertDatabaseCount('sap_commands', 0);
        $this->assertDatabaseCount('sap_document_relations', 0);
    }

    /** @return array<string, array{?string, string}> */
    public static function purchaseOrderAuthorizationStatusesHeldBackFromReceipt(): array
    {
        return [
            'without approval' => ['dasWithout', 'PO tanpa proses approval di SAP (dasWithout)'],
            'pending' => ['dasPending', 'masih menunggu approval'],
            'rejected' => ['dasRejected', 'ditolak di SAP'],
            'cancelled' => ['dasCancelled', 'dibatalkan di SAP'],
            'unknown value' => ['dasSomethingNew', 'tidak dikenal portal'],
            'missing value' => [null, 'tidak terbaca dari SAP'],
        ];
    }

    #[DataProvider('purchaseOrderAuthorizationStatusesAllowedForReceipt')]
    public function test_goods_receipt_is_posted_for_the_allowed_po_authorization_statuses(string $authorizationStatus): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap(authorizationStatus: $authorizationStatus);

        $this->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [['line_num' => 0, 'quantity' => 2]],
            ])
            ->assertSessionHasNoErrors();

        $this->assertCount(1, collect(Http::recorded())->filter(
            fn (array $exchange): bool => $exchange[0]->method() === 'POST'
                && $exchange[0]->url() === 'https://sap.test/b1s/v2/PurchaseDeliveryNotes',
        ));
    }

    /** @return array<string, array{string}> */
    public static function purchaseOrderAuthorizationStatusesAllowedForReceipt(): array
    {
        return [
            'generated (WddStatus P)' => ['dasGenerated'],
            'approved (WddStatus Y)' => ['dasApproved'],
            'generated by authorizer (WddStatus A)' => ['dasGeneratedbyAuthorizer'],
        ];
    }

    public function test_sap_rejection_because_the_po_is_awaiting_approval_is_explained_and_never_retried(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        // Observed on IA PO 260002328 and DUMMY_TEST PO 250000625 (both dasApproved): SAP answers -5002 although the
        // payload is the same one that SAP accepts for a dasGenerated PO.
        $sapMessage = "[DocumentLines.BaseEntry][line: 1] , 'You cannot create documents based on documents awaiting approval; document No.: 260001614'";
        $this->fakeSap(authorizationStatus: 'dasApproved', goodsReceiptRejection: $sapMessage);

        $response = $this->from(route('ready-to-receive.show', $purchaseOrder))
            ->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [['line_num' => 0, 'quantity' => 2]],
            ]);

        $response->assertRedirect(route('ready-to-receive.show', $purchaseOrder))->assertSessionHasErrors('sap');
        $message = $response->baseResponse->getSession()->get('errors')->getBag('default')->first('sap');
        $this->assertStringContainsString('masih dianggap menunggu approval', $message);
        $this->assertStringContainsString('tidak dikirim ulang otomatis', $message);
        $this->assertStringContainsString('draft approval PO', $message);
        $this->assertStringContainsString($sapMessage, $message);
        $posts = collect(Http::recorded())->filter(fn (array $exchange): bool => $exchange[0]->method() === 'POST'
            && $exchange[0]->url() === 'https://sap.test/b1s/v2/PurchaseDeliveryNotes');
        $this->assertCount(1, $posts, 'A definite SAP rejection must not be retried automatically.');
        $this->assertDatabaseHas('sap_commands', ['command_type' => 'CREATE_GOODS_RECEIPT_PO', 'status' => 'SAP_ERROR']);
        $this->assertDatabaseCount('sap_document_relations', 0);
        $this->assertSame(0, SapDocument::query()->where('document_type', 'GOODS_RECEIPT_PO')->count());
        $this->assertSame('OPEN', $purchaseOrder->refresh()->sap_business_status->value);
    }

    public function test_other_sap_rejections_keep_the_plain_sap_message(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap(goodsReceiptRejection: 'Quantity falls below open quantity');

        $response = $this->from(route('ready-to-receive.show', $purchaseOrder))
            ->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [['line_num' => 0, 'quantity' => 2]],
            ]);

        $response->assertSessionHasErrors('sap');
        $message = $response->baseResponse->getSession()->get('errors')->getBag('default')->first('sap');
        $this->assertSame('SAP menolak GRPO: Quantity falls below open quantity', $message);
    }

    public function test_a_grpo_that_could_not_get_a_sap_session_is_reported_as_not_sent(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap(sessionExpiresOnPost: true);

        $response = $this->from(route('ready-to-receive.show', $purchaseOrder))
            ->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [['line_num' => 0, 'quantity' => 2]],
            ]);

        $response->assertSessionHasErrors('sap');
        $message = $response->baseResponse->getSession()->get('errors')->getBag('default')->first('sap');
        $this->assertStringContainsString('GRPO belum dikirim ke SAP', $message);
        $command = SapCommand::query()->where('command_type', 'CREATE_GOODS_RECEIPT_PO')->sole();
        $this->assertSame('SAP_ERROR', $command->status->value);
        $this->assertStringContainsString('belum dikirim ke SAP', $command->last_error);
    }

    #[DataProvider('backdatedReceiptDates')]
    public function test_a_backdated_receipt_date_is_sent_as_the_posting_due_and_document_date_of_the_grpo(string $receiptDate): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap();

        $this->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => $receiptDate,
                'lines' => [['line_num' => 0, 'quantity' => 2]],
            ])
            ->assertSessionHasNoErrors();

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://sap.test/b1s/v2/PurchaseDeliveryNotes'
            && $request['DocDate'] === $receiptDate
            && $request['TaxDate'] === $receiptDate
            && $request['DocDueDate'] === $receiptDate
            && $request['DocumentLines'][0]['BaseEntry'] === 500);
        Http::assertNotSent(fn (Request $request): bool => in_array($request->method(), ['PATCH', 'PUT'], true));
        $goodsReceipt = SapDocument::query()->where('document_type', 'GOODS_RECEIPT_PO')->sole();
        $this->assertSame($receiptDate, data_get($goodsReceipt->normalized_data, 'receipt_date'));
    }

    /** @return array<string, array{string}> Decision 2026-11-12: no limit on how far back the receipt date may go. */
    public static function backdatedReceiptDates(): array
    {
        return [
            'yesterday' => ['2026-10-27'],
            'some months ago' => ['2026-06-15'],
            'the previous year' => ['2025-01-01'],
        ];
    }

    public function test_a_receipt_date_in_the_future_is_rejected_before_sap_is_called(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap();

        $this->from(route('ready-to-receive.show', $purchaseOrder))->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-29',
                'lines' => [['line_num' => 0, 'quantity' => 2]],
            ])
            ->assertSessionHasErrors(['receipt_date' => 'Tanggal penerimaan tidak boleh melewati hari ini.']);

        $this->assertNoGoodsReceiptWasPosted();
    }

    public function test_a_closed_posting_period_is_explained_and_the_backdated_receipt_is_neither_moved_nor_resent(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap(goodsReceiptRejection: 'Posting period locked; specify an alternative date');

        $response = $this->from(route('ready-to-receive.show', $purchaseOrder))->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2025-01-01',
                'lines' => [['line_num' => 0, 'quantity' => 2]],
            ]);

        $response->assertRedirect(route('ready-to-receive.show', $purchaseOrder))->assertSessionHasErrors('sap');
        $message = $response->baseResponse->getSession()->get('errors')->getBag('default')->first('sap');
        $this->assertStringContainsString('Periode posting SAP untuk tanggal transaksi ini tertutup, terkunci, atau belum tersedia.', $message);
        $this->assertStringContainsString('Tanggal penerimaan tidak diubah dan GRPO tidak dikirim ulang otomatis.', $message);
        $this->assertStringContainsString('Posting period locked; specify an alternative date', $message);
        $this->assertSame('2025-01-01', session()->getOldInput('receipt_date'));
        $posts = collect(Http::recorded())->filter(fn (array $exchange): bool => $exchange[0]->method() === 'POST'
            && $exchange[0]->url() === 'https://sap.test/b1s/v2/PurchaseDeliveryNotes');
        $this->assertCount(1, $posts);
        $this->assertSame('2025-01-01', $posts->first()[0]['DocDate']);
        $command = SapCommand::query()->sole();
        $this->assertSame('SAP_ERROR', $command->status->value);
        $this->assertSame('2025-01-01', $command->request_payload['DocDate']);
        $this->assertSame(0, SapDocument::query()->where('document_type', 'GOODS_RECEIPT_PO')->count());
    }

    public function test_goods_receipt_is_not_posted_when_the_live_po_cannot_be_read(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap(purchaseOrderFails: true);

        $this->from(route('ready-to-receive.show', $purchaseOrder))
            ->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [['line_num' => 0, 'quantity' => 2]],
            ])
            ->assertSessionHasErrors('sap');

        $this->assertNoGoodsReceiptWasPosted();
        $this->assertDatabaseCount('sap_commands', 0);
    }

    public function test_serial_managed_tire_posts_one_complete_serial_record_per_received_unit(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap(serialItem: true);

        $response = $this->from(route('ready-to-receive.show', $purchaseOrder))
            ->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [[
                    'line_num' => 0,
                    'quantity' => 2,
                    'serial_numbers' => [
                        [
                            'manufacturer_serial_number' => 'MFR-BAN-001',
                            'internal_serial_number' => 'BAN-001',
                            'lot_number' => 'LOT-01',
                            'expiry_date' => '2031-10-28',
                            'manufacture_date' => '2026-10-01',
                            'reception_date' => '2026-10-28',
                            'location' => 'Rak Ban A',
                            'notes' => 'Ban depan',
                        ],
                        [
                            'manufacturer_serial_number' => 'MFR-BAN-002',
                            'internal_serial_number' => 'BAN-002',
                            'lot_number' => 'LOT-01',
                        ],
                    ],
                ]],
            ]);

        $response->assertSessionHasNoErrors();
        Http::assertSent(function (Request $request): bool {
            if ($request->method() !== 'POST' || $request->url() !== 'https://sap.test/b1s/v2/PurchaseDeliveryNotes') {
                return false;
            }

            return $request['DocumentLines'][0]['SerialNumbers'] === [
                [
                    'Quantity' => 1,
                    'ManufacturerSerialNumber' => 'MFR-BAN-001',
                    'InternalSerialNumber' => 'BAN-001',
                    'BatchID' => 'LOT-01',
                    'ExpiryDate' => '2031-10-28',
                    'ManufactureDate' => '2026-10-01',
                    'ReceptionDate' => '2026-10-28',
                    'Location' => 'Rak Ban A',
                    'Notes' => 'Ban depan',
                ],
                [
                    'Quantity' => 1,
                    'ManufacturerSerialNumber' => 'MFR-BAN-002',
                    'InternalSerialNumber' => 'BAN-002',
                    'BatchID' => 'LOT-01',
                ],
            ];
        });
        $goodsReceipt = SapDocument::query()->where('document_type', 'GOODS_RECEIPT_PO')->sole();
        $this->assertSame('internal_serial_number', data_get($goodsReceipt->normalized_data, 'lines.0.serial_unique_field'));
        $this->assertSame('BAN-001', data_get($goodsReceipt->normalized_data, 'lines.0.serial_numbers.0.internal_serial_number'));
        $this->assertNull(data_get($goodsReceipt->normalized_data, 'lines.0.serial_numbers.1.expiry_date'));
    }

    public function test_serial_managed_tire_is_not_posted_when_serial_numbers_are_missing(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap(serialItem: true);

        $response = $this->from(route('ready-to-receive.show', $purchaseOrder))
            ->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [['line_num' => 0, 'quantity' => 2]],
            ]);

        $response
            ->assertRedirect(route('ready-to-receive.show', $purchaseOrder))
            ->assertSessionHasErrors('lines.0.serial_numbers');
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://sap.test/b1s/v2/PurchaseDeliveryNotes');
        $this->assertDatabaseCount('sap_commands', 0);
    }

    public function test_non_serial_tire_is_posted_by_quantity_without_serial_numbers(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap(nonSerialTire: true);

        $this->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [['line_num' => 0, 'quantity' => 2]],
            ])
            ->assertSessionHasNoErrors();

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://sap.test/b1s/v2/PurchaseDeliveryNotes'
            && (float) $request['DocumentLines'][0]['Quantity'] === 2.0
            && ! array_key_exists('SerialNumbers', $request['DocumentLines'][0]));
        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/CompanyService_GetAdminInfo'));
        $goodsReceipt = SapDocument::query()->where('document_type', 'GOODS_RECEIPT_PO')->sole();
        $this->assertSame('BAN', data_get($goodsReceipt->normalized_data, 'lines.0.item_group_name'));
        $this->assertFalse(data_get($goodsReceipt->normalized_data, 'lines.0.manages_serial_numbers'));
        $this->assertSame([], data_get($goodsReceipt->normalized_data, 'lines.0.serial_numbers'));
        $this->assertNull(data_get($goodsReceipt->normalized_data, 'lines.0.serial_unique_field'));
        $this->assertDatabaseHas('sap_commands', ['command_type' => 'CREATE_GOODS_RECEIPT_PO', 'status' => 'IN_SYNC']);
    }

    public function test_non_serial_tire_rejects_serial_numbers_that_sap_does_not_manage(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap(nonSerialTire: true);

        $this->from(route('ready-to-receive.show', $purchaseOrder))
            ->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [[
                    'line_num' => 0,
                    'quantity' => 2,
                    'serial_numbers' => [['internal_serial_number' => 'BAN-001'], ['internal_serial_number' => 'BAN-002']],
                ]],
            ])
            ->assertSessionHasErrors('lines.0.serial_numbers');

        $this->assertNoGoodsReceiptWasPosted();
    }

    /** @param array<string, mixed> $itemMasterOverrides */
    #[DataProvider('unsupportedTireSerialConfigurations')]
    public function test_tire_with_serial_configuration_not_decided_by_business_is_not_posted(array $itemMasterOverrides): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap(nonSerialTire: true, itemMasterOverrides: $itemMasterOverrides);

        $this->from(route('ready-to-receive.show', $purchaseOrder))
            ->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [['line_num' => 0, 'quantity' => 2]],
            ])
            ->assertSessionHasErrors('lines.0.serial_numbers');

        $this->assertNoGoodsReceiptWasPosted();
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function unsupportedTireSerialConfigurations(): array
    {
        return [
            'serial managed on release only' => [['ManageSerialNumbers' => 'tYES', 'SRIAndBatchManageMethod' => 'bomm_OnReleaseOnly']],
            'serial flag unreadable' => [['ManageSerialNumbers' => null]],
            'serial managed without method' => [['ManageSerialNumbers' => 'tYES', 'SRIAndBatchManageMethod' => null]],
            'serial managed with an unknown method' => [['ManageSerialNumbers' => 'tYES', 'SRIAndBatchManageMethod' => 'bomm_FutureMethod']],
        ];
    }

    public function test_release_only_serial_method_is_not_posted_when_the_item_group_cannot_be_read(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap(
            nonSerialTire: true,
            itemMasterOverrides: ['ManageSerialNumbers' => 'tYES', 'SRIAndBatchManageMethod' => 'bomm_OnReleaseOnly'],
            groupName: '',
        );

        $this->from(route('ready-to-receive.show', $purchaseOrder))
            ->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [['line_num' => 0, 'quantity' => 2]],
            ])
            ->assertSessionHasErrors('lines.0.serial_numbers');

        $this->assertNoGoodsReceiptWasPosted();
    }

    public function test_item_with_an_unknown_serial_method_is_not_posted_even_outside_the_tire_group(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap(itemMasterOverrides: ['ManageSerialNumbers' => 'tYES', 'SRIAndBatchManageMethod' => 'bomm_FutureMethod']);

        $this->from(route('ready-to-receive.show', $purchaseOrder))
            ->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [['line_num' => 0, 'quantity' => 2]],
            ])
            ->assertSessionHasErrors('lines.0.serial_numbers');

        $this->assertNoGoodsReceiptWasPosted();
    }

    public function test_non_tire_item_with_release_only_serial_method_keeps_the_existing_no_serial_receipt(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap(itemMasterOverrides: ['ManageSerialNumbers' => 'tYES', 'SRIAndBatchManageMethod' => 'bomm_OnReleaseOnly']);

        $this->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [['line_num' => 0, 'quantity' => 2]],
            ])
            ->assertSessionHasNoErrors();

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://sap.test/b1s/v2/PurchaseDeliveryNotes'
            && ! array_key_exists('SerialNumbers', $request['DocumentLines'][0]));
    }

    public function test_item_with_unreadable_serial_flag_is_not_posted_even_outside_the_tire_group(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap(itemMasterOverrides: ['ManageSerialNumbers' => null]);

        $this->from(route('ready-to-receive.show', $purchaseOrder))
            ->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [['line_num' => 0, 'quantity' => 2]],
            ])
            ->assertSessionHasErrors('lines.0.serial_numbers');

        $this->assertNoGoodsReceiptWasPosted();
    }

    public function test_tire_is_not_posted_when_item_master_cannot_be_read(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap(nonSerialTire: true, itemMasterMissing: true);

        $this->from(route('ready-to-receive.show', $purchaseOrder))
            ->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [['line_num' => 0, 'quantity' => 2]],
            ])
            ->assertSessionHasErrors('lines.0.line_num');

        $this->assertNoGoodsReceiptWasPosted();
    }

    public function test_tire_is_not_posted_when_item_master_request_fails(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap(nonSerialTire: true, itemMasterFails: true);

        $this->from(route('ready-to-receive.show', $purchaseOrder))
            ->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [['line_num' => 0, 'quantity' => 2]],
            ])
            ->assertSessionHasErrors('sap');

        $this->assertNoGoodsReceiptWasPosted();
    }

    public function test_serial_managed_tire_requires_a_whole_quantity(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap(serialItem: true);

        $this->from(route('ready-to-receive.show', $purchaseOrder))
            ->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [['line_num' => 0, 'quantity' => 1.5, 'serial_numbers' => [['internal_serial_number' => 'BAN-001']]]],
            ])
            ->assertSessionHasErrors('lines.0.quantity');

        $this->assertNoGoodsReceiptWasPosted();
    }

    public function test_serial_managed_tire_requires_one_serial_per_received_unit(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap(serialItem: true);

        $this->from(route('ready-to-receive.show', $purchaseOrder))
            ->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [['line_num' => 0, 'quantity' => 2, 'serial_numbers' => [['internal_serial_number' => 'BAN-001']]]],
            ])
            ->assertSessionHasErrors('lines.0.serial_numbers');

        $this->assertNoGoodsReceiptWasPosted();
    }

    public function test_serial_grpo_can_continue_when_unique_serial_configuration_is_temporarily_unavailable(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap(serialItem: true, serialConfigFails: true);

        $response = $this->from(route('ready-to-receive.show', $purchaseOrder))
            ->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [[
                    'line_num' => 0,
                    'quantity' => 2,
                    'serial_numbers' => [
                        ['internal_serial_number' => 'BAN-FALLBACK-001'],
                        ['internal_serial_number' => 'BAN-FALLBACK-002'],
                    ],
                ]],
            ]);

        $response->assertSessionHasNoErrors();
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://sap.test/b1s/v2/PurchaseDeliveryNotes');
        $goodsReceipt = SapDocument::query()->where('document_type', 'GOODS_RECEIPT_PO')->sole();
        $this->assertSame('none', data_get($goodsReceipt->normalized_data, 'lines.0.serial_unique_field'));
    }

    public function test_goods_receipt_rejects_serial_number_longer_than_sap_limit(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        Http::preventStrayRequests();

        $response = $this->from(route('ready-to-receive.show', $purchaseOrder))
            ->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [[
                    'line_num' => 0,
                    'quantity' => 1,
                    'serial_numbers' => [[
                        'internal_serial_number' => str_repeat('A', 33),
                    ]],
                ]],
            ]);

        $response
            ->assertRedirect(route('ready-to-receive.show', $purchaseOrder))
            ->assertSessionHasErrors('lines.0.serial_numbers.0.internal_serial_number');
        Http::assertNothingSent();
    }

    public function test_goods_receipt_requires_the_company_unique_serial_field(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap(serialItem: true);

        $response = $this->from(route('ready-to-receive.show', $purchaseOrder))
            ->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [[
                    'line_num' => 0,
                    'quantity' => 2,
                    'serial_numbers' => [
                        ['manufacturer_serial_number' => 'MFR-001'],
                        ['manufacturer_serial_number' => 'MFR-002'],
                    ],
                ]],
            ]);

        $response
            ->assertRedirect(route('ready-to-receive.show', $purchaseOrder))
            ->assertSessionHasErrors('lines.0.serial_numbers.0.internal_serial_number');
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://sap.test/b1s/v2/PurchaseDeliveryNotes');
        $this->assertDatabaseCount('sap_commands', 0);
    }

    public function test_goods_receipt_rejects_duplicate_company_unique_serial_numbers(): void
    {
        [$user, $purchaseOrder] = $this->operationalContext();
        $this->fakeSap(serialItem: true);

        $response = $this->from(route('ready-to-receive.show', $purchaseOrder))
            ->actingAs($user)
            ->post(route('ready-to-receive.receive', $purchaseOrder), [
                'receipt_date' => '2026-10-28',
                'lines' => [[
                    'line_num' => 0,
                    'quantity' => 2,
                    'serial_numbers' => [
                        ['internal_serial_number' => 'BAN-001'],
                        ['internal_serial_number' => 'ban-001'],
                    ],
                ]],
            ]);

        $response
            ->assertRedirect(route('ready-to-receive.show', $purchaseOrder))
            ->assertSessionHasErrors('lines.0.serial_numbers');
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://sap.test/b1s/v2/PurchaseDeliveryNotes');
        $this->assertDatabaseCount('sap_commands', 0);
    }

    private function assertNoGoodsReceiptWasPosted(): void
    {
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://sap.test/b1s/v2/PurchaseDeliveryNotes');
        $this->assertDatabaseCount('sap_commands', 0);
    }

    /** @return array{User, SapDocument} */
    private function operationalContext(): array
    {
        $pool = ControlPool::query()->create(['code' => 'DUMAI', 'name' => 'Dumai', 'is_active' => true]);
        $department = ControlDepartment::query()->create([
            'pool_id' => $pool->id,
            'external_id' => 'tsp-dumai',
            'code' => 'TSP',
            'name' => 'Transport',
            'is_active' => true,
        ]);
        $user = User::factory()->create(['role' => UserRole::AdminOperational]);
        UserOperationalProfile::query()->create([
            'user_id' => $user->id,
            'pool_id' => $pool->id,
            'department_id' => $department->id,
            'warehouse_code' => 'DMI-01',
        ]);
        $purchaseOrder = SapDocument::factory()->create([
            'company_db' => 'TEST_DB',
            'pool_id' => $pool->id,
            'department_id' => $department->id,
            'sap_doc_entry' => 500,
            'sap_doc_num' => '260001614',
            'normalized_data' => [
                'warehouse_code' => 'DMI-01',
                'progress_status' => 'READY_FOR_GRPO',
                'vendor_name' => 'Sekawan, CV',
                'lines' => [[
                    'LineNum' => 0,
                    'ItemCode' => 'I02042',
                    'ItemDescription' => 'Baterai Yuasa NS 70',
                    'Quantity' => 2,
                    'RemainingOpenQuantity' => 2,
                    'WarehouseCode' => 'DMI-01',
                    'CostingCode3' => 'BK8815FG',
                ]],
            ],
        ]);

        return [$user, $purchaseOrder];
    }

    /** @param array<string, mixed> $itemMasterOverrides */
    private function fakeSap(
        bool $hasExistingGoodsReceipt = false,
        bool $serialItem = false,
        bool $serialConfigFails = false,
        bool $nonSerialTire = false,
        bool $itemMasterMissing = false,
        bool $itemMasterFails = false,
        array $itemMasterOverrides = [],
        ?string $groupName = null,
        ?string $authorizationStatus = 'dasGenerated',
        bool $purchaseOrderFails = false,
        ?string $goodsReceiptRejection = null,
        bool $sessionExpiresOnPost = false,
    ): void {
        $loginFails = false;
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($hasExistingGoodsReceipt, $serialItem, $serialConfigFails, $nonSerialTire, $itemMasterMissing, $itemMasterFails, $itemMasterOverrides, $groupName, $authorizationStatus, $purchaseOrderFails, $goodsReceiptRejection, $sessionExpiresOnPost, &$loginFails) {
            $isTire = $serialItem || $nonSerialTire;
            $itemCode = $serialItem ? 'I00084' : ($nonSerialTire ? 'I00090' : 'I02042');
            $itemName = $serialItem ? 'Ban Baru Bridgestone' : ($nonSerialTire ? 'Selendang Ban' : 'Baterai Yuasa NS 70');
            $url = urldecode($request->url());

            if (str_ends_with($url, '/Login')) {
                return $loginFails
                    ? Http::response(['error' => ['code' => -304, 'message' => ['value' => 'Service Layer is busy']]], 500)
                    : Http::response(['SessionId' => 'session-1']);
            }

            if (str_ends_with($url, '/$metadata')) {
                return Http::response('<Schema><EntityType Name="Document"><Property Name="U_UserWebSAP" Type="Edm.String" /></EntityType><EntityContainer><EntitySet EntityType="SAPB1.Document" Name="PurchaseDeliveryNotes" /></EntityContainer></Schema>');
            }

            if (str_ends_with($url, '/PurchaseOrders(500)')) {
                if ($purchaseOrderFails) {
                    return Http::response(['error' => ['message' => ['value' => 'Service Layer unavailable']]], 503);
                }

                return Http::response([
                    'DocEntry' => 500,
                    'DocNum' => 260001614,
                    'CardCode' => 'S00682',
                    'CardName' => 'Sekawan, CV',
                    'Cancelled' => 'tNO',
                    'DocumentStatus' => 'bost_Open',
                    'AuthorizationStatus' => $authorizationStatus,
                    'DocumentLines' => [[
                        'LineNum' => 0,
                        'LineStatus' => 'bost_Open',
                        'ItemCode' => $itemCode,
                        'ItemDescription' => $itemName,
                        'Quantity' => 2,
                        'RemainingOpenQuantity' => 2,
                        'WarehouseCode' => 'DMI-01',
                        'CostingCode3' => 'BK8815FG',
                    ]],
                ]);
            }

            if (str_contains($url, '/Items?')) {
                if ($itemMasterFails) {
                    return Http::response(['error' => ['message' => ['value' => 'Items unavailable']]], 503);
                }

                if ($itemMasterMissing) {
                    return Http::response(['value' => []]);
                }

                return Http::response(['value' => [[
                    'ItemCode' => $itemCode,
                    'ItemName' => $itemName,
                    'InventoryUOM' => 'PCS',
                    'ItemsGroupCode' => $isTire ? 200 : 100,
                    'InventoryItem' => 'tYES',
                    'PurchaseItem' => 'tYES',
                    'ManageSerialNumbers' => $serialItem ? 'tYES' : 'tNO',
                    'SRIAndBatchManageMethod' => 'bomm_OnEveryTransaction',
                    'Frozen' => 'tNO',
                    ...$itemMasterOverrides,
                ]]]);
            }

            if (str_contains($url, '/ItemGroups?')) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

                return Http::response(['value' => (int) ($query['$skip'] ?? 0) === 0
                    ? [['Number' => $isTire ? 200 : 100, 'GroupName' => $groupName ?? ($isTire ? 'BAN' : 'SPAREPART')]]
                    : []]);
            }

            if (in_array($request->method(), ['GET', 'POST'], true) && str_ends_with($url, '/CompanyService_GetAdminInfo')) {
                if ($serialConfigFails) {
                    return Http::response(['error' => ['message' => ['value' => 'AdminInfo unavailable']]], 503);
                }

                return Http::response(['AdminInfo' => ['UniqueSerialNo' => 'usn_SerialNumber']]);
            }

            if (str_contains($url, '$crossjoin(PurchaseDeliveryNotes,PurchaseDeliveryNotes/DocumentLines)')) {
                return Http::response(['value' => $hasExistingGoodsReceipt ? [[
                    'PurchaseDeliveryNotes' => [
                        'DocEntry' => 501,
                        'DocNum' => 260003001,
                        'Cancelled' => 'tNO',
                    ],
                    'PurchaseDeliveryNotes/DocumentLines' => [
                        'BaseType' => 22,
                        'BaseEntry' => 500,
                        'BaseLine' => 0,
                    ],
                ]] : []]);
            }

            if ($request->method() === 'POST' && str_ends_with($url, '/PurchaseDeliveryNotes')) {
                if ($sessionExpiresOnPost) {
                    // SAP refuses the session without processing the POST, and the login that would replace it fails.
                    $loginFails = true;

                    return Http::response(['error' => ['code' => 301, 'message' => ['value' => 'Invalid session.']]], 401);
                }

                if ($goodsReceiptRejection !== null) {
                    return Http::response(['error' => ['code' => -5002, 'message' => ['value' => $goodsReceiptRejection]]], 400);
                }

                return Http::response([
                    'DocEntry' => 501,
                    'DocNum' => 260003001,
                ], 201);
            }

            return Http::response([], 404);
        });
    }

    private function purchaseRequestChain(SapDocument $purchaseOrder): SapDocument
    {
        $purchaseRequest = SapDocument::factory()->create([
            'company_db' => 'TEST_DB',
            'pool_id' => $purchaseOrder->pool_id,
            'department_id' => $purchaseOrder->department_id,
            'document_type' => 'PURCHASE_REQUEST',
            'sap_entity' => 'PurchaseRequests',
            'sap_doc_entry' => 300,
            'normalized_data' => ['progress_status' => 'READY_FOR_GRPO', 'warehouse_code' => 'DMI-01'],
        ]);
        $purchaseQuotation = SapDocument::factory()->create([
            'company_db' => 'TEST_DB',
            'pool_id' => $purchaseOrder->pool_id,
            'department_id' => $purchaseOrder->department_id,
            'document_type' => 'PURCHASE_QUOTATION',
            'sap_entity' => 'PurchaseQuotations',
            'sap_doc_entry' => 400,
        ]);
        SapDocumentRelation::query()->create([
            'parent_document_id' => $purchaseRequest->id,
            'child_document_id' => $purchaseQuotation->id,
            'relation_type' => 'PURCHASE_QUOTATION',
        ]);
        SapDocumentRelation::query()->create([
            'parent_document_id' => $purchaseQuotation->id,
            'child_document_id' => $purchaseOrder->id,
            'relation_type' => 'PURCHASE_ORDER',
        ]);

        return $purchaseRequest;
    }

    private function fakeImage(string $name, ?int $reportedKilobytes = null): UploadedFile
    {
        $onePixelPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
        $image = UploadedFile::fake()->createWithContent($name, $onePixelPng ?: '');

        return $reportedKilobytes === null ? $image : $image->size($reportedKilobytes);
    }
}
