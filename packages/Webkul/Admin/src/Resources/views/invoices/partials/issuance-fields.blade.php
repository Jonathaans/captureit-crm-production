@php
    $numberMode = old('invoice_number_mode', 'auto');
    $invoiceDate = old('invoice_issued_at', now()->toDateString());
@endphp

<fieldset data-invoice-issuance style="margin:20px 0;padding:20px;border:1px solid var(--fw-line);border-radius:12px">
    <legend class="fw-title" style="padding:0 8px">Tanggal &amp; nomor invoice</legend>
    <div class="fw-form-grid">
        <label class="fw-field">Tanggal invoice
            <input name="invoice_issued_at" type="date" required max="{{ now()->toDateString() }}" value="{{ $invoiceDate }}">
        </label>
        <label class="fw-field">Penomoran
            <select name="invoice_number_mode" data-invoice-number-mode>
                <option value="auto" @selected($numberMode === 'auto')>Auto — lanjutkan urutan bulan invoice</option>
                <option value="manual" @selected($numberMode === 'manual')>Manual — ketik nomor sendiri</option>
            </select>
        </label>
        <label class="fw-field" style="grid-column:1 / -1">Nomor invoice manual
            <input name="invoice_number" type="text" maxlength="30" autocomplete="off" value="{{ old('invoice_number') }}" placeholder="Contoh: 2610-0128 atau INV 2610-0128" @disabled($numberMode !== 'manual') @required($numberMode === 'manual')>
        </label>
    </div>
    <p class="fw-muted" style="margin-top:14px">Pilih Manual untuk mengisi nomor sendiri. Auto melanjutkan nomor tertinggi yang pernah digunakan pada bulan tanggal invoice. Nomor manual harus sesuai bulan tersebut dan belum pernah digunakan. Setelah nomor manual tersimpan, Auto mengikuti urutan tertinggi.</p>
</fieldset>

@pushOnce('styles')
    <style>
        .crm-finance-workspace [data-invoice-issuance] input:disabled { background:var(--fw-soft); color:var(--fw-muted); cursor:not-allowed; }
    </style>
@endPushOnce

@pushOnce('scripts')
    <script>
        document.addEventListener('change', (event) => {
            if (! event.target.matches('[data-invoice-number-mode]')) return;

            const input = event.target.closest('[data-invoice-issuance]').querySelector('[name="invoice_number"]');
            input.disabled = event.target.value !== 'manual';
            input.required = event.target.value === 'manual';
            if (! input.disabled) input.focus();
        });
    </script>
@endPushOnce
