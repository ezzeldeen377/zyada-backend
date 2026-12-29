<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Models\TelrAccountDebit;
use App\Models\TelrVendorPayout;
use App\Services\TelrPayoutVerificationService;
use App\Services\TelrSubMerchantDebitService;
use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class TelrPayoutController extends Controller
{
    public function index(Request $request)
    {
        $status = (string) $request->query('status', 'all');
        $tab = (string) $request->query('tab', 'payouts');

        $payouts = TelrVendorPayout::with(['store:id,name', 'vendor:id,f_name,l_name,email'])
            ->when($status !== 'all' && $status !== '', fn ($q) => $q->where('status', $status))
            ->latest()
            ->paginate(25, ['*'], 'payouts_page')
            ->appends($request->query());

        $debits = TelrAccountDebit::with(['store:id,name', 'order:id,order_status,order_amount'])
            ->latest()
            ->paginate(25, ['*'], 'debits_page')
            ->appends($request->query());

        $linkedStores = Store::whereNotNull('telr_account_id')
            ->where('telr_account_id', '!=', '')
            ->orderBy('name')
            ->get(['id', 'name', 'telr_account_id', 'telr_split_id', 'telr_payout_enabled']);

        return view('admin-views.telr-payout.index', compact('payouts', 'debits', 'linkedStores', 'status', 'tab'));
    }

    public function reverify(TelrVendorPayout $payout, TelrPayoutVerificationService $service): RedirectResponse
    {
        $result = $service->verifyAndDeduct($payout);

        if ($result->status === TelrVendorPayout::STATUS_VERIFIED_DEDUCTED) {
            Toastr::success("Payout #{$result->telr_payout_id} verified with Telr API and deducted ({$result->verified_amount} {$result->currency}).");
        } else {
            Toastr::warning("Payout #{$result->telr_payout_id} status: {$result->status} — {$result->mismatch_reason}");
        }

        return back();
    }

    public function sync(TelrPayoutVerificationService $service): RedirectResponse
    {
        $summary = $service->syncAllEnabledStores();
        Toastr::info(sprintf(
            'Telr sync complete: %d stores checked, %d deducted, %d flagged, %d skipped, %d errors.',
            $summary['stores'],
            $summary['deducted'],
            $summary['flagged'],
            $summary['skipped'],
            $summary['errors']
        ));

        return back();
    }

    public function debit(Request $request, TelrSubMerchantDebitService $debitService): RedirectResponse
    {
        $validated = $request->validate([
            'store_id' => 'required|integer|exists:stores,id',
            'amount' => 'required|numeric|min:0.01',
            'notes' => 'required|string|max:255',
        ]);

        $store = Store::findOrFail($validated['store_id']);

        try {
            $record = $debitService->debitManual(
                $store,
                (float) $validated['amount'],
                (string) $validated['notes'],
                auth('admin')->id()
            );

            if ($record->status === TelrAccountDebit::STATUS_SUCCEEDED) {
                Toastr::success(sprintf(
                    'Debited %.2f %s from %s (Account %s). New sub-merchant balance: %s.',
                    $record->amount,
                    $record->currency,
                    $store->name,
                    $record->telr_account_id,
                    $record->debit_balance_after !== null ? number_format($record->debit_balance_after, 2) : 'N/A'
                ));
            } else {
                Toastr::error("Telr debit failed ({$record->error_code}): {$record->error_message}");
            }
        } catch (\Throwable $e) {
            Toastr::error($e->getMessage());
        }

        return redirect()->route('admin.transactions.telr-payouts.index', ['tab' => 'debits']);
    }

    public function retryDebit(TelrAccountDebit $debit, TelrSubMerchantDebitService $debitService): RedirectResponse
    {
        $result = $debitService->retryFailedDebit($debit, auth('admin')->id());

        if ($result->status === TelrAccountDebit::STATUS_SUCCEEDED) {
            Toastr::success("Retry succeeded: debited {$result->amount} {$result->currency} from account {$result->telr_account_id}.");
        } else {
            Toastr::error("Retry failed ({$result->error_code}): {$result->error_message}");
        }

        return redirect()->route('admin.transactions.telr-payouts.index', ['tab' => 'debits']);
    }
}
