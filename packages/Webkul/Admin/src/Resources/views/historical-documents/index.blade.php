<x-admin::layouts>
    <x-slot:title>Invoice Lama</x-slot>
    @include('admin::invoices.partials.workspace-styles')
    @include('admin::invoices.partials.document-workspace-styles')

    <div class="crm-finance-workspace fw-documents">
        <header class="fw-header">
            <div>
                <p class="fw-eyebrow">Keuangan</p>
                <h1>Invoice Lama</h1>
                <p class="fw-subtitle">Input Data Lama untuk invoice, quotation, dan pembayaran dengan nomor serta tanggal asli.</p>
            </div>
            <a class="primary-button" href="{{ route('admin.historical-documents.create') }}">Input manual</a>
        </header>

        @include('admin::historical-documents.errors')

        <details class="fw-card fw-details" @if ($errors->any()) open @endif>
            <summary>
                <span>
                    <span class="fw-title">Impor Excel atau CSV</span>
                    <span class="fw-document-description">Unggah beberapa dokumen sekaligus dan periksa hasilnya sebelum menyimpan.</span>
                </span>
            </summary>
            <div class="fw-pad">
                <form class="fw-stack" method="POST" enctype="multipart/form-data" action="{{ route('admin.historical-documents.upload') }}">
                    @csrf
                    <label class="fw-field">
                        File dokumen
                        <input name="file" type="file" accept=".xlsx,.xls,.csv" required aria-describedby="historical-file-help">
                        <span class="fw-muted fw-document-help" id="historical-file-help">XLSX, XLS, atau CSV · Maksimal 2 MB.</span>
                    </label>
                    <div class="fw-actions">
                        <button class="primary-button" type="submit">Unggah dan cocokkan kolom</button>
                        <a class="fw-link" href="{{ route('admin.historical-documents.template') }}">Unduh template ↓</a>
                    </div>
                </form>
            </div>
        </details>

        @if ($invoices !== null)
            <section class="fw-card" aria-labelledby="historical-invoices-title">
                <div class="fw-card-heading fw-between">
                    <div>
                        <h2 class="fw-title" id="historical-invoices-title">Daftar invoice lama</h2>
                        <p class="fw-document-description">Buka nomor invoice untuk melihat detail, pembayaran, dan expense.</p>
                    </div>
                    <span class="fw-badge">{{ $invoices->total() }} invoice</span>
                </div>
                @if ($invoices->count())
                    <div class="fw-scroll" role="region" aria-labelledby="historical-invoices-title" tabindex="0">
                        <table class="fw-table fw-document-table">
                            <thead><tr><th scope="col">Nomor invoice</th><th scope="col">Tanggal terbit</th><th scope="col">Proyek</th><th scope="col">Status bayar</th></tr></thead>
                            <tbody>
                                @foreach ($invoices as $invoice)
                                    @php
                                        [$statusLabel, $statusClass] = match ($invoice->status) {
                                            'paid' => ['Lunas', 'fw-badge-converted'],
                                            'partial' => ['Sebagian', 'fw-badge-issued'],
                                            'unpaid' => ['Belum lunas', ''],
                                            'void' => ['VOID', 'fw-badge-cancelled'],
                                            default => [strtoupper($invoice->status ?? '—'), ''],
                                        };
                                    @endphp
                                    <tr>
                                        <td><a class="fw-link" href="{{ route('admin.invoices.show', $invoice->id) }}">{{ $invoice->invoice_number }}</a></td>
                                        <td>
                                            @if ($invoice->issued_at)
                                                <time datetime="{{ $invoice->issued_at->toDateString() }}">{{ $invoice->issued_at->locale('id')->translatedFormat('d M Y') }}</time>
                                            @else
                                                —
                                            @endif
                                        </td>
                                        <td>{{ $invoice->subject ?: '—' }}</td>
                                        <td><span class="fw-badge {{ $statusClass }}">{{ $statusLabel }}</span></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <div class="fw-empty">
                        <p class="fw-title">Belum ada invoice lama di halaman ini.</p>
                        <p class="fw-document-description">Invoice yang sudah disimpan melalui Input Data Lama akan tampil di sini.</p>
                    </div>
                @endif
                @if ($invoices->hasPages())
                    <div class="fw-pad">{{ $invoices->links() }}</div>
                @endif
            </section>
        @endif

        <details class="fw-card fw-details" @if ($invoices === null || request()->has($batches->getPageName())) open @endif>
            <summary>
                <span>
                    <span class="fw-title" id="historical-batches-title">Riwayat input Anda</span>
                    <span class="fw-document-description">Lihat kembali hasil impor atau lanjutkan input yang belum selesai.</span>
                </span>
            </summary>
            <div class="fw-scroll" role="region" aria-labelledby="historical-batches-title" tabindex="0">
                <table class="fw-table fw-document-table">
                    <thead><tr><th scope="col">Sumber</th><th scope="col">Tanggal input</th><th scope="col">Status</th><th scope="col" class="text-right">Dokumen</th></tr></thead>
                    <tbody>
                        @forelse ($batches as $batch)
                            @php
                                [$batchLabel, $batchClass] = match ($batch->status) {
                                    'mapping' => ['Cocokkan kolom', 'fw-badge-issued'],
                                    'preview' => ['Belum disimpan', 'fw-badge-issued'],
                                    'imported' => ['Tersimpan', 'fw-badge-converted'],
                                    default => [$batch->status, ''],
                                };
                            @endphp
                            <tr>
                                <td><a class="fw-link" href="{{ route('admin.historical-documents.show', $batch->id) }}">{{ $batch->source }}</a></td>
                                <td><time datetime="{{ $batch->created_at->toIso8601String() }}">{{ $batch->created_at->locale('id')->translatedFormat('d M Y, H:i') }}</time></td>
                                <td><span class="fw-badge {{ $batchClass }}">{{ $batchLabel }}</span></td>
                                <td class="fw-number">{{ count($batch->result ?? $batch->payload['documents'] ?? []) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="fw-empty">Belum ada input data lama.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($batches->hasPages())
                <div class="fw-pad">{{ $batches->links() }}</div>
            @endif
        </details>

        <p class="fw-note"><strong>Periode Financial Report.</strong> Nilai tagihan mengikuti tanggal terbit invoice. Uang masuk mengikuti tanggal penerimaan pembayaran.</p>
    </div>
</x-admin::layouts>
