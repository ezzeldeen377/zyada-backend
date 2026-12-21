<?php

namespace App\Console\Commands;

use App\Services\TelrPayoutVerificationService;
use Illuminate\Console\Command;

class SyncTelrVendorPayoutsCommand extends Command
{
    protected $signature = 'zyada:sync-telr-payouts';

    protected $description = 'Fallback reconciliation: poll Telr Accounts API for settled vendor payouts and deduct verified amounts from StoreWallet.';

    public function handle(TelrPayoutVerificationService $service): int
    {
        $summary = $service->syncAllEnabledStores();

        $this->info(sprintf(
            'Telr payout sync complete: stores=%d deducted=%d flagged=%d skipped=%d errors=%d',
            $summary['stores'],
            $summary['deducted'],
            $summary['flagged'],
            $summary['skipped'],
            $summary['errors']
        ));

        return self::SUCCESS;
    }
}
