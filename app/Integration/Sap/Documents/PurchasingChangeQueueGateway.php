<?php

namespace App\Integration\Sap\Documents;

use App\Integration\Sap\SapCompanyContext;
use App\Integration\Sap\SapServiceLayerClient;
use Illuminate\Support\Facades\Log;
use UnexpectedValueException;

/**
 * TD-15: reads the SAP change queue @ZWEBSYNCQ, in which SAP itself records every change of a Purchase Request,
 * Purchase Quotation, Purchase Order or Goods Receipt PO. Read only; the portal never writes to this table.
 */
class PurchasingChangeQueueGateway
{
    public function __construct(
        private readonly SapServiceLayerClient $client,
        private readonly SapCompanyContext $companies,
    ) {}

    /**
     * Every queue row created at or after `$fromUtc` (UTC text `YYYY-MM-DD HH:MM:SS.fff`), oldest first.
     *
     * @return list<array{code: string, object_type: string, object_key: string, action: string, created_at: string}>
     */
    public function since(string $companyDb, string $fromUtc): array
    {
        $this->companies->select($companyDb);
        $pageSize = max(1, (int) config('sap.purchasing_change_queue.page_size', 100));
        $escapedFrom = str_replace("'", "''", $fromUtc);
        $events = [];
        $skippedRows = 0;

        for ($skip = 0; ;) {
            $response = $this->client->request('GET', config('sap.purchasing_change_queue.entity'), [
                'headers' => ['Prefer' => "odata.maxpagesize={$pageSize}"],
                'query' => [
                    '$select' => 'Code,U_ObjType,U_ObjKey,U_Action,U_CreatedAt',
                    '$filter' => "U_CreatedAt ge '{$escapedFrom}'",
                    '$orderby' => 'U_CreatedAt asc,Code asc',
                    '$top' => $pageSize,
                    '$skip' => $skip,
                ],
            ]);
            $rows = $response->json('value');

            if (! is_array($rows)) {
                throw new UnexpectedValueException("SAP {$companyDb} tidak mengembalikan daftar kejadian antrean perubahan @ZWEBSYNCQ.");
            }

            foreach ($rows as $row) {
                $event = is_array($row) ? $this->event($row) : null;

                if ($event === null) {
                    $skippedRows++;

                    continue;
                }

                $events[] = $event;
            }

            if ($rows === [] || (! filled($response->json('@odata.nextLink')) && count($rows) < $pageSize)) {
                break;
            }

            $skip += count($rows);
        }

        if ($skippedRows > 0) {
            Log::warning("Antrean perubahan SAP @ZWEBSYNCQ company {$companyDb} memuat baris tanpa Code, U_ObjKey, atau U_CreatedAt yang sah; baris itu dilewati.", [
                'company_db' => $companyDb,
                'skipped_rows' => $skippedRows,
            ]);
        }

        return $events;
    }

    /**
     * A row without a key, or with a time that is not SAP's UTC text, is dropped: an odd time would otherwise become
     * the read cursor and hide every later event.
     *
     * @param  array<mixed>  $row
     * @return array{code: string, object_type: string, object_key: string, action: string, created_at: string}|null
     */
    private function event(array $row): ?array
    {
        $code = trim((string) ($row['Code'] ?? ''));
        $objectKey = trim((string) ($row['U_ObjKey'] ?? ''));
        $createdAt = trim((string) ($row['U_CreatedAt'] ?? ''));

        if ($code === '' || $objectKey === '' || preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(\.\d{1,6})?$/', $createdAt) !== 1) {
            return null;
        }

        return [
            'code' => $code,
            'object_type' => trim((string) ($row['U_ObjType'] ?? '')),
            'object_key' => $objectKey,
            'action' => strtoupper(substr(trim((string) ($row['U_Action'] ?? '')), 0, 1)),
            'created_at' => $createdAt,
        ];
    }
}
