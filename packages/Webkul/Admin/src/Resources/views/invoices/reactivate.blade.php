<x-admin::layouts>
    <x-slot:title>Aktifkan Kembali Invoice</x-slot>
    @include('admin::invoices.partials.workspace-styles')
    <div class="crm-finance-workspace" style="max-width:850px">
        <header class="fw-header">
            <div>
                <a class="fw-link" href="{{ route('admin.invoices.show', $preview['invoice']['id']) }}">&larr; Kembali ke invoice</a>
                <p class="fw-eyebrow" style="margin-top:24px">Pemulihan tagihan</p>
                <h1>Aktifkan Kembali Invoice</h1>
                <p class="fw-subtitle">Periksa kembali tagihan sebelum mengembalikan status event menjadi Confirm.</p>
            </div>
        </header>
        @if ($errors->any())
            <div role="alert" class="rounded-xl bg-red-50 p-4 text-red-800"><ul class="list-disc pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
        @endif
        <section class="fw-card fw-pad">
            <p class="fw-eyebrow">{{ $preview['invoice']['invoice_number'] }}</p>
            <h2 class="fw-title">{{ $preview['invoice']['subject'] ?: '-' }}</h2>
            <div class="fw-divider"></div>
            <dl class="fw-definition">
                <div><dt>Status saat ini</dt><dd>{{ strtoupper($preview['invoice']['status']) }} · {{ strtoupper($preview['invoice']['event_status']) }}</dd></div>
                <div><dt>Status setelah diaktifkan</dt><dd><strong>{{ strtoupper($preview['position']['status']) }} · CONFIRM</strong></dd></div>
                <div><dt>Nilai invoice</dt><dd>Rp {{ number_format((float) $preview['invoice']['grand_total'], 2, ',', '.') }}</dd></div>
                <div><dt>Paid</dt><dd>Rp {{ number_format($preview['position']['paid_amount'], 2, ',', '.') }}</dd></div>
                <div><dt>Balance Due setelah diaktifkan</dt><dd><strong>Rp {{ number_format($preview['position']['balance_due'], 2, ',', '.') }}</strong></dd></div>
                <div><dt>Tanggal invoice</dt><dd>{{ \Carbon\Carbon::parse($preview['invoice']['issued_at'])->format('d M Y') }}</dd></div>
            </dl>
            <p class="fw-note" style="margin-top:24px">Nomor invoice tetap {{ $preview['invoice']['invoice_number'] }}. Tagihan dan piutang kembali dihitung pada Financial Report sesuai tanggal invoice. Tinjau kembali jadwal dan dokumen operasional sebelum melanjutkan event.</p>
        </section>
        @if ($preview['blockers'])
            <div role="alert" class="rounded-xl bg-red-50 p-5 text-red-800">
                <p class="font-semibold">Invoice belum dapat diaktifkan kembali</p>
                <ul class="mt-2 list-disc pl-5">@foreach ($preview['blockers'] as $blocker)<li>{{ $blocker }}</li>@endforeach</ul>
            </div>
        @else
            <form method="POST" action="{{ route('admin.invoices.reactivate.store', $preview['invoice']['id']) }}" class="fw-card fw-pad">
                @csrf
                <input type="hidden" name="expected" value="{{ $preview['fingerprint'] }}">
                <label class="fw-field">Alasan pengaktifan kembali
                    <textarea name="reason" minlength="8" maxlength="2000" required placeholder="Contoh: pembatalan sebelumnya salah dipilih; tagihan ini masih berlaku.">{{ old('reason') }}</textarea>
                </label>
                <label class="fw-check"><input type="checkbox" name="acknowledge" value="1" required>Saya sudah memastikan invoice ini kembali ditagihkan dan tidak menyebabkan tagihan ganda.</label>
                <div class="fw-actions">
                    <button type="submit" class="primary-button">Aktifkan Kembali Invoice</button>
                    <a class="fw-link" href="{{ route('admin.invoices.show', $preview['invoice']['id']) }}">Kembali</a>
                </div>
            </form>
        @endif
    </div>
</x-admin::layouts>
