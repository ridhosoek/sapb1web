<?php

namespace App\Console\Commands;

use App\Application\Purchasing\ProcessPurchasingChangeEvents;
use App\Exceptions\PurchasingChangeQueueUnreadableException;
use App\Integration\Sap\SapCompanyContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

#[Signature('sap:purchasing-changes:pull
    {--company-db= : Allowed SAP company database; defaults to SAP_COMPANY_DB}')]
#[Description('Read the SAP change queue @ZWEBSYNCQ and check the purchase progress of the Purchase Requests it concerns')]
class PullPurchasingChangesCommand extends Command
{
    public function handle(ProcessPurchasingChangeEvents $process, SapCompanyContext $companies): int
    {
        $companyDb = $this->option('company-db') ?: $companies->current();

        if (! $companies->isAllowed($companyDb)) {
            $this->error('The --company-db option must be one of: '.implode(', ', $companies->available()));

            return self::INVALID;
        }

        if (! in_array($companyDb, (array) config('sap.purchasing_change_queue.companies', []), true)) {
            $this->info("Company {$companyDb} masih memakai cara lama (pemeriksaan progres berkala); antrean perubahan SAP tidak dibaca.");

            return self::SUCCESS;
        }

        try {
            $counts = $process->handle($companyDb);
        } catch (PurchasingChangeQueueUnreadableException $exception) {
            // No automatic fall back to the 2-minute poll (TD-15); the warning is repeated at most once an hour.
            if (Cache::add("purchasing-change-queue-warning:{$companyDb}", true, 3600)) {
                $previous = $exception->getPrevious() ?? $exception;
                Log::warning("Antrean perubahan SAP @ZWEBSYNCQ company {$companyDb} tidak terbaca; progres pembelian company ini tidak diperbarui sampai antrean terbaca lagi.", [
                    'company_db' => $companyDb,
                    'exception' => $previous::class,
                    'message' => $previous->getMessage(),
                ]);
            }

            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Company %s: %d kejadian dibaca, %d baru, %d selesai, %d dilewati, %d gagal, %d berhenti dicoba (DEAD), %d PR diperiksa.',
            $companyDb,
            $counts['fetched'],
            $counts['inserted'],
            $counts['done'],
            $counts['skipped'],
            $counts['failed'],
            $counts['dead'],
            $counts['purchase_requests_checked'],
        ));

        return self::SUCCESS;
    }
}
