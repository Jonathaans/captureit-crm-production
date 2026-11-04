<x-admin::layouts>
    <x-slot:title>Ubah Tanggal Dokumen</x-slot>
    @include('admin::invoices.partials.workspace-styles')
    @include('admin::invoices.partials.document-workspace-styles')

    @php
        $isInvoice = $documentType === 'invoice';
        $documentLabel = $isInvoice ? 'Invoice' : 'Quotation';
        $deadlineLabel = $isInvoice ? 'Jatuh tempo' : 'Berlaku sampai';
        $backUrl = route($isInvoice ? 'admin.invoices.show' : 'admin.quotes.edit', $document->id);
        $dateLabel = fn (?string $value) => $value ? \Carbon\Carbon::parse($value)->locale('id')->translatedFormat('d M Y') : '—';
    @endphp

    <div class="crm-finance-workspace fw-documents">
        <header class="fw-header">
            <div>
                <p class="fw-eyebrow">{{ $documentLabel }} · {{ $state['number'] ?? 'Belum bernomor' }}</p>
                <h1>Ubah Tanggal Dokumen</h1>
                <p class="fw-subtitle">Nomor baru mengikuti urutan bulan tujuan. Koreksi dalam bulan yang sama mempertahankan nomor sekarang.</p>
            </div>
            <a class="secondary-button" href="{{ $backUrl }}">← Kembali ke {{ $documentLabel }}</a>
        </header>

        @include('admin::historical-documents.errors')

        <div class="fw-document-grid">
            <form class="fw-card fw-pad fw-stack" action="{{ route('admin.document-dates.update', [$documentType, $document->id]) }}" method="POST">
                @csrf
                @method('PUT')
                <input type="hidden" name="fingerprint" value="{{ $fingerprint }}">

                <div>
                    <h2 class="fw-title">Tanggal dan alasan koreksi</h2>
                    <p class="fw-document-description">Catatan koreksi akan muncul bersama tanggal dan nomor sebelum serta sesudah perubahan.</p>
                </div>

                <div class="fw-form-grid">
                    <label class="fw-field">
                        Tanggal dokumen baru
                        <input id="corrected-document-date" name="date" type="date" required max="{{ today()->toDateString() }}"
                            value="{{ old('date', $state['date']) }}" data-current-date="{{ $state['date'] }}" data-has-number="{{ $state['number'] ? '1' : '0' }}"
                            aria-describedby="document-number-hint" @error('date') aria-invalid="true" @enderror>
                    </label>
                    <label class="fw-field">
                        {{ $deadlineLabel }}
                        <input name="deadline" type="date" value="{{ old('deadline', $state['deadline']) }}"
                            aria-describedby="document-deadline-help" @error('deadline') aria-invalid="true" @enderror>
                        <span class="fw-muted fw-document-help" id="document-deadline-help">Sesuaikan jika lebih awal dari tanggal dokumen baru.</span>
                    </label>
                </div>

                <p class="fw-note" id="document-number-hint" role="status">Jika bulan berubah, CRM menentukan nomor berikutnya saat koreksi disimpan.</p>

                <label class="fw-field">
                    Alasan koreksi
                    <textarea name="reason" required minlength="5" maxlength="500" rows="3"
                        placeholder="Contoh: menyesuaikan tanggal dengan dokumen asli." @error('reason') aria-invalid="true" @enderror>{{ old('reason') }}</textarea>
                </label>

                <div class="fw-actions fw-document-footer">
                    <button class="primary-button" type="submit">Simpan Koreksi</button>
                </div>
            </form>

            <aside class="fw-card fw-pad" aria-labelledby="current-document-title">
                <h2 class="fw-title" id="current-document-title">Dokumen saat ini</h2>
                <dl class="fw-document-summary">
                    <div><dt class="fw-muted">Nomor {{ strtolower($documentLabel) }}</dt><dd>{{ $state['number'] ?? '—' }}</dd></div>
                    <div><dt class="fw-muted">Tanggal dokumen</dt><dd>{{ $dateLabel($state['date']) }}</dd></div>
                    <div><dt class="fw-muted">{{ $deadlineLabel }}</dt><dd>{{ $dateLabel($state['deadline']) }}</dd></div>
                </dl>
                @if ($isInvoice)
                    <p class="fw-note mt-4"><strong>Dampak ke Financial Report.</strong> Nilai tagihan mengikuti tanggal terbit baru. Pembayaran dan expense mengikuti tanggal transaksinya.</p>
                @endif
            </aside>
        </div>

        @if ($history->isNotEmpty())
            <section class="fw-card" aria-labelledby="document-date-history-title">
                <div class="fw-card-heading">
                    <h2 class="fw-title" id="document-date-history-title">Riwayat koreksi tanggal</h2>
                </div>
                <div class="fw-scroll" role="region" aria-labelledby="document-date-history-title" tabindex="0">
                    <table class="fw-table fw-document-table">
                        <thead><tr><th scope="col">Dicatat oleh</th><th scope="col">Sebelum</th><th scope="col">Sesudah</th><th scope="col">Alasan</th></tr></thead>
                        <tbody>
                            @foreach ($history as $entry)
                                @php
                                    $before = json_decode($entry->old_values, true);
                                    $after = json_decode($entry->new_values, true);
                                @endphp
                                <tr>
                                    <td>
                                        {{ $entry->user_name }}
                                        <small>{{ \Carbon\Carbon::parse($entry->created_at)->locale('id')->translatedFormat('d M Y, H:i') }}</small>
                                    </td>
                                    @foreach ([$before, $after] as $values)
                                        <td><strong>{{ $values['number'] ?? '—' }}</strong><small>{{ $dateLabel($values['date'] ?? null) }}</small></td>
                                    @endforeach
                                    <td>{{ $after['reason'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
    </div>

    @push('scripts')
        <script>
            (() => {
                const formatMonth = new Intl.DateTimeFormat('id-ID', { month: 'long', year: 'numeric', timeZone: 'UTC' });
                const updateHint = () => {
                    const date = document.getElementById('corrected-document-date');
                    const hint = document.getElementById('document-number-hint');
                    if (!date || !hint) return;

                    if (!date.value || !date.validity.valid || date.value === date.dataset.currentDate) {
                        hint.textContent = 'Pilih tanggal baru untuk melihat dampaknya pada nomor dokumen.';
                        return;
                    }

                    const month = date.value.slice(0, 7);
                    const sameMonth = month === date.dataset.currentDate.slice(0, 7);
                    const period = formatMonth.format(new Date(month + '-01T00:00:00Z'));
                    hint.textContent = sameMonth && date.dataset.hasNumber === '1'
                        ? 'Periode tetap ' + period + '. Nomor dokumen tetap sama.'
                        : 'Periode tujuan ' + period + '. CRM menentukan nomor berikutnya saat disimpan.';
                };

                document.addEventListener('input', event => {
                    if (event.target.id === 'corrected-document-date') updateHint();
                });
                updateHint();
            })();
        </script>
    @endpush
</x-admin::layouts>
