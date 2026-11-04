@php
    $manualSettlement = $invoice->manual_settlement;
    $canSettleManually = bouncer()->hasPermission('invoices.manual-settlement') && bouncer()->hasPermission('invoices.view');
    $restoreManualSettlement = old('_transaction_form') === 'manual-settlement';
@endphp

@if ($manualSettlement || ($canSettleManually && $invoice->canSettleManually()))
    <section class="fw-card fw-pad" id="invoice-manual-settlement">
        <div class="fw-between">
            <h3 class="fw-title">Pelunasan Manual</h3>
            @if ($manualSettlement)
                <span class="fw-badge fw-badge-converted">Dicatat</span>
            @endif
        </div>
        @if ($manualSettlement)
            <p class="fw-subtitle">Saldo ditutup Rp {{ number_format((float) $invoice->manual_settlement_amount, 2, ',', '.') }} · {{ $manualSettlement['settled_at'] }}</p>
            <p class="fw-subtitle">Alasan {{ $manualSettlement['reason'] }}</p>
        @else
            <p class="fw-subtitle">Tutup sisa tagihan Rp {{ number_format((float) $invoice->balance_due, 2, ',', '.') }} dan tandai invoice lunas. Penutupan dicatat sebagai penyesuaian saldo.</p>
            <form method="POST" action="{{ route('admin.invoices.manual-settlement.store', $invoice->id) }}" class="finance-form">
                @csrf
                <input type="hidden" name="_transaction_form" value="manual-settlement">
                <input type="hidden" name="balance_due" value="{{ number_format((float) $invoice->balance_due, 4, '.', '') }}">
                @include('admin::invoices.partials.transaction-errors', ['showErrors' => $restoreManualSettlement])
                <label class="fw-field">Alasan menutup saldo *
                    <textarea name="reason" minlength="5" maxlength="500" rows="2" required>{{ $restoreManualSettlement ? old('reason') : '' }}</textarea>
                </label>
                <button type="submit" class="primary-button finance-submit">Tandai Lunas Manual</button>
            </form>
        @endif
    </section>
@endif
