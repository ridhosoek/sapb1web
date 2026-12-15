<?php

namespace App\Application\Purchasing;

use App\Domain\Sap\Enums\ChangeEventStatus;
use App\Exceptions\PurchasingChangeQueueUnreadableException;
use App\Integration\Sap\Documents\GoodsReceiptGateway;
use App\Integration\Sap\Documents\PurchaseOrderGateway;
use App\Integration\Sap\Documents\PurchaseQuotationGateway;
use App\Integration\Sap\Documents\PurchasingChangeQueueGateway;
use App\Integration\Sap\Documents\SapDocumentGateway;
use App\Integration\Sap\SapCompanyContext;
use App\Models\SapChangeEvent;
use App\Models\SapDocument;
use App\Models\SapDocumentRelation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * TD-15: one cycle of the SAP change queue for a company. New queue rows are stored once, each pending event is
 * traced back to the portal Purchase Requests it concerns, and every such request is checked once per cycle with
 * rediscovery, so a second Purchase Quotation or Purchase Order is found as well.
 */
class ProcessPurchasingChangeEvents
{
    private const PURCHASE_REQUEST = 'PURCHASE_REQUEST';

    private const PURCHASE_QUOTATION = 'PURCHASE_QUOTATION';

    private const PURCHASE_ORDER = 'PURCHASE_ORDER';

    private const GOODS_RECEIPT_PO = 'GOODS_RECEIPT_PO';

    /** Local `sap_entity` of each document level below the Purchase Request. */
    private const ENTITIES = [
        self::PURCHASE_QUOTATION => 'PurchaseQuotations',
        self::PURCHASE_ORDER => 'PurchaseOrders',
        self::GOODS_RECEIPT_PO => 'PurchaseDeliveryNotes',
    ];

    /** Base documents a level can be copied from in the purchasing flow. */
    private const BASE_LEVELS = [
        self::PURCHASE_QUOTATION => [self::PURCHASE_REQUEST],
        self::PURCHASE_ORDER => [self::PURCHASE_QUOTATION, self::PURCHASE_REQUEST],
        self::GOODS_RECEIPT_PO => [self::PURCHASE_ORDER],
    ];

    /** @var array<string, list<int>> portal Purchase Request ids per "level:DocEntry", for the current cycle */
    private array $resolvedPurchaseRequests = [];

    public function __construct(
        private readonly SapCompanyContext $companies,
        private readonly PurchasingChangeQueueGateway $queue,
        private readonly PurchaseQuotationGateway $purchaseQuotations,
        private readonly PurchaseOrderGateway $purchaseOrders,
        private readonly GoodsReceiptGateway $goodsReceipts,
        private readonly SyncPurchaseRequestProgress $progress,
    ) {}

    /**
     * @return array{fetched: int, inserted: int, done: int, skipped: int, failed: int, dead: int, purchase_requests_checked: int}
     *
     * @throws PurchasingChangeQueueUnreadableException when the queue cannot be read; nothing is stored then.
     */
    public function handle(string $companyDb): array
    {
        $this->companies->select($companyDb);
        $this->resolvedPurchaseRequests = [];
        $counts = ['fetched' => 0, 'inserted' => 0, 'done' => 0, 'skipped' => 0, 'failed' => 0, 'dead' => 0, 'purchase_requests_checked' => 0];

        try {
            $queueEvents = $this->queue->since($companyDb, $this->readFrom($companyDb));
        } catch (Throwable $exception) {
            throw new PurchasingChangeQueueUnreadableException(
                "Antrean perubahan SAP @ZWEBSYNCQ company {$companyDb} tidak terbaca: {$exception->getMessage()}",
                previous: $exception,
            );
        }

        $counts['fetched'] = count($queueEvents);
        $counts['inserted'] = $this->storeNewEvents($companyDb, $queueEvents);
        $events = $this->eventsToProcess($companyDb);

        /** @var array<int, list<int>> $purchaseRequestIdsByEvent */
        $purchaseRequestIdsByEvent = [];

        foreach ($events as $event) {
            $level = $this->level($event->object_type);
            $docEntry = filter_var($event->object_key, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            if ($level === null) {
                $this->skip($event, 'UNSUPPORTED_OBJECT_TYPE');
                $counts['skipped']++;

                continue;
            }

            if ($docEntry === false) {
                $this->skip($event, 'INVALID_OBJECT_KEY');
                $counts['skipped']++;

                continue;
            }

            try {
                $purchaseRequestIds = $this->purchaseRequestIds($companyDb, $level, $docEntry);
            } catch (Throwable $exception) {
                $counts[$this->fail($event, $exception) === ChangeEventStatus::Dead ? 'dead' : 'failed']++;

                continue;
            }

            if ($purchaseRequestIds === []) {
                $this->skip($event, 'NOT_PORTAL_DOCUMENT');
                $counts['skipped']++;

                continue;
            }

            $purchaseRequestIdsByEvent[$event->id] = $purchaseRequestIds;
        }

        $outcomes = $this->checkPurchaseRequests(array_values(array_unique(array_merge([], ...array_values($purchaseRequestIdsByEvent)))));
        $counts['purchase_requests_checked'] = count(array_filter($outcomes, fn (mixed $outcome): bool => $outcome === true));

        foreach ($events as $event) {
            if (! array_key_exists($event->id, $purchaseRequestIdsByEvent)) {
                continue;
            }

            $purchaseRequestIds = $purchaseRequestIdsByEvent[$event->id];
            $eventOutcomes = array_map(fn (int $purchaseRequestId): mixed => $outcomes[$purchaseRequestId], $purchaseRequestIds);
            $error = collect($eventOutcomes)->first(fn (mixed $outcome): bool => $outcome instanceof Throwable);

            if ($error instanceof Throwable) {
                $event->purchase_request_ids = $purchaseRequestIds;
                $counts[$this->fail($event, $error) === ChangeEventStatus::Dead ? 'dead' : 'failed']++;
            } elseif (! in_array(true, $eventOutcomes, true)) {
                $this->skip($event, 'PURCHASE_REQUEST_NOT_SYNCABLE', $purchaseRequestIds);
                $counts['skipped']++;
            } else {
                $event->update([
                    'status' => ChangeEventStatus::Done,
                    'skip_reason' => null,
                    'last_error' => null,
                    'purchase_request_ids' => $purchaseRequestIds,
                    'processed_at' => now(),
                ]);
                $counts['done']++;
            }
        }

        return $counts;
    }

    /**
     * U1: a company without stored events starts at the current UTC time. Every read starts the overlap window
     * before the newest stored SAP time, so an event committed a little late is still read; it is stored only once.
     */
    private function readFrom(string $companyDb): string
    {
        $cursor = SapChangeEvent::query()->where('company_db', $companyDb)->max('sap_created_at');
        $from = is_string($cursor) && $cursor !== '' ? Carbon::parse($cursor, 'UTC') : Carbon::now('UTC');

        return $from
            ->subMinutes(max(0, (int) config('sap.purchasing_change_queue.overlap_minutes', 10)))
            ->format('Y-m-d H:i:s.v');
    }

    /**
     * @param  list<array{code: string, object_type: string, object_key: string, action: string, created_at: string}>  $queueEvents
     */
    private function storeNewEvents(string $companyDb, array $queueEvents): int
    {
        $now = now();
        $rows = array_map(fn (array $queueEvent): array => [
            'company_db' => $companyDb,
            'code' => $queueEvent['code'],
            'object_type' => $queueEvent['object_type'],
            'object_key' => $queueEvent['object_key'],
            'action' => $queueEvent['action'],
            'sap_created_at' => $queueEvent['created_at'],
            'status' => ChangeEventStatus::Pending->value,
            'attempts' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ], $queueEvents);
        $inserted = 0;

        foreach (array_chunk($rows, 100) as $chunk) {
            $inserted += SapChangeEvent::query()->insertOrIgnore($chunk);
        }

        return $inserted;
    }

    /** @return Collection<int, SapChangeEvent> */
    private function eventsToProcess(string $companyDb): Collection
    {
        $maxAttempts = max(1, (int) config('sap.purchasing_change_queue.max_attempts', 5));

        return SapChangeEvent::query()
            ->where('company_db', $companyDb)
            ->where(fn (Builder $query): Builder => $query
                ->where('status', ChangeEventStatus::Pending)
                ->orWhere(fn (Builder $failed): Builder => $failed
                    ->where('status', ChangeEventStatus::Failed)
                    ->where('attempts', '<', $maxAttempts)))
            ->orderBy('sap_created_at')
            ->orderBy('id')
            ->limit(max(1, (int) config('sap.purchasing_change_queue.events_per_run', 200)))
            ->get();
    }

    /**
     * Checks each Purchase Request once. The outcome is `true` when checked, `false` when the request cannot be
     * synchronized, or the error, which never stops the other requests.
     *
     * @param  list<int>  $purchaseRequestIds
     * @return array<int, bool|Throwable>
     */
    private function checkPurchaseRequests(array $purchaseRequestIds): array
    {
        $purchaseRequests = SapDocument::query()->whereIn('id', $purchaseRequestIds)->get()->keyBy('id');
        $outcomes = [];

        foreach ($purchaseRequestIds as $purchaseRequestId) {
            $purchaseRequest = $purchaseRequests->get($purchaseRequestId);

            if ($purchaseRequest === null || ! $this->progress->isSyncable($purchaseRequest)) {
                $outcomes[$purchaseRequestId] = false;

                continue;
            }

            try {
                $this->progress->handle($purchaseRequest, rediscover: true);
                $outcomes[$purchaseRequestId] = true;
            } catch (Throwable $exception) {
                $outcomes[$purchaseRequestId] = $exception;
            }
        }

        return $outcomes;
    }

    /**
     * Portal Purchase Requests above a document: the local relations are followed first; only a document the portal
     * does not know, or knows without a link to a request, is read from SAP and followed through its base lines.
     *
     * @return list<int>
     */
    private function purchaseRequestIds(string $companyDb, string $level, int $docEntry): array
    {
        $key = "{$level}:{$docEntry}";

        if (array_key_exists($key, $this->resolvedPurchaseRequests)) {
            return $this->resolvedPurchaseRequests[$key];
        }

        if ($level === self::PURCHASE_REQUEST) {
            return $this->resolvedPurchaseRequests[$key] = SapDocument::query()
                ->forCompany($companyDb)
                ->where('document_type', self::PURCHASE_REQUEST)
                ->where('sap_doc_entry', $docEntry)
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->values()
                ->all();
        }

        $localDocument = SapDocument::query()
            ->forCompany($companyDb)
            ->where('sap_entity', self::ENTITIES[$level])
            ->where('sap_doc_entry', $docEntry)
            ->first();
        $purchaseRequestIds = $localDocument === null ? [] : $this->localPurchaseRequestIds($localDocument);

        if ($purchaseRequestIds === []) {
            foreach ($this->baseDocuments($level, $this->gateway($level)->find($docEntry)) as [$baseLevel, $baseEntry]) {
                $purchaseRequestIds = [...$purchaseRequestIds, ...$this->purchaseRequestIds($companyDb, $baseLevel, $baseEntry)];
            }
        }

        return $this->resolvedPurchaseRequests[$key] = array_values(array_unique($purchaseRequestIds));
    }

    /** @return list<int> */
    private function localPurchaseRequestIds(SapDocument $document): array
    {
        $purchaseRequestIds = [];
        $visited = [];
        $pending = [$document];

        while ($pending !== []) {
            $current = array_shift($pending);

            if (isset($visited[$current->id])) {
                continue;
            }

            $visited[$current->id] = true;

            if ($current->document_type === self::PURCHASE_REQUEST) {
                $purchaseRequestIds[] = (int) $current->id;

                continue;
            }

            $current->parentRelations()
                ->with('parentDocument')
                ->get()
                ->each(function (SapDocumentRelation $relation) use (&$pending, $current): void {
                    if ($relation->parentDocument !== null && $relation->parentDocument->company_db === $current->company_db) {
                        $pending[] = $relation->parentDocument;
                    }
                });
        }

        return $purchaseRequestIds;
    }

    /**
     * @param  array<string, mixed>  $document
     * @return list<array{0: string, 1: int}>
     */
    private function baseDocuments(string $level, array $document): array
    {
        $bases = [];

        foreach (is_array($document['DocumentLines'] ?? null) ? $document['DocumentLines'] : [] as $line) {
            $baseLevel = is_array($line) ? $this->level((string) ($line['BaseType'] ?? '')) : null;
            $baseEntry = is_array($line) ? filter_var($line['BaseEntry'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;

            if ($baseLevel !== null && $baseEntry !== false && in_array($baseLevel, self::BASE_LEVELS[$level], true)) {
                $bases["{$baseLevel}:{$baseEntry}"] = [$baseLevel, $baseEntry];
            }
        }

        return array_values($bases);
    }

    private function level(string $objectType): ?string
    {
        return match (trim($objectType)) {
            (string) config('sap.object_types.purchase_request') => self::PURCHASE_REQUEST,
            (string) config('sap.object_types.purchase_quotation') => self::PURCHASE_QUOTATION,
            (string) config('sap.object_types.purchase_order', 22) => self::PURCHASE_ORDER,
            (string) config('sap.object_types.goods_receipt', 20) => self::GOODS_RECEIPT_PO,
            default => null,
        };
    }

    private function gateway(string $level): SapDocumentGateway
    {
        return match ($level) {
            self::PURCHASE_QUOTATION => $this->purchaseQuotations,
            self::PURCHASE_ORDER => $this->purchaseOrders,
            self::GOODS_RECEIPT_PO => $this->goodsReceipts,
        };
    }

    /** @param list<int>|null $purchaseRequestIds */
    private function skip(SapChangeEvent $event, string $reason, ?array $purchaseRequestIds = null): void
    {
        $event->update([
            'status' => ChangeEventStatus::Skipped,
            'skip_reason' => $reason,
            'last_error' => null,
            'purchase_request_ids' => $purchaseRequestIds,
            'processed_at' => now(),
        ]);
    }

    /** U2: retried once per cycle until `max_attempts`, then DEAD with a warning. */
    private function fail(SapChangeEvent $event, Throwable $exception): ChangeEventStatus
    {
        $attempts = $event->attempts + 1;
        $status = $attempts >= max(1, (int) config('sap.purchasing_change_queue.max_attempts', 5))
            ? ChangeEventStatus::Dead
            : ChangeEventStatus::Failed;
        $event->update([
            'status' => $status,
            'attempts' => $attempts,
            'last_error' => Str::limit($exception->getMessage(), 1000),
            'processed_at' => $status === ChangeEventStatus::Dead ? now() : null,
        ]);

        if ($status === ChangeEventStatus::Dead) {
            Log::warning("Kejadian antrean perubahan SAP company {$event->company_db} gagal diproses {$attempts} kali dan tidak dicoba lagi.", [
                'company_db' => $event->company_db,
                'code' => $event->code,
                'object_type' => $event->object_type,
                'object_key' => $event->object_key,
                'action' => $event->action,
                'error' => $event->last_error,
            ]);
        }

        return $status;
    }
}
