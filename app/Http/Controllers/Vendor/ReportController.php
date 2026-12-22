<?php

namespace App\Http\Controllers\Vendor;

use App\Exports\DisbursementVendorReportExport;
use App\Models\DisbursementDetails;
use App\Models\Expense;
use App\Models\WithdrawalMethod;
use Illuminate\Http\Request;
use App\CentralLogics\Helpers;
use App\Exports\ExpenseReportExport;
use App\Http\Controllers\Controller;
use Maatwebsite\Excel\Facades\Excel;
use Rap2hpoutre\FastExcel\FastExcel;

class ReportController extends Controller
{

    public function set_date(Request $request)
    {
        session()->put('from_date', date('Y-m-d', strtotime($request['from'])));
        session()->put('to_date', date('Y-m-d', strtotime($request['to'])));
        return back();
    }

    public function expense_report(Request $request)
    {
        $from =  null;
        $to = null;
        $filter = $request->query('filter', 'all_time');
        if($filter == 'custom'){
            $from = $request->from ?? null;
            $to = $request->to ?? null;
        }
        $key = explode(' ', $request['search']);
        $expenseQuery = Expense::with('order')->where('created_by','vendor')->where('store_id',Helpers::get_store_id())->where('amount', '>' ,0)
        ->when(isset($from) && isset($to) && $from != null && $to != null && $filter == 'custom', function ($query) use ($from, $to) {
            return $query->whereBetween('created_at', [$from . " 00:00:00", $to . " 23:59:59"]);
        })
        ->when(isset($filter) && $filter == 'this_year', function ($query) {
            return $query->whereYear('created_at', now()->format('Y'));
        })
        ->when(isset($filter) && $filter == 'this_month', function ($query) {
            return $query->whereMonth('created_at', now()->format('m'))->whereYear('created_at', now()->format('Y'));
        })
        ->when(isset($filter) && $filter == 'previous_year', function ($query) {
            return $query->whereYear('created_at', date('Y') - 1);
        })
        ->when(isset($filter) && $filter == 'this_week', function ($query) {
            return $query->whereBetween('created_at', [now()->startOfWeek()->format('Y-m-d H:i:s'), now()->endOfWeek()->format('Y-m-d H:i:s')]);
        })
        ->when( isset($key), function($query) use($key){
            $query->where(function ($q) use ($key) {
                foreach ($key as $value) {
                    $q->orWhere('type', 'like', "%{$value}%")->orWhere('order_id', 'like', "%{$value}%");
                }
            });
        });

        $total_expense = (float) (clone $expenseQuery)->sum('amount');
        $expense = $expenseQuery->orderBy('created_at', 'desc')
        ->paginate(config('default_pagination'))->withQueryString();
        $module_type = Helpers::get_store_data()->module->module_type;
        return view('vendor-views.report.expense-report', compact('expense','total_expense','from','to','filter','module_type'));
    }




    public function expense_export(Request $request)
    {
        $from =  null;
        $to = null;
        $filter = $request->query('filter', 'all_time');
        if($filter == 'custom'){
            $from = $request->from ?? null;
            $to = $request->to ?? null;
        }
        $key = explode(' ', $request['search']);
        $expense = Expense::with('order')->where('created_by','vendor')->where('store_id',Helpers::get_store_id())->where('amount', '>' ,0)
        ->when(isset($from) && isset($to) && $from != null && $to != null && $filter == 'custom', function ($query) use ($from, $to) {
            return $query->whereBetween('created_at', [$from . " 00:00:00", $to . " 23:59:59"]);
        })
        ->when(isset($filter) && $filter == 'this_year', function ($query) {
            return $query->whereYear('created_at', now()->format('Y'));
        })
        ->when(isset($filter) && $filter == 'this_month', function ($query) {
            return $query->whereMonth('created_at', now()->format('m'))->whereYear('created_at', now()->format('Y'));
        })
        ->when(isset($filter) && $filter == 'this_month', function ($query) {
            return $query->whereMonth('created_at', now()->format('m'))->whereYear('created_at', now()->format('Y'));
        })
        ->when(isset($filter) && $filter == 'previous_year', function ($query) {
            return $query->whereYear('created_at', date('Y') - 1);
        })
        ->when(isset($filter) && $filter == 'this_week', function ($query) {
            return $query->whereBetween('created_at', [now()->startOfWeek()->format('Y-m-d H:i:s'), now()->endOfWeek()->format('Y-m-d H:i:s')]);
        })
        ->when( isset($key), function($query) use($key){
            $query->where(function ($q) use ($key) {
                foreach ($key as $value) {
                    $q->orWhere('type', 'like', "%{$value}%")->orWhere('order_id', 'like', "%{$value}%");
                }
            });
        })
        ->orderBy('created_at', 'desc')
        ->get();


        $data = [
            'expenses'=>$expense,
            'search'=>$request->search??null,
            'from'=>(($filter == 'custom') && $from)?$from:null,
            'to'=>(($filter == 'custom') && $to)?$to:null,
            'zone'=>Helpers::get_zones_name(Helpers::get_store_data()->zone_id),
            'store'=>Helpers::get_stores_name(Helpers::get_store_id()),
            'module_type'=>Helpers::get_store_data()->module->module_type,
            // 'customer'=>is_numeric($customer_id)?Helpers::get_customer_name($customer_id):null,
            // 'module'=>request('module_id')?Helpers::get_module_name(request('module_id')):null,
            'filter'=>$filter,
            'type'=> 'store',
        ];

        if ($request->type == 'excel') {
            return Excel::download(new ExpenseReportExport($data), 'ExpenseReport.xlsx');
        } else if ($request->type == 'csv') {
            return Excel::download(new ExpenseReportExport($data), 'ExpenseReport.csv');
        }

    }

