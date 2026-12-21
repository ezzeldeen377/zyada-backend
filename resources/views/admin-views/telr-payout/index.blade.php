@extends('layouts.admin.app')

@section('title', 'Telr Automated Vendor Payouts')

@section('content')
<div class="content container-fluid">
    <div class="page-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h1 class="page-header-title">
            <span>Telr Automated Vendor Payouts</span>
        </h1>
        <form action="{{ route('admin.transactions.telr-payouts.sync') }}" method="POST">
            @csrf
            <button type="submit" class="btn btn--primary">Sync All Enabled Stores with Telr API</button>
        </form>
    </div>

    <div class="card">
        <div class="card-header d-flex flex-wrap gap-2">
            @foreach(['all' => 'All', 'verified_and_deducted' => 'Verified & Deducted', 'mismatch_flagged' => 'Mismatch Flagged', 'failed' => 'Failed', 'received' => 'Received'] as $key => $label)
                <a href="{{ route('admin.transactions.telr-payouts.index', ['status' => $key]) }}"
                   class="btn btn-sm {{ $status === $key ? 'btn--primary' : 'btn-outline-secondary' }}">{{ $label }}</a>
            @endforeach
        </div>
        <div class="table-responsive">
            <table class="table table-borderless table-thead-bordered table-nowrap card-table">
                <thead class="thead-light">
                    <tr>
                        <th>Telr Payout ID</th>
                        <th>Store</th>
                        <th>Telr Account ID</th>
                        <th>Webhook Amt</th>
                        <th>Verified Amt</th>
                        <th>Status</th>
                        <th>Notes / Reason</th>
                        <th>Deducted At</th>
                        <th class="text-center">Action</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($payouts as $payout)
                        <tr>
                            <td><code>{{ $payout->telr_payout_id }}</code></td>
                            <td>{{ $payout->store?->name ?? 'Unmapped' }}</td>
                            <td><code>{{ $payout->telr_account_id }}</code></td>
                            <td>{{ $payout->webhook_amount !== null ? number_format($payout->webhook_amount, 2) : '-' }} {{ $payout->currency }}</td>
                            <td>{{ $payout->verified_amount !== null ? number_format($payout->verified_amount, 2) : '-' }} {{ $payout->currency }}</td>
                            <td>
                                <span class="badge badge-soft-{{ $payout->status === 'verified_and_deducted' ? 'success' : ($payout->status === 'mismatch_flagged' ? 'warning' : 'danger') }}">
                                    {{ $payout->status }}
                                </span>
                            </td>
                            <td class="text-wrap" style="max-width: 280px;">{{ $payout->mismatch_reason ?: 'Verified against Telr Accounts API' }}</td>
                            <td>{{ $payout->deducted_at ? $payout->deducted_at->format('Y-m-d H:i') : '-' }}</td>
                            <td class="text-center">
                                @if($payout->status !== 'verified_and_deducted')
                                    <form action="{{ route('admin.transactions.telr-payouts.reverify', $payout->id) }}" method="POST">
                                        @csrf
                                        <button type="submit" class="btn btn-sm btn-outline-primary">Re-Verify</button>
                                    </form>
                                @else
                                    <span class="text-success">Done</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="text-center py-4 text-muted">No Telr vendor payout records yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-footer">
            {!! $payouts->links() !!}
        </div>
    </div>
</div>
@endsection
