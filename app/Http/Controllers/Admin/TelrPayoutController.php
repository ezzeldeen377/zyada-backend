<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\TelrVendorPayout;
use App\Services\TelrPayoutVerificationService;
use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class TelrPayoutController extends Controller
{
    public function index(Request $request)
    {
        $status = (string) $request->query('status', 'all');

        $payouts = TelrVendorPayout::with(['store:id,name', 'vendor:id,f_name,l_name,email'])
            ->when($status !== 'all' && $status !== '', fn ($q) => $q->where('status', $status))
            ->latest()
            ->paginate(25)
            ->appends($request->query());

        return view('admin-views.telr-payout.index', compact('payouts', 'status'));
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
}