    public function disbursement_report(Request $request)
    {
        $from =  null;
        $to = null;
        $filter = $request->query('filter', 'all_time');
        if($filter == 'custom'){
            $from = $request->from ?? null;
            $to = $request->to ?? null;
        }
        $key = explode(' ', $request['search']);
        $store_id = Helpers::get_store_id();
        $withdrawal_methods = WithdrawalMethod::ofStatus(1)->get();
        $status = $request->query('status', 'all');
        $payment_method_id = $request->query('payment_method_id', 'all');

        $dis = DisbursementDetails::where('store_id',$store_id)
            ->when((isset($payment_method_id) && ($payment_method_id != 'all')), function ($query) use ($payment_method_id) {
                return $query->whereHas('withdraw_method',function($q)use ($payment_method_id){
                    $q->where('withdrawal_method_id', $payment_method_id);
                });
            })
            ->when((isset($status) && ($status != 'all')), function ($query) use ($status) {
                return $query->where('status', $status);
            })
            ->when(isset($filter) , function ($query) use ($filter,$from, $to) {
                return $query->applyDateFilter($filter, $from, $to);
            })
            ->when(isset($key), function ($q) use ($key){
                $q->where(function ($q) use ($key) {
                    foreach ($key as $value) {
                        $q->orWhere('disbursement_id', 'like', "%{$value}%")
                            ->orWhere('status', 'like', "%{$value}%");
                    }
                });
            })
            ->latest();

        $total_disbursements= $dis->get();

        $disbursements= $dis->paginate(config('default_pagination'))->withQueryString();

        $pending =(float) $total_disbursements->where('status','pending')->sum('disbursement_amount');
        $completed =(float) $total_disbursements->where('status','completed')->sum('disbursement_amount');
        $canceled =(float) $total_disbursements->where('status','canceled')->sum('disbursement_amount');

        return view('vendor-views.report.disbursement-report', compact('disbursements','pending', 'completed','canceled','filter','from','to','withdrawal_methods','status','payment_method_id'));

    }

    public function disbursement_report_export(Request $request,$type)
    {
        $from = null;
        $to = null;
        $filter = $request->query('filter', 'all_time');
        if($filter == 'custom'){
            $from = $request->from ?? null;
            $to = $request->to ?? null;
        }
        $key = explode(' ', $request['search']);
        $store_id = Helpers::get_store_id();
        $withdrawal_methods = WithdrawalMethod::ofStatus(1)->get();
        $status = $request->query('status', 'all');
        $payment_method_id = $request->query('payment_method_id', 'all');

        $disbursements = DisbursementDetails::where('store_id',$store_id)
            ->when((isset($payment_method_id) && ($payment_method_id != 'all')), function ($query) use ($payment_method_id) {
                return $query->whereHas('withdraw_method',function($q)use ($payment_method_id){
                    $q->where('withdrawal_method_id', $payment_method_id);
                });
            })
            ->when((isset($status) && ($status != 'all')), function ($query) use ($status) {
                return $query->where('status', $status);
            })
            ->when(isset($filter) , function ($query) use ($filter,$from, $to) {
                return $query->applyDateFilter($filter, $from, $to);
            })
            ->when(isset($key), function ($q) use ($key){
                $q->where(function ($q) use ($key) {
                    foreach ($key as $value) {
                        $q->orWhere('disbursement_id', 'like', "%{$value}%")
                            ->orWhere('status', 'like', "%{$value}%");
                    }
                });
            })
            ->latest()->get();

        $data=[
            'disbursements' =>$disbursements,
            'search'=>$request->search??null,
            'status'=>$status,
            'filter'=>$filter,
            'from'=>(($filter == 'custom') && $from)?$from:null,
            'to'=>(($filter == 'custom') && $to)?$to:null,
            'pending' =>(float) $disbursements->where('status','pending')->sum('disbursement_amount'),
            'completed' =>(float) $disbursements->where('status','completed')->sum('disbursement_amount'),
            'canceled' =>(float) $disbursements->where('status','canceled')->sum('disbursement_amount'),
        ];
        if($type == 'csv'){
            return Excel::download(new DisbursementVendorReportExport($data), 'DisbursementReport.csv');
        }
        return Excel::download(new DisbursementVendorReportExport($data), 'DisbursementReport.xlsx');

    }

