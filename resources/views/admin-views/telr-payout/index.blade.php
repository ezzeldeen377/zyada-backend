@extends('layouts.admin.app')

@section('title', 'Telr Split Payments, Payouts & Sub-Merchant Debits')

@section('content')
<div class="content container-fluid">
    <div class="page-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h1 class="page-header-title">
            <span>Telr Split Payments, Payouts &amp; Sub-Merchant Debits</span>
        </h1>
        <div class="d-flex flex-wrap gap-2">
            <button type="button" class="btn btn-outline-danger" data-toggle="modal" data-target="#manualTelrDebitModal">
                Debit Sub-Merchant Account
            </button>
            <form action="{{ route('admin.transactions.telr-payouts.sync') }}" method="POST">
                @csrf
                <button type="submit" class="btn btn--primary">Sync All Enabled Stores with Telr API</button>
            </form>
        </div>
    </div>

    <ul class="nav nav-tabs mb-3">
        <li class="nav-item">
            <a class="nav-link {{ ($tab ?? 'payouts') === 'payouts' ? 'active' : '' }}"
               href="{{ route('admin.transactions.telr-payouts.index', ['tab' => 'payouts', 'status' => $status]) }}">
                Vendor Payouts
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link {{ ($tab ?? 'payouts') === 'debits' ? 'active' : '' }}"
               href="{{ route('admin.transactions.telr-payouts.index', ['tab' => 'debits']) }}">
                Sub-Merchant Debits (Refunds &amp; Adjustments)
            </a>
        </li>
    </ul>

    @if(($tab ?? 'payouts') === 'debits')
        <div class="card">
            <div class="card-header">
                <h5 class="card-title mb-0">Sub-Merchant Debit Ledger (<code>POST /api/v1/accounts/{accountId}/debit</code>)</h5>
            </div>
            <div class="table-responsive">
                <table class="table table-borderless table-thead-bordered table-nowrap card-table">
                    <thead class="thead-light">
                        <tr>
                            <th>ID</th>
                            <th>Store</th>
                            <th>Order</th>
                            <th>Telr Account ID</th>
                            <th>Trigger</th>
                            <th>Amount</th>
                            <th>Sub-Acct Bal After</th>
                            <th>Main Bal After</th>
                            <th>Status</th>
                            <th>Notes / Error</th>
                            <th class="text-center">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($debits as $debit)
                            <tr>
                                <td>#{{ $debit->id }}</td>
                                <td>{{ $debit->store?->name ?? 'Unmapped' }}</td>
                                <td>
                                    @if($debit->order_id)
                                        <a href="{{ route('admin.order.details', ['id' => $debit->order_id]) }}">#{{ $debit->order_id }}</a>
                                    @else
                                        <span class="text-muted">Manual</span>
                                    @endif
                                </td>
                                <td><code>{{ $debit->telr_account_id }}</code></td>
                                <td><span class="badge badge-soft-info">{{ $debit->trigger_type }}</span></td>
                                <td><strong>{{ number_format($debit->amount, 2) }} {{ $debit->currency }}</strong></td>
                                <td>{{ $debit->debit_balance_after !== null ? number_format($debit->debit_balance_after, 2) : '-' }}</td>
                                <td>{{ $debit->credit_balance_after !== null ? number_format($debit->credit_balance_after, 2) : '-' }}</td>
                                <td>
                                    <span class="badge badge-soft-{{ $debit->status === 'succeeded' ? 'success' : ($debit->status === 'pending' ? 'warning' : 'danger') }}">
                                        {{ $debit->status }}
                                    </span>
                                </td>
                                <td class="text-wrap" style="max-width: 260px;">
                                    {{ $debit->status === 'failed' ? ($debit->error_message ?: $debit->error_code) : $debit->notes }}
                                </td>
                                <td class="text-center">
                                    @if($debit->status !== 'succeeded')
                                        <form action="{{ route('admin.transactions.telr-payouts.debit-retry', $debit->id) }}" method="POST">
                                            @csrf
                                            <button type="submit" class="btn btn-sm btn-outline-primary">Retry</button>
                                        </form>
                                    @else
                                        <span class="text-success">Debited</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="11" class="text-center py-4 text-muted">No sub-merchant debit records yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="card-footer">
                {!! $debits->links() !!}
            </div>
        </div>
    @else
        <div class="card">
            <div class="card-header d-flex flex-wrap gap-2">
                @foreach(['all' => 'All', 'verified_and_deducted' => 'Verified & Deducted', 'mismatch_flagged' => 'Mismatch Flagged', 'failed' => 'Failed', 'received' => 'Received'] as $key => $label)
                    <a href="{{ route('admin.transactions.telr-payouts.index', ['tab' => 'payouts', 'status' => $key]) }}"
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
    @endif
</div>

<!-- Manual Sub-Merchant Debit Modal -->
<div class="modal fade" id="manualTelrDebitModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <form action="{{ route('admin.transactions.telr-payouts.debit') }}" method="POST">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title">Debit Sub-Merchant Telr Balance</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="modal-body">
                    <div class="form-group">
                        <label class="input-label">Store (Linked Telr Sub-Account)</label>
                        <select name="store_id" class="form-control" required>
                            <option value="">-- Select Store --</option>
                            @foreach($linkedStores as $s)
                                <option value="{{ $s->id }}">{{ $s->name }} (Account: {{ $s->telr_account_id }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="input-label">Debit Amount (AED)</label>
                        <input type="number" name="amount" class="form-control" step="0.01" min="0.01" placeholder="e.g. 50.00" required>
                    </div>
                    <div class="form-group mb-0">
                        <label class="input-label">Notes / Reason</label>
                        <input type="text" name="notes" class="form-control" maxlength="255" placeholder="e.g. Fee collection or refund adjustment" required>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger">Confirm Debit</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection
