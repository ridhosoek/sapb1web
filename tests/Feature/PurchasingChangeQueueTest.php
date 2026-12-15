<?php

namespace Tests\Feature;

use App\Application\Purchasing\SyncPurchaseRequestProgress;
use App\Domain\Sap\Enums\BusinessStatus;
use App\Domain\Sap\Enums\ChangeEventStatus;
use App\Domain\Sap\Enums\IntegrationStatus;
use App\Integration\Sap\Documents\PurchasingChangeQueueGateway;
use App\Integration\Sap\SapCompanyContext;
use App\Models\SapChangeEvent;
use App\Models\SapDocument;
use App\Models\SapDocumentRelation;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule as ScheduleFacade;
use Tests\TestCase;
use UnexpectedValueException;

/** TD-15: purchase progress driven by the SAP change queue @ZWEBSYNCQ. SAP is always faked. */
class PurchasingChangeQueueTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @var list<array<string, mixed>> rows the fake queue returns */
    private array $queueRows = [];

    private bool $queueFails = false;

    /** @var array<string, array<string, mixed>> documents the fake SAP returns for `Entity(DocEntry)` */
    private array $documents = [];

    /** @var array<string, array<int, list<array<string, mixed>>>> base-document lookups per entity and BaseEntry */
    private array $basedOn = [];

    /** @var list<string> `Entity(DocEntry)` reads that answer with a Service Layer error */
    private array $failingDocuments = [];

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('sap.base_url', 'https://sap.test/b1s/v2');
        config()->set('sap.company_db', 'TEST_DB');
        config()->set('sap.company_databases', ['TEST_DB']);
        config()->set('sap.username', 'manager');
        config()->set('sap.password', 'secret');
        config()->set('sap.session.cache_store', 'array');
        config()->set('sap.object_types.purchase_request', 1470000113);
        config()->set('sap.object_types.purchase_quotation', 540000006);
        config()->set('sap.object_types.purchase_order', 22);
        config()->set('sap.object_types.goods_receipt', 20);
        config()->set('sap.goods_receipt.partial_receipts_enabled', false);
        config()->set('sap.purchasing_change_queue.companies', ['TEST_DB']);
        config()->set('sap.purchasing_change_queue.entity', '/U_ZWEBSYNCQ');
        config()->set('sap.purchasing_change_queue.overlap_minutes', 10);
        config()->set('sap.purchasing_change_queue.page_size', 100);
        config()->set('sap.purchasing_change_queue.max_attempts', 5);
        config()->set('sap.purchasing_change_queue.events_per_run', 200);
        $this->travelTo('2026-12-15 03:05:00');
    }

    public function test_new_quotation_event_records_the_quotation_and_advances_the_request(): void
    {
        $purchaseRequest = $this->purchaseRequest();
        $this->queueRows = [$this->queueRow('q-1', 540000006, 501, 'A', '2026-12-15 03:01:00.000')];
        $this->documents['PurchaseQuotations(501)'] = $this->sapDocument(501, [[1470000113, 1426]]);
        $this->basedOn['PurchaseQuotations'][1426] = [$this->baseRow('PurchaseQuotations', 501, 1470000113, 1426)];
        $this->fakeSap();

        $this->artisan('sap:purchasing-changes:pull', ['--company-db' => 'TEST_DB'])
            ->expectsOutputToContain('1 kejadian dibaca, 1 baru, 1 selesai')
            ->assertSuccessful();

        $purchaseQuotation = SapDocument::query()->where('sap_entity', 'PurchaseQuotations')->where('sap_doc_entry', 501)->sole();
        $this->assertSame('WAITING_PO', $purchaseRequest->refresh()->normalized_data['progress_status']);
        $this->assertSame(['26000501'], $purchaseRequest->normalized_data['purchase_quotation_doc_nums']);
        $this->assertDatabaseHas('sap_document_relations', [
            'parent_document_id' => $purchaseRequest->id,
            'child_document_id' => $purchaseQuotation->id,
            'relation_type' => 'PURCHASE_QUOTATION',
        ]);
        $event = SapChangeEvent::query()->sole();
        $this->assertSame(ChangeEventStatus::Done, $event->status);
        $this->assertSame([$purchaseRequest->id], $event->purchase_request_ids);
        $this->assertNotNull($event->processed_at);
        $this->assertSame('2026-12-15 03:01:00.000', $event->sap_created_at);
    }

    public function test_event_read_again_inside_the_overlap_window_is_stored_and_processed_once(): void
    {
        $this->purchaseRequest();
        $this->queueRows = [$this->queueRow('q-1', 540000006, 501, 'A', '2026-12-15 03:01:00.000')];
        $this->documents['PurchaseQuotations(501)'] = $this->sapDocument(501, [[1470000113, 1426]]);
        $this->basedOn['PurchaseQuotations'][1426] = [$this->baseRow('PurchaseQuotations', 501, 1470000113, 1426)];
        $this->fakeSap();

        $this->artisan('sap:purchasing-changes:pull', ['--company-db' => 'TEST_DB'])->assertSuccessful();
        $this->artisan('sap:purchasing-changes:pull', ['--company-db' => 'TEST_DB'])
            ->expectsOutputToContain('1 kejadian dibaca, 0 baru, 0 selesai')
            ->assertSuccessful();

        $this->assertDatabaseCount('sap_change_events', 1);
        $this->assertSame(1, $this->sapRequests(fn (string $url): bool => str_contains($url, '$crossjoin(PurchaseQuotations'))->count());
        $queueReads = $this->sapRequests(fn (string $url): bool => str_contains($url, '/U_ZWEBSYNCQ'))->values();
        $this->assertCount(2, $queueReads);
        // The second read starts the overlap window before the newest stored SAP time.
        $this->assertStringContainsString("U_CreatedAt ge '2026-12-15 02:51:00.000'", urldecode($queueReads[1]->url()));
    }

    public function test_goods_receipt_event_climbs_known_relations_without_reading_known_parents(): void
    {
        [$purchaseRequest] = $this->purchaseRequestWithQuotationAndOrder();
        $this->queueRows = [$this->queueRow('g-1', 20, 801, 'A', '2026-12-15 03:02:00.000')];
        $this->documents['PurchaseDeliveryNotes(801)'] = $this->sapDocument(801, [[22, 701]]);
        $this->basedOn['PurchaseQuotations'][1426] = [$this->baseRow('PurchaseQuotations', 501, 1470000113, 1426)];
        $this->basedOn['PurchaseOrders'][501] = [$this->baseRow('PurchaseOrders', 701, 540000006, 501)];
        $this->basedOn['PurchaseDeliveryNotes'][701] = [$this->baseRow('PurchaseDeliveryNotes', 801, 22, 701)];
        $this->fakeSap();

        $this->artisan('sap:purchasing-changes:pull', ['--company-db' => 'TEST_DB'])->assertSuccessful();

        $this->assertSame('FULLY_RECEIVED', $purchaseRequest->refresh()->normalized_data['progress_status']);
        $this->assertSame(ChangeEventStatus::Done, SapChangeEvent::query()->sole()->status);
        $this->assertSame(1, $this->sapRequests(fn (string $url): bool => str_ends_with($url, '/PurchaseDeliveryNotes(801)'))->count());
        $this->assertSame(0, $this->sapRequests(fn (string $url): bool => str_ends_with($url, '/PurchaseOrders(701)')
            || str_ends_with($url, '/PurchaseQuotations(501)'))->count());
    }

    public function test_purchase_order_copied_directly_from_the_request_finds_the_request(): void
    {
        $purchaseRequest = $this->purchaseRequest();
        $this->queueRows = [$this->queueRow('p-1', 22, 901, 'A', '2026-12-15 03:02:00.000')];
        $this->documents['PurchaseOrders(901)'] = $this->sapDocument(901, [[1470000113, 1426]]);
        $this->fakeSap();

        $this->artisan('sap:purchasing-changes:pull', ['--company-db' => 'TEST_DB'])->assertSuccessful();

        $event = SapChangeEvent::query()->sole();
        $this->assertSame(ChangeEventStatus::Done, $event->status);
        $this->assertSame([$purchaseRequest->id], $event->purchase_request_ids);
        $this->assertSame(1, $this->sapRequests(fn (string $url): bool => str_contains($url, '$crossjoin(PurchaseQuotations')
            && str_contains($url, 'BaseEntry eq 1426'))->count());
    }

    public function test_second_quotation_of_a_request_that_already_has_one_is_found(): void
    {
        $purchaseRequest = $this->purchaseRequest('WAITING_PO');
        $firstQuotation = $this->relatedDocument($purchaseRequest, 'PURCHASE_QUOTATION', 'PurchaseQuotations', 501);
        $this->queueRows = [$this->queueRow('q-2', 540000006, 502, 'A', '2026-12-15 03:02:00.000')];
        $this->documents['PurchaseQuotations(502)'] = $this->sapDocument(502, [[1470000113, 1426]]);
        $this->basedOn['PurchaseQuotations'][1426] = [
            $this->baseRow('PurchaseQuotations', 501, 1470000113, 1426),
            $this->baseRow('PurchaseQuotations', 502, 1470000113, 1426),
        ];
        $this->fakeSap();

        $this->artisan('sap:purchasing-changes:pull', ['--company-db' => 'TEST_DB'])->assertSuccessful();

        $secondQuotation = SapDocument::query()->where('sap_entity', 'PurchaseQuotations')->where('sap_doc_entry', 502)->sole();
        $this->assertDatabaseHas('sap_document_relations', [
            'parent_document_id' => $purchaseRequest->id,
            'child_document_id' => $secondQuotation->id,
            'relation_type' => 'PURCHASE_QUOTATION',
        ]);
        $this->assertSame(1, SapDocumentRelation::query()->where('child_document_id', $firstQuotation->id)->count());
        $this->assertSame(['26000501', '26000502'], $purchaseRequest->refresh()->normalized_data['purchase_quotation_doc_nums']);
        $this->assertSame(ChangeEventStatus::Done, SapChangeEvent::query()->sole()->status);
    }

    public function test_events_outside_the_portal_or_of_other_document_types_are_skipped(): void
    {
        $this->purchaseRequest();
        $this->queueRows = [
            $this->queueRow('q-x', 540000006, 601, 'A', '2026-12-15 03:01:00.000'),
            $this->queueRow('inv-1', 18, 77, 'A', '2026-12-15 03:02:00.000'),
        ];
        $this->documents['PurchaseQuotations(601)'] = $this->sapDocument(601, [[1470000113, 9999]]);
        $this->fakeSap();

        $this->artisan('sap:purchasing-changes:pull', ['--company-db' => 'TEST_DB'])->assertSuccessful();

        $this->assertDatabaseHas('sap_change_events', ['code' => 'q-x', 'status' => 'SKIPPED', 'skip_reason' => 'NOT_PORTAL_DOCUMENT']);
        $this->assertDatabaseHas('sap_change_events', ['code' => 'inv-1', 'status' => 'SKIPPED', 'skip_reason' => 'UNSUPPORTED_OBJECT_TYPE']);
        $this->assertSame(0, $this->sapRequests(fn (string $url): bool => str_contains($url, '$crossjoin'))->count());
    }

    public function test_three_events_of_the_same_request_check_it_once(): void
    {
        [$purchaseRequest] = $this->purchaseRequestWithQuotationAndOrder();
        $this->queueRows = [
            $this->queueRow('r-1', 1470000113, 1426, 'U', '2026-12-15 03:01:00.000'),
            $this->queueRow('q-1', 540000006, 501, 'U', '2026-12-15 03:01:30.000'),
            $this->queueRow('p-1', 22, 701, 'U', '2026-12-15 03:02:00.000'),
        ];
        $this->basedOn['PurchaseQuotations'][1426] = [$this->baseRow('PurchaseQuotations', 501, 1470000113, 1426)];
        $this->basedOn['PurchaseOrders'][501] = [$this->baseRow('PurchaseOrders', 701, 540000006, 501)];
        $this->fakeSap();

        $this->artisan('sap:purchasing-changes:pull', ['--company-db' => 'TEST_DB'])
            ->expectsOutputToContain('3 selesai, 0 dilewati, 0 gagal, 0 berhenti dicoba (DEAD), 1 PR diperiksa')
            ->assertSuccessful();

        $this->assertSame(1, $this->sapRequests(fn (string $url): bool => str_contains($url, '$crossjoin(PurchaseQuotations'))->count());
        $this->assertSame(3, SapChangeEvent::query()->where('status', ChangeEventStatus::Done)->count());
        $this->assertSame(0, $this->sapRequests(fn (string $url): bool => preg_match('#/(PurchaseQuotations|PurchaseOrders)\(\d+\)$#', $url) === 1)->count());
        $this->assertSame([$purchaseRequest->id], SapChangeEvent::query()->where('code', 'p-1')->sole()->purchase_request_ids);
    }

    public function test_failed_event_is_retried_each_cycle_and_becomes_dead_after_five_attempts(): void
    {
        $this->purchaseRequest();
        $this->queueRows = [$this->queueRow('q-1', 540000006, 501, 'A', '2026-12-15 03:01:00.000')];
        $this->failingDocuments = ['PurchaseQuotations(501)'];
        $this->fakeSap();
        Log::spy();

        $this->artisan('sap:purchasing-changes:pull', ['--company-db' => 'TEST_DB'])->assertSuccessful();

        $event = SapChangeEvent::query()->sole();
        $this->assertSame(ChangeEventStatus::Failed, $event->status);
        $this->assertSame(1, $event->attempts);
        $this->assertNotNull($event->last_error);

        foreach (range(2, 5) as $cycle) {
            $this->artisan('sap:purchasing-changes:pull', ['--company-db' => 'TEST_DB'])->assertSuccessful();
        }

        $event->refresh();
        $this->assertSame(ChangeEventStatus::Dead, $event->status);
        $this->assertSame(5, $event->attempts);
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message): bool => str_contains($message, 'gagal diproses 5 kali'))
            ->once();

        $this->artisan('sap:purchasing-changes:pull', ['--company-db' => 'TEST_DB'])->assertSuccessful();

        $this->assertSame(5, $this->sapRequests(fn (string $url): bool => str_ends_with($url, '/PurchaseQuotations(501)'))->count());
    }

    public function test_unreadable_queue_fails_the_command_stores_nothing_and_warns_once_an_hour(): void
    {
        $this->purchaseRequest();
        $this->queueFails = true;
        $this->fakeSap();
        Log::spy();

        $this->artisan('sap:purchasing-changes:pull', ['--company-db' => 'TEST_DB'])
            ->expectsOutputToContain('company TEST_DB tidak terbaca')
            ->assertFailed();
        $this->artisan('sap:purchasing-changes:pull', ['--company-db' => 'TEST_DB'])->assertFailed();

        $this->assertDatabaseCount('sap_change_events', 0);
        $this->assertSame(0, $this->sapRequests(fn (string $url): bool => str_contains($url, '$crossjoin'))->count());
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'tidak terbaca')
                && $context['company_db'] === 'TEST_DB'
                && $context['exception'] !== '')
            ->once();

        $this->travel(61)->minutes();
        $this->artisan('sap:purchasing-changes:pull', ['--company-db' => 'TEST_DB'])->assertFailed();

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message): bool => str_contains($message, 'tidak terbaca'))
            ->twice();
    }

    public function test_company_outside_the_queue_list_sends_nothing_to_sap(): void
    {
        config()->set('sap.purchasing_change_queue.companies', []);
        Http::preventStrayRequests();
        Http::fake();

        $this->artisan('sap:purchasing-changes:pull', ['--company-db' => 'TEST_DB'])
            ->expectsOutputToContain('masih memakai cara lama')
            ->assertSuccessful();

        Http::assertNothingSent();
        $this->assertDatabaseCount('sap_change_events', 0);
    }

    public function test_schedule_keeps_the_two_minute_progress_poll_when_no_company_uses_the_queue(): void
    {
        config()->set('sap.purchasing_change_queue.companies', []);

        $events = $this->scheduledEvents();

        $progress = $events->sole(fn (Event $event): bool => $event->description === 'sap-purchase-progress-sync-TEST_DB');
        $this->assertSame('*/2 * * * *', $progress->expression);
        $this->assertStringContainsString('--limit=50', (string) $progress->command);
        $this->assertTrue($events->every(fn (Event $event): bool => ! str_contains((string) $event->command, 'sap:purchasing-changes:pull')));
    }

    public function test_schedule_pulls_the_queue_and_checks_progress_daily_for_queue_companies(): void
    {
        config()->set('sap.purchasing_change_queue.companies', ['TEST_DB']);
        config()->set('sap.purchasing_change_queue.full_sync_at', '02:00');
        config()->set('sap.purchasing_change_queue.full_sync_limit', 500);

        $events = $this->scheduledEvents();

        $pull = $events->sole(fn (Event $event): bool => $event->description === 'sap-purchasing-changes-pull-TEST_DB');
        $this->assertSame('*/2 * * * *', $pull->expression);
        $this->assertStringContainsString('sap:purchasing-changes:pull', (string) $pull->command);
        $progress = $events->sole(fn (Event $event): bool => $event->description === 'sap-purchase-progress-sync-TEST_DB');
        $this->assertSame('0 2 * * *', $progress->expression);
        $this->assertStringContainsString('--limit=500', (string) $progress->command);
    }

    public function test_progress_check_without_rediscovery_keeps_the_original_requests(): void
    {
        [$purchaseRequest] = $this->purchaseRequestWithQuotationAndOrder();
        $this->basedOn['PurchaseQuotations'][1426] = [$this->baseRow('PurchaseQuotations', 501, 1470000113, 1426)];
        $this->basedOn['PurchaseOrders'][501] = [$this->baseRow('PurchaseOrders', 701, 540000006, 501)];
        $this->fakeSap();
        app(SapCompanyContext::class)->select('TEST_DB');

        app(SyncPurchaseRequestProgress::class)->handle($purchaseRequest);

        $this->assertSame(
            ['$crossjoin(PurchaseDeliveryNotes'],
            $this->sapRequests(fn (): bool => true)->map(fn (ClientRequest $request): string => $this->requestKind($request))->values()->all(),
        );

        $this->fakeSap();
        app(SyncPurchaseRequestProgress::class)->handle($purchaseRequest->refresh(), rediscover: true);

        $this->assertSame(
            ['$crossjoin(PurchaseQuotations', '$crossjoin(PurchaseOrders', '$crossjoin(PurchaseDeliveryNotes'],
            $this->sapRequests(fn (): bool => true)->map(fn (ClientRequest $request): string => $this->requestKind($request))->values()->all(),
        );
    }

    public function test_a_cycle_without_new_events_sends_exactly_one_queue_request(): void
    {
        $this->fakeSap();

        $this->artisan('sap:purchasing-changes:pull', ['--company-db' => 'TEST_DB'])
            ->expectsOutputToContain('0 kejadian dibaca')
            ->assertSuccessful();

        $requests = $this->sapRequests(fn (): bool => true)->values();
        $this->assertCount(1, $requests);
        $url = urldecode($requests[0]->url());
        $this->assertStringContainsString('/U_ZWEBSYNCQ?', $url);
        $this->assertStringContainsString('$select=Code,U_ObjType,U_ObjKey,U_Action,U_CreatedAt', $url);
        // U1: without stored events the read starts at the current UTC time minus the overlap window.
        $this->assertStringContainsString("\$filter=U_CreatedAt ge '".now()->utc()->subMinutes(10)->format('Y-m-d H:i:s.v')."'", $url);
        $this->assertStringContainsString('$orderby=U_CreatedAt asc,Code asc', $url);
        $this->assertSame('odata.maxpagesize=100', $requests[0]->header('Prefer')[0]);
    }

    public function test_gateway_pages_escapes_the_filter_and_drops_rows_without_a_key(): void
    {
        config()->set('sap.purchasing_change_queue.page_size', 2);
        Http::preventStrayRequests();
        Http::fake(function (ClientRequest $request) {
            if (str_ends_with($request->url(), '/Login')) {
                return Http::response(['SessionId' => 'session-queue']);
            }

            return str_contains(urldecode($request->url()), '$skip=0')
                ? Http::response(['value' => [
                    $this->queueRow('a', 22, 1, 'A', '2026-12-15 03:00:00.000'),
                    ['Code' => '', 'U_ObjType' => '22', 'U_ObjKey' => '2', 'U_CreatedAt' => '2026-12-15 03:00:01.000'],
                ]])
                : Http::response(['value' => [$this->queueRow('b', 20, 3, 'u', '2026-12-15 03:00:02.000')]]);
        });

        $events = app(PurchasingChangeQueueGateway::class)->since('TEST_DB', "2026-12-15 02:50:00.000'");

        $this->assertSame(['a', 'b'], array_column($events, 'code'));
        $this->assertSame('U', $events[1]['action']);
        Http::assertSent(fn (ClientRequest $request): bool => str_contains(urldecode($request->url()), "U_CreatedAt ge '2026-12-15 02:50:00.000'''"));
        Http::assertSentCount(3);
    }

    public function test_gateway_rejects_an_answer_without_a_value_collection(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://sap.test/b1s/v2/Login' => Http::response(['SessionId' => 'session-queue']),
            'https://sap.test/b1s/v2/*' => Http::response(['unexpected' => true]),
        ]);

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('SAP TEST_DB');

        app(PurchasingChangeQueueGateway::class)->since('TEST_DB', '2026-12-15 02:50:00.000');
    }

    private function fakeSap(): void
    {
        Http::preventStrayRequests();
        Http::fake(function (ClientRequest $request) {
            $url = urldecode($request->url());
            $path = (string) parse_url($request->url(), PHP_URL_PATH);

            if (str_ends_with($path, '/Login')) {
                return Http::response(['SessionId' => 'session-queue']);
            }

            if (str_contains($url, '/U_ZWEBSYNCQ')) {
                return $this->queueFails
                    ? Http::response(['error' => ['code' => -2028, 'message' => 'No matching records found (ODBC -2028)']], 404)
                    : Http::response(['value' => $this->queueRows]);
            }

            if (preg_match('#\$crossjoin\((\w+),#', $url, $entity) === 1 && preg_match('#BaseEntry eq (\d+)#', $url, $baseEntry) === 1) {
                return Http::response(['value' => $this->basedOn[$entity[1]][(int) $baseEntry[1]] ?? []]);
            }

            if (preg_match('#/(\w+\(\d+\))$#', $path, $document) === 1) {
                if (in_array($document[1], $this->failingDocuments, true)) {
                    return Http::response(['error' => ['code' => -1, 'message' => 'Service Layer unavailable']], 500);
                }

                return isset($this->documents[$document[1]])
                    ? Http::response($this->documents[$document[1]])
                    : Http::response(['error' => ['code' => -2028, 'message' => 'No matching records found']], 404);
            }

            return Http::response([], 404);
        });
    }

    /**
     * Requests sent to SAP apart from the login, filtered on the decoded URL.
     *
     * @param  callable(string): bool  $filter
     * @return Collection<int, ClientRequest>
     */
    private function sapRequests(callable $filter): Collection
    {
        return collect(Http::recorded())
            ->map(fn (array $pair): ClientRequest => $pair[0])
            ->reject(fn (ClientRequest $request): bool => str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/Login'))
            ->filter(fn (ClientRequest $request): bool => $filter(urldecode($request->url())));
    }

    private function requestKind(ClientRequest $request): string
    {
        $url = urldecode($request->url());

        return preg_match('#\$crossjoin\(\w+#', $url, $match) === 1 ? $match[0] : (string) parse_url($request->url(), PHP_URL_PATH);
    }

    /** @return Collection<int, Event> */
    private function scheduledEvents(): Collection
    {
        $schedule = new Schedule;
        ScheduleFacade::swap($schedule);

        require base_path('routes/console.php');

        return collect($schedule->events());
    }

    /** @return array<string, string> */
    private function queueRow(string $code, int $objectType, int $docEntry, string $action, string $createdAt): array
    {
        return [
            'Code' => $code,
            'U_ObjType' => (string) $objectType,
            'U_ObjKey' => (string) $docEntry,
            'U_Action' => $action,
            'U_CreatedAt' => $createdAt,
        ];
    }

    /**
     * @param  list<array{0: int, 1: int}>  $bases
     * @return array<string, mixed>
     */
    private function sapDocument(int $docEntry, array $bases): array
    {
        return [
            'DocEntry' => $docEntry,
            'DocNum' => 26000000 + $docEntry,
            'DocumentStatus' => 'bost_Open',
            'Cancelled' => 'tNO',
            'DocumentLines' => array_map(fn (array $base, int $lineNum): array => [
                'LineNum' => $lineNum,
                'BaseType' => $base[0],
                'BaseEntry' => $base[1],
                'ItemCode' => 'I05358',
            ], $bases, array_keys($bases)),
        ];
    }

    /** @return array<string, array<string, mixed>> one `$crossjoin` row of a document based on another */
    private function baseRow(string $entity, int $docEntry, int $baseType, int $baseEntry): array
    {
        return [
            $entity => [
                'DocEntry' => $docEntry,
                'DocNum' => 26000000 + $docEntry,
                'DocumentStatus' => 'bost_Open',
                'Cancelled' => 'tNO',
                'CardCode' => 'V0001',
                'CardName' => 'Vendor Test',
            ],
            "{$entity}/DocumentLines" => [
                'DocEntry' => $docEntry,
                'LineNum' => 0,
                'BaseType' => $baseType,
                'BaseEntry' => $baseEntry,
                'BaseLine' => 0,
                'ItemCode' => 'I05358',
                'Quantity' => 2,
                'WarehouseCode' => 'DMI-01',
            ],
        ];
    }

    private function purchaseRequest(string $progressStatus = 'WAITING_QUOTATION'): SapDocument
    {
        return SapDocument::factory()->create([
            'document_type' => 'PURCHASE_REQUEST',
            'sap_entity' => 'PurchaseRequests',
            'sap_doc_entry' => 1426,
            'sap_doc_num' => '260001426',
            'source' => 'WEB',
            'created_from_web' => true,
            'normalized_data' => ['progress_status' => $progressStatus, 'warehouse_code' => 'DMI-01'],
        ]);
    }

    /** @return array{SapDocument, SapDocument, SapDocument} */
    private function purchaseRequestWithQuotationAndOrder(): array
    {
        $purchaseRequest = $this->purchaseRequest('READY_FOR_GRPO');
        $purchaseQuotation = $this->relatedDocument($purchaseRequest, 'PURCHASE_QUOTATION', 'PurchaseQuotations', 501);
        $purchaseOrder = $this->relatedDocument($purchaseQuotation, 'PURCHASE_ORDER', 'PurchaseOrders', 701);

        return [$purchaseRequest, $purchaseQuotation, $purchaseOrder];
    }

    private function relatedDocument(SapDocument $parent, string $documentType, string $sapEntity, int $docEntry): SapDocument
    {
        $document = SapDocument::factory()->create([
            'document_type' => $documentType,
            'sap_entity' => $sapEntity,
            'sap_doc_entry' => $docEntry,
            'sap_doc_num' => (string) (26000000 + $docEntry),
            'sap_business_status' => BusinessStatus::Open,
            'integration_status' => IntegrationStatus::InSync,
        ]);
        SapDocumentRelation::query()->create([
            'parent_document_id' => $parent->id,
            'child_document_id' => $document->id,
            'relation_type' => $documentType,
            'discovered_by' => 'SERVICE_LAYER_BASE_DOCUMENT',
        ]);

        return $document;
    }
}
