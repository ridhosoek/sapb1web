<?php

use App\Jobs\RefreshControlCenterCache;
use Illuminate\Support\Facades\Schedule;

Schedule::command('sap:post-approved', ['--limit' => 25])
    ->everyTwoMinutes()
    ->onOneServer()
    ->withoutOverlapping(10);

Schedule::job(new RefreshControlCenterCache)
    ->hourly()
    ->onOneServer()
    ->withoutOverlapping();

$sapCompanyDatabases = array_values(array_unique(array_filter([
    ...config('sap.company_databases', []),
    config('sap.company_db'),
])));

$purchasingChangeQueueCompanies = (array) config('sap.purchasing_change_queue.companies', []);

foreach ($sapCompanyDatabases as $companyDb) {
    if (in_array($companyDb, $purchasingChangeQueueCompanies, true)) {
        // TD-15: SAP's change queue drives purchase progress; the full progress check runs once a day.
        Schedule::command('sap:purchasing-changes:pull', [
            '--company-db' => $companyDb,
        ])
            ->name("sap-purchasing-changes-pull-{$companyDb}")
            ->everyTwoMinutes()
            ->onOneServer()
            ->withoutOverlapping(10);

        Schedule::command('sap:purchase-progress:sync', [
            '--company-db' => $companyDb,
            '--limit' => (int) config('sap.purchasing_change_queue.full_sync_limit', 500),
        ])
            ->name("sap-purchase-progress-sync-{$companyDb}")
            ->dailyAt((string) config('sap.purchasing_change_queue.full_sync_at', '02:00'))
            ->onOneServer()
            ->withoutOverlapping(120);
    } else {
        Schedule::command('sap:purchase-progress:sync', [
            '--company-db' => $companyDb,
            '--limit' => (int) config('sap.watchers.batch_size', 50),
        ])
            ->name("sap-purchase-progress-sync-{$companyDb}")
            ->everyTwoMinutes()
            ->onOneServer()
            ->withoutOverlapping(10);
    }

    Schedule::command('sap:goods-receipts:reconcile', [
        '--company-db' => $companyDb,
    ])
        ->name("sap-goods-receipts-reconcile-{$companyDb}")
        ->everyFiveMinutes()
        ->onOneServer()
        ->withoutOverlapping(10);

    // TD-14: off until the transaction UUID field has been verified for the company (docs/application/runbook.md).
    Schedule::command('sap:purchase-requests:reconcile', [
        '--company-db' => $companyDb,
    ])
        ->name("sap-purchase-requests-reconcile-{$companyDb}")
        ->everyTenMinutes()
        ->onOneServer()
        ->withoutOverlapping(10)
        ->when(fn (): bool => (bool) config('sap.purchase_request.reconcile.schedule_enabled'));

    Schedule::command('sap:items:sync', [
        '--company-db' => $companyDb,
        '--page-size' => 100,
    ])
        ->name("sap-items-sync-{$companyDb}")
        ->dailyAt('01:00')
        ->onOneServer()
        ->withoutOverlapping(120);

    Schedule::command('sap:warehouse-stocks:sync', [
        '--company-db' => $companyDb,
        '--page-size' => 100,
    ])
        ->name("sap-warehouse-stocks-sync-{$companyDb}")
        ->everyFifteenMinutes()
        ->onOneServer()
        ->withoutOverlapping(15);

    foreach ([1, 2, (int) config('sap.dimensions.vehicle')] as $offset => $dimension) {
        Schedule::command('sap:cost-centers:sync', [
            '--company-db' => $companyDb,
            '--dimension' => $dimension,
            '--page-size' => 100,
        ])
            ->name("sap-cost-centers-sync-{$companyDb}-dimension-{$dimension}")
            ->dailyAt('01:'.(30 + ($offset * 5)))
            ->onOneServer()
            ->withoutOverlapping(120);
    }
}
