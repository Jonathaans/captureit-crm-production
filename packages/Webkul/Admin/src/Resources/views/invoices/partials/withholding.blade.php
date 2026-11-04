@php
    $withholdingProof = $invoice->withholding_verification;
    $canVerifyWithholding = bouncer()->hasPermission('invoices.withholding') && bouncer()->hasPermission('invoices.view');
    $restoreWithholding = old('_transaction_form') === 'withholding';
@endphp

@if ($withholdingProof || ($canVerifyWithholding && $invoice->canVerifyWithholding()))
    <section class="fw-card fw-pad" id="invoice-withholding">
        <div class="fw-between">
            <h3 class="fw-title">Bukti Potong</h3>
            @if ($withholdingProof)
                <span class="fw-badge fw-badge-converted">Terverifikasi</span>
            @endif
        </div>
        @if ($withholdingProof)
            <p class="fw-subtitle">PPh terverifikasi Rp {{ number_format((float) $invoice->verified_withholding_amount, 2, ',', '.') }} · {{ $withholdingProof['verified_at'] }}</p>
            @if ($canVerifyWithholding)
                <a class="fw-link" href="{{ route('admin.invoices.withholding.proof', $invoice->id) }}">Unduh bukti potong {{ $withholdingProof['reference_number'] }}</a>
            @endif
        @else
            <p class="fw-subtitle">Periksa dokumen pelanggan sebelum menyimpan. Nominal terverifikasi mengurangi sisa tagihan sebagai potongan pajak.</p>
            <form method="POST" action="{{ route('admin.invoices.withholding.verify', $invoice->id) }}" enctype="multipart/form-data" class="finance-form">
                @csrf
                <input type="hidden" name="_transaction_form" value="withholding">
                @include('admin::invoices.partials.transaction-errors', ['showErrors' => $restoreWithholding])
                <label class="fw-field">Nominal pada bukti potong (Rp) *
                    <input name="amount" type="number" min="0.01" step="0.01" max="{{ $invoice->balance_due }}" required value="{{ $restoreWithholding ? old('amount') : '' }}">
                </label>
                <label class="fw-field">Nomor bukti potong *
                    <input name="reference_number" maxlength="100" required value="{{ $restoreWithholding ? old('reference_number') : '' }}">
                </label>
                <label class="fw-field">File bukti potong *
                    <input name="receipt" type="file" accept=".pdf,.jpg,.jpeg,.png" required>
                    <span class="finance-help">PDF, JPG, atau PNG · maksimal 5 MB.</span>
                </label>
                <label class="fw-check"><input name="confirmed" value="1" type="checkbox" required> Saya telah memeriksa dokumen dan nominal potongannya.</label>
                <button type="submit" class="primary-button finance-submit">Verifikasi Bukti Potong</button>
            </form>
        @endif
    </section>
@endif
