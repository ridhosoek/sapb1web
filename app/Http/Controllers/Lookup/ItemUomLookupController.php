<?php

namespace App\Http\Controllers\Lookup;

use App\Exceptions\SapSubmissionException;
use App\Http\Controllers\Controller;
use App\Integration\Sap\MasterData\ItemGateway;
use App\Integration\Sap\MasterData\UnitOfMeasurementGroupGateway;
use App\Integration\Sap\SapCompanyContext;
use App\Models\SapItemCache;
use Illuminate\Http\JsonResponse;
use Throwable;

class ItemUomLookupController extends Controller
{
    public function __invoke(
        SapItemCache $item,
        SapCompanyContext $companies,
        ItemGateway $items,
        UnitOfMeasurementGroupGateway $groups,
    ): JsonResponse {
        abort_unless($item->company_db === $companies->current() && $item->is_active && $item->is_purchase_item, 404);

        try {
            $currentItem = collect($items->findByCodes([$item->item_code]))
                ->firstWhere('ItemCode', $item->item_code);
            $groupEntry = $currentItem['UoMGroupEntry'] ?? null;

            if (! is_numeric($groupEntry)) {
                throw new SapSubmissionException("Grup satuan item {$item->item_code} tidak tersedia di SAP. PR tidak dikirim.");
            }

            $group = $groups->find((int) $groupEntry);

            if ($groups->isManual($group)) {
                return response()->json(['mode' => 'manual', 'units' => []]);
            }

            $units = $groups->activeUnits($group);
            $baseEntry = (int) ($group['BaseUoM'] ?? 0);
            $baseUnit = collect($units)->firstWhere('entry', $baseEntry);

            return response()->json([
                'mode' => 'conversion',
                'base_code' => $baseUnit['code'] ?? null,
                'units' => $units,
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'Pilihan satuan SAP gagal dimuat. Coba pilih item kembali.'], 503);
        }
    }
}
