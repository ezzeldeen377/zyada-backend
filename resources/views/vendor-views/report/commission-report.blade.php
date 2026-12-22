@extends('layouts.vendor.app')

@section('title', 'Commission & Earnings Report')

@section('content')
    <div class="content container-fluid">
        <div class="page-header">
            <h1 class="page-header-title">
                <span class="page-header-icon">
                    <i class="tio-chart-bar-1"></i>
                </span>
                <span>Commission &amp; Earnings Report</span>
            </h1>
        </div>

        <!-- Summary KPI Cards -->
        <div class="row g-3 mb-3">
            <div class="col-sm-6 col-lg-3">
                <div class="card card-body h-100">
                    <span class="text-muted fs-12">Total Orders</span>
                    <h3 class="mb-0 mt-1">{{ number_format($summary['total_orders']) }}</h3>
                </div>
            </div>
            <div class="col-sm-6 col-lg-3">
                <div class="card card-body h-100">
                    <span class="text-muted fs-12">Gross Order Amount</span>
                    <h3 class="mb-0 mt-1">{{ \App\CentralLogics\Helpers::format_currency($summary['total_order_amount']) }}</h3>
                </div>
            </div>
            <div class="col-sm-6 col-lg-3">
                <div class="card card-body h-100 border-warning">
                    <span class="text-muted fs-12">Platform Commission</span>
                    <h3 class="mb-0 mt-1 text-warning">{{ \App\CentralLogics\Helpers::format_currency($summary['total_platform_commission']) }}</h3>
                </div>
            </div>
            <div class="col-sm-6 col-lg-3">
                <div class="card card-body h-100 border-success">
                    <span class="text-muted fs-12">Vendor Net Earning</span>
                    <h3 class="mb-0 mt-1 text-success">{{ \App\CentralLogics\Helpers::format_currency($summary['total_net_earning']) }}</h3>
                </div>
            </div>
        </div>

        <!-- Filter Form -->
        <div class="card mb-3">
            <div class="card-body">
                <form action="{{ route('vendor.report.commission-report') }}" method="GET" class="row g-3 align-items-end">
                    <div class="col-md-3">
                        <label class="input-label">Timeframe</label>
                        <select name="filter" class="form-control" onchange="document.getElementById('custom_dates').style.display = this.value === 'custom' ? 'flex' : 'none'">
                            <option value="all_time" {{ $filter === 'all_time' ? 'selected' : '' }}>All Time</option>
                            <option value="this_year" {{ $filter === 'this_year' ? 'selected' : '' }}>This Year</option>
                            <option value="previous_year" {{ $filter === 'previous_year' ? 'selected' : '' }}>Previous Year</option>
                            <option value="this_month" {{ $filter === 'this_month' ? 'selected' : '' }}>This Month</option>
                            <option value="this_week" {{ $filter === 'this_week' ? 'selected' : '' }}>This Week</option>
                            <option value="custom" {{ $filter === 'custom' ? 'selected' : '' }}>Custom Range</option>
                        </select>
                    </div>
                    <div id="custom_dates" class="col-md-4 row g-2 m-0 p-0" style="display: {{ $filter === 'custom' ? 'flex' : 'none' }};">
                        <div class="col-6">
                            <label class="input-label">From</label>
                            <input type="date" name="from" value="{{ $from }}" class="form-control">
                        </div>
                        <div class="col-6">
                            <label class="input-label">To</label>
                            <input type="date" name="to" value="{{ $to }}" class="form-control">
                        </div>
                    </div>
                    <div class="col-md-3">
                        <label class="input-label">Search Order ID</label>
                        <input type="search" name="search" value="{{ request('search') }}" class="form-control" placeholder="e.g. 100038">
                    </div>
                    <div class="col-md-2 d-flex gap-2">
                        <button type="submit" class="btn btn--primary flex-grow-1">Filter</button>
                        <a href="{{ route('vendor.report.commission-export', request()->query()) }}" class="btn btn-outline-primary">CSV</a>
                    </div>
                </form>
            </div>
        </div>

        <!-- Transactions Table -->
        <div class="card">
            <div class="table-responsive">
                <table class="table table-borderless table-thead-bordered table-nowrap card-table">
                    <thead class="thead-light">
                        <tr>
                            <th>SL</th>
                            <th>Order ID</th>
                            <th>Date &amp; Time</th>
                            <th class="text-right">Order Amount</th>
                            <th class="text-right">Store Expense</th>
                            <th class="text-right">VAT / Tax</th>
                            <th class="text-right">Commission (%)</th>
                            <th class="text-right">Platform Commission</th>
                            <th class="text-right">Vendor Net Earning</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($transactions as $idx => $tx)
                            <tr>
                                <td>{{ $transactions->firstItem() + $idx }}</td>
                                <td>
                                    <a href="{{ route('vendor.order.details', ['id' => $tx->order_id]) }}">#{{ $tx->order_id }}</a>
                                </td>
                                <td>{{ $tx->created_at ? $tx->created_at->format('Y-m-d H:i') : '-' }}</td>
                                <td class="text-right">{{ \App\CentralLogics\Helpers::format_currency($tx->display_order_amount) }}</td>
                                <td class="text-right">{{ \App\CentralLogics\Helpers::format_currency($tx->store_expense ?? 0) }}</td>
                                <td class="text-right">{{ \App\CentralLogics\Helpers::format_currency($tx->tax ?? 0) }}</td>
                                <td class="text-right">{{ number_format((float) ($tx->commission_percentage ?? 0), 2) }}%</td>
                                <td class="text-right text-warning font-weight-bold">{{ \App\CentralLogics\Helpers::format_currency($tx->platform_commission_amount) }}</td>
                                <td class="text-right text-success font-weight-bold">{{ \App\CentralLogics\Helpers::format_currency($tx->store_amount ?? 0) }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="text-center py-4 text-muted">No completed order transactions found for this period.</td>
                            </tr>
                        @endforelse
                    </tbody>
                    @if ($transactions->count() > 0)
                        <tfoot class="thead-light font-weight-bold">
                            <tr>
                                <td colspan="3" class="text-right">Total ({{ number_format($summary['total_orders']) }} orders)</td>
                                <td class="text-right">{{ \App\CentralLogics\Helpers::format_currency($summary['total_order_amount']) }}</td>
                                <td class="text-right">{{ \App\CentralLogics\Helpers::format_currency($summary['total_store_expense'] ?? 0) }}</td>
                                <td class="text-right">{{ \App\CentralLogics\Helpers::format_currency($summary['total_tax'] ?? 0) }}</td>
                                <td class="text-right">-</td>
                                <td class="text-right text-warning">{{ \App\CentralLogics\Helpers::format_currency($summary['total_platform_commission']) }}</td>
                                <td class="text-right text-success">{{ \App\CentralLogics\Helpers::format_currency($summary['total_net_earning']) }}</td>
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
            <div class="card-footer">
                {!! $transactions->links() !!}
            </div>
        </div>
    </div>
@endsection