    public function commission_report(Request $request)
    {
        $from = null;
        $to = null;
        $filter = $request->query('filter', 'all_time');
        if ($filter === 'custom') {
            $from = $request->from ?? null;
            $to = $request->to ?? null;
        }

        $query = $this->commissionReportQuery($request, $filter, $from, $to);

        $allRows = (clone $query)->get()->map(fn ($tx) => $this->decorateCommissionTransaction($tx));
        $summary = [
            'total_orders' => $allRows->count(),
            'total_order_amount' => round((float) $allRows->sum('display_order_amount'), 2),
            'total_store_expense' => round((float) $allRows->sum('store_expense'), 2),
            'total_tax' => round((float) $allRows->sum('tax'), 2),
            'total_platform_commission' => round((float) $allRows->sum('platform_commission_amount'), 2),
            'total_net_earning' => round((float) $allRows->sum('store_amount'), 2),
        ];

        $transactions = $query->paginate(config('default_pagination'))->withQueryString();
        $transactions->getCollection()->transform(fn ($tx) => $this->decorateCommissionTransaction($tx));

        return view('vendor-views.report.commission-report', compact('transactions', 'summary', 'filter', 'from', 'to'));
    }

    public function commission_export(Request $request)
    {
        $from = null;
        $to = null;
        $filter = $request->query('filter', 'all_time');
        if ($filter === 'custom') {
            $from = $request->from ?? null;
            $to = $request->to ?? null;
        }

        $rows = $this->commissionReportQuery($request, $filter, $from, $to)
            ->get()
            ->map(fn ($tx) => $this->decorateCommissionTransaction($tx));

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, [
                'Order ID',
                'Date & Time',
                'Order Amount',
                'Store Expense',
                'VAT / Tax',
                'Commission (%)',
                'Platform Commission',
                'Vendor Net Earning',
            ]);
            foreach ($rows as $tx) {
                fputcsv($out, [
                    $tx->order_id,
                    $tx->created_at ? $tx->created_at->format('Y-m-d H:i:s') : '',
                    number_format((float) $tx->display_order_amount, 2, '.', ''),
                    number_format((float) ($tx->store_expense ?? 0), 2, '.', ''),
                    number_format((float) ($tx->tax ?? 0), 2, '.', ''),
                    number_format((float) ($tx->commission_percentage ?? 0), 2, '.', ''),
                    number_format((float) $tx->platform_commission_amount, 2, '.', ''),
                    number_format((float) ($tx->store_amount ?? 0), 2, '.', ''),
                ]);
            }
            fputcsv($out, [
                'TOTAL',
                $rows->count() . ' orders',
                number_format((float) $rows->sum('display_order_amount'), 2, '.', ''),
                number_format((float) $rows->sum('store_expense'), 2, '.', ''),
                number_format((float) $rows->sum('tax'), 2, '.', ''),
                '',
                number_format((float) $rows->sum('platform_commission_amount'), 2, '.', ''),
                number_format((float) $rows->sum('store_amount'), 2, '.', ''),
            ]);
            fclose($out);
        }, 'CommissionReport.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function commissionReportQuery(Request $request, string $filter, ?string $from, ?string $to)
    {
        $search = trim((string) $request->input('search', ''));

        return \App\Models\OrderTransaction::withoutGlobalScopes()
            ->where('vendor_id', Helpers::get_vendor_id())
            ->notRefunded()
            ->when($filter === 'custom' && $from && $to, fn ($q) => $q->whereBetween('created_at', [$from . ' 00:00:00', $to . ' 23:59:59']))
            ->when($filter === 'this_year', fn ($q) => $q->whereYear('created_at', now()->format('Y')))
            ->when($filter === 'previous_year', fn ($q) => $q->whereYear('created_at', now()->subYear()->format('Y')))
            ->when($filter === 'this_month', fn ($q) => $q->whereMonth('created_at', now()->format('m'))->whereYear('created_at', now()->format('Y')))
            ->when($filter === 'this_week', fn ($q) => $q->whereBetween('created_at', [now()->startOfWeek(), now()->endOfWeek()]))
            ->when($search !== '', fn ($q) => $q->where('order_id', 'like', "%{$search}%"))
            ->latest('created_at');
    }

    private function decorateCommissionTransaction($tx)
    {
        $gatewayFee = (float) ($tx->digital_payment_fee ?? 0);
        $additionalCharge = (float) ($tx->additional_charge ?? 0);
        $deliveryFeeCommission = (float) ($tx->delivery_fee_comission ?? 0);
        $adminExpense = (float) ($tx->admin_expense ?? 0);

        $tx->display_order_amount = max(0, round((float) $tx->order_amount - $gatewayFee, 2));
        $tx->platform_commission_amount = ! empty($tx->is_subscribed)
            ? 0.0
            : max(0, round((float) $tx->admin_commission - $gatewayFee - $additionalCharge - $deliveryFeeCommission + $adminExpense, 2));

        return $tx;
    }

}
