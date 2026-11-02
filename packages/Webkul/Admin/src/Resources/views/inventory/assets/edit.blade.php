<x-admin::layouts>
    <x-slot:title>
        Edit Inventory Asset
    </x-slot>

    <form
        method="POST"
        action="{{ route('admin.inventory.assets.update', $asset->id) }}"
        class="grid gap-4"
    >
        @csrf
        @method('PUT')
        <input type="hidden" name="asset_revision" value="{{ $assetRevision }}">

        <div class="flex items-center justify-between gap-4 max-sm:flex-wrap">
            <div>
                <p class="text-xl font-bold text-gray-800 dark:text-white">
                    {{ $asset->asset_code }}
                </p>

                <p class="mt-1 text-sm text-gray-500">
                    {{ $asset->item?->code }} — {{ $asset->item?->name }}
                </p>
            </div>

            <div class="flex flex-wrap gap-2">
                <a
                    href="{{ route(
                        'admin.inventory.assets.index',
                        ['inventory_item_id' => $asset->inventory_item_id]
                    ) }}"
                    class="secondary-button"
                >
                    Back to Assets
                </a>

                @if (
                    $asset->status === 'damaged'
                    && bouncer()->hasPermission('inventory.maintenance.start')
                )
                    <a
                        href="{{ route(
                            'admin.inventory.maintenance.create',
                            ['asset_id' => $asset->id]
                        ) }}"
                        class="secondary-button"
                    >
                        Send to Maintenance
                    </a>
                @elseif (
                    $activeMaintenance
                    && bouncer()->hasPermission('inventory.maintenance')
                )
                    <a
                        href="{{ route(
                            'admin.inventory.maintenance.show',
                            $activeMaintenance->id
                        ) }}"
                        class="secondary-button"
                    >
                        Open Maintenance
                    </a>
                @elseif (bouncer()->hasPermission('inventory.maintenance'))
                    <a
                        href="{{ route('admin.inventory.maintenance.index') }}"
                        class="secondary-button"
                    >
                        Repair History
                    </a>
                @endif

                @if (bouncer()->hasPermission('inventory.assets.edit'))
                    <button type="submit" class="primary-button">
                        Save Changes
                    </button>
                @endif
            </div>
        </div>

        @if ($errors->any())
            <div class="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-700">
                <ul class="list-disc pl-5">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="grid grid-cols-4 gap-3 max-lg:grid-cols-2 max-sm:grid-cols-1">
            <div class="rounded-lg border border-gray-200 bg-white p-4 dark:border-gray-800 dark:bg-gray-900">
                <p class="text-xs uppercase text-gray-500">Inventory Item</p>
                <p class="mt-1 font-semibold">
                    {{ $asset->item?->name ?? '-' }}
                </p>
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-4 dark:border-gray-800 dark:bg-gray-900">
                <p class="text-xs uppercase text-gray-500">Status</p>
                <p class="mt-1 font-semibold">
                    {{ ucwords(str_replace('_', ' ', $asset->status)) }}
                </p>
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-4 dark:border-gray-800 dark:bg-gray-900">
                <p class="text-xs uppercase text-gray-500">Condition</p>
                <p class="mt-1 font-semibold">
                    {{ ucfirst($asset->condition) }}
                </p>
            </div>

            <div class="rounded-lg border border-gray-200 bg-white p-4 dark:border-gray-800 dark:bg-gray-900">
                <p class="text-xs uppercase text-gray-500">Warehouse</p>
                <p class="mt-1 font-semibold">
                    {{ $asset->warehouse?->name ?? '-' }}
                </p>
            </div>
        </div>

        <div class="grid gap-4 rounded-lg border border-gray-200 bg-white p-5 dark:border-gray-800 dark:bg-gray-900">
            <div class="rounded-lg border border-blue-200 bg-blue-50 p-3 text-sm text-blue-800">
                Status dan Condition dapat dikoreksi manual dengan alasan perubahan.
                Perubahan tercatat pada Inventory Movements beserta kondisi sebelum/sesudah dan petugasnya.
                Status alokasi / keluar / proses return tetap mengikuti Surat Jalan aktif.
            </div>

            @if ($activeAllocations->isNotEmpty())
                <div class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                    Asset masih terikat Surat Jalan:
                    @foreach ($activeAllocations as $allocation)
                        @if (bouncer()->hasPermission('delivery-orders.view'))
                            <a class="underline" href="{{ route('admin.delivery-orders.show', $allocation->delivery_order_id) }}">{{ $allocation->deliveryOrder?->delivery_order_number ?: '#'.$allocation->delivery_order_id }}</a>
                        @else
                            {{ $allocation->deliveryOrder?->delivery_order_number ?: '#'.$allocation->delivery_order_id }}
                        @endif
                        ({{ strtoupper($allocation->status) }}){{ $loop->last ? '.' : ',' }}
                    @endforeach
                    Gunakan alokasi atau return pada Surat Jalan tersebut untuk mengubah ketersediaan dan hasil pemeriksaan barang.
                </div>
            @endif

            <div class="grid grid-cols-2 gap-4 max-md:grid-cols-1">
                <div>
                    <label for="asset-status" class="mb-1.5 block text-sm font-medium">Status *</label>
                    <select id="asset-status" name="status" required class="w-full rounded-md border px-3 py-2 dark:border-gray-800 dark:bg-gray-900">
                        @foreach (['available', 'damaged', 'missing', 'maintenance', 'retired', 'allocated', 'picked', 'out', 'return_pending'] as $status)
                            @php
                                $operational = in_array($status, ['allocated', 'picked', 'out', 'return_pending']);
                                $selectable = ! $operational || $status === $asset->status || $activeAllocations->contains('status', $status);
                                if ($status !== $asset->status) {
                                    if ($status === 'maintenance' && ! $activeMaintenance && ! bouncer()->hasPermission('inventory.maintenance.start')) $selectable = false;
                                    if ($status === 'retired' && ! bouncer()->hasPermission('inventory.maintenance.retire')) $selectable = false;
                                    if ($activeMaintenance && $status === 'available' && ! bouncer()->hasPermission('inventory.maintenance.complete')) $selectable = false;
                                    if ($activeMaintenance && ! in_array($status, ['maintenance', 'available', 'retired'])) $selectable = false;
                                    if ($activeAllocations->isNotEmpty() && ($activeAllocations->count() !== 1 || $activeAllocations->first()->status !== $status)) $selectable = false;
                                }
                            @endphp
                            <option value="{{ $status }}" @selected(old('status', $asset->status) === $status) @disabled(! $selectable)>{{ ucwords(str_replace('_', ' ', $status)) }}{{ $operational ? ' — mengikuti Surat Jalan' : '' }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="asset-condition" class="mb-1.5 block text-sm font-medium">Condition *</label>
                    @if ($activeAllocations->isNotEmpty())<input type="hidden" name="condition" value="{{ $asset->condition }}">@endif
                    <select id="asset-condition" name="condition" required @disabled($activeAllocations->isNotEmpty()) class="w-full rounded-md border px-3 py-2 dark:border-gray-800 dark:bg-gray-900">
                        @foreach (['good', 'fair', 'damaged'] as $condition)
                            <option value="{{ $condition }}" @selected(old('condition', $asset->condition) === $condition)>{{ ucfirst($condition) }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <p class="text-sm text-gray-600 dark:text-gray-300">
                Available memakai kondisi Good / Fair; Damaged dan Retired memakai kondisi Damaged.
                Memilih Maintenance membuat catatan perbaikan bila belum ada.
                @if ($activeMaintenance)
                    Maintenance aktif {{ $activeMaintenance->reference_number }} akan diselesaikan saat dipilih Available, atau ditutup sebagai Retired; biaya dan catatan sebelumnya dipertahankan.
                @endif
            </p>
            <div>
                <label for="asset-change-reason" class="mb-1.5 block text-sm font-medium">Alasan perubahan status / kondisi</label>
                <textarea id="asset-change-reason" name="change_reason" rows="2" minlength="5" maxlength="2000" class="w-full rounded-md border px-3 py-2 dark:border-gray-800 dark:bg-gray-900" placeholder="Wajib jika status atau kondisi berubah. Contoh: pemeriksaan fisik menunjukkan kerusakan pada kabel.">{{ old('change_reason') }}</textarea>
            </div>

            <div class="grid grid-cols-2 gap-4 max-md:grid-cols-1">
                <div>
                    <label class="mb-1.5 block text-sm font-medium">
                        Asset Code *
                    </label>

                    <input
                        type="text"
                        name="asset_code"
                        value="{{ old('asset_code', $asset->asset_code) }}"
                        class="w-full rounded-md border px-3 py-2 uppercase dark:border-gray-800 dark:bg-gray-900"
                        required
                    >
                </div>

                <div>
                    <label class="mb-1.5 block text-sm font-medium">
                        Barcode
                    </label>

                    <input
                        type="text"
                        name="barcode_value"
                        value="{{ old('barcode_value', $asset->barcode_value) }}"
                        class="w-full rounded-md border px-3 py-2 dark:border-gray-800 dark:bg-gray-900"
                    >
                </div>

                <div>
                    <label class="mb-1.5 block text-sm font-medium">
                        Serial Number
                    </label>

                    <input
                        type="text"
                        name="serial_number"
                        value="{{ old('serial_number', $asset->serial_number) }}"
                        class="w-full rounded-md border px-3 py-2 dark:border-gray-800 dark:bg-gray-900"
                    >
                </div>

                <div>
                    <label class="mb-1.5 block text-sm font-medium">
                        Warehouse Location
                    </label>

                    <input
                        type="text"
                        value="{{ $asset->location?->name ?? 'Not used' }}"
                        class="w-full rounded-md border bg-gray-50 px-3 py-2 text-gray-500 dark:border-gray-800 dark:bg-gray-950"
                        readonly
                    >
                </div>

                <div>
                    <label class="mb-1.5 block text-sm font-medium">
                        Purchase Date
                    </label>

                    <input
                        type="date"
                        name="purchase_date"
                        value="{{ old(
                            'purchase_date',
                            $asset->purchase_date?->format('Y-m-d')
                        ) }}"
                        class="w-full rounded-md border px-3 py-2 dark:border-gray-800 dark:bg-gray-900"
                    >
                </div>

                <div>
                    <label class="mb-1.5 block text-sm font-medium">
                        Purchase Price
                    </label>

                    <input
                        type="number"
                        step="0.01"
                        min="0"
                        name="purchase_price"
                        value="{{ old('purchase_price', $asset->purchase_price) }}"
                        class="w-full rounded-md border px-3 py-2 dark:border-gray-800 dark:bg-gray-900"
                    >
                </div>
            </div>

            <div>
                <label class="mb-1.5 block text-sm font-medium">
                    Notes
                </label>

                <textarea
                    name="notes"
                    rows="4"
                    class="w-full rounded-md border px-3 py-2 dark:border-gray-800 dark:bg-gray-900"
                >{{ old('notes', $asset->notes) }}</textarea>
            </div>
        </div>
    </form>

    @if ($manualChanges->isNotEmpty())
        <section class="mt-4 rounded-lg border border-gray-200 bg-white p-5 dark:border-gray-800 dark:bg-gray-900">
            <h2 class="text-lg font-bold">Riwayat perubahan manual</h2>
            @foreach ($manualChanges as $movement)
                <div class="mt-3 rounded-md border p-3 dark:border-gray-800">
                    <p class="font-semibold">{{ strtoupper($movement->from_status) }} → {{ strtoupper($movement->to_status) }}</p>
                    <p class="mt-1 text-xs text-gray-500">{{ $movement->occurred_at?->format('d M Y H:i') }} · {{ $movement->performedBy?->name ?: 'User #'.$movement->performed_by }}</p>
                    <p class="mt-2 whitespace-pre-line text-sm">{{ $movement->notes }}</p>
                </div>
            @endforeach
            @if (bouncer()->hasPermission('inventory.movements'))
                <a class="mt-3 inline-block text-blue-600 underline" href="{{ route('admin.inventory.movements.index', ['inventory_asset_id' => $asset->id]) }}">Buka seluruh inventory movement</a>
            @endif
        </section>
    @endif

    @if ($asset->maintenances->isNotEmpty())
        <div class="mt-4 rounded-lg border border-gray-200 bg-white p-5 dark:border-gray-800 dark:bg-gray-900">
            <div class="flex items-center justify-between gap-3 max-sm:flex-wrap">
                <div>
                    <p class="text-lg font-bold text-gray-800 dark:text-white">
                        Maintenance History
                    </p>

                    <p class="mt-1 text-xs text-gray-500">
                        Riwayat DAMAGED &rarr; MAINTENANCE &rarr; AVAILABLE / RETIRED.
                    </p>
                </div>

                @if (bouncer()->hasPermission('inventory.maintenance'))
                    <a
                        href="{{ route('admin.inventory.maintenance.index') }}"
                        class="text-sm font-semibold text-blue-600 hover:underline"
                    >
                        View Maintenance Module
                    </a>
                @endif
            </div>

            <div class="mt-4 grid gap-3">
                @foreach ($asset->maintenances->take(10) as $maintenance)
                    <div class="rounded-md border border-gray-200 p-4 dark:border-gray-800">
                        <div class="flex items-center justify-between gap-4 max-sm:flex-wrap">
                            <div>
                                <a
                                    href="{{ route(
                                        'admin.inventory.maintenance.show',
                                        $maintenance->id
                                    ) }}"
                                    class="font-mono font-bold text-blue-600 hover:underline"
                                >
                                    {{ $maintenance->reference_number }}
                                </a>

                                <p class="mt-1 text-xs text-gray-500">
                                    Started:
                                    {{ optional($maintenance->started_at)->format('d M Y H:i') ?: '-' }}
                                </p>
                            </div>

                            <span class="rounded-full px-3 py-1 text-xs font-bold {{
                                $maintenance->status === 'completed'
                                    ? 'bg-green-100 text-green-700'
                                    : (
                                        $maintenance->status === 'retired'
                                            ? 'bg-gray-200 text-gray-700'
                                            : 'bg-yellow-100 text-yellow-700'
                                    )
                            }}">
                                {{ strtoupper(str_replace('_', ' ', $maintenance->status)) }}
                            </span>
                        </div>

                        <p class="mt-3 text-sm text-gray-700 dark:text-gray-300">
                            {{ \Illuminate\Support\Str::limit($maintenance->problem, 160) }}
                        </p>

                        @if ($maintenance->status === 'completed')
                            <p class="mt-2 text-xs text-gray-500">
                                Result:
                                <strong>{{ strtoupper($maintenance->result_condition ?: '-') }}</strong>
                                &middot;
                                Cost:
                                <strong>Rp {{ number_format((float) $maintenance->repair_cost, 0, ',', '.') }}</strong>
                            </p>
                        @elseif ($maintenance->status === 'retired')
                            <p class="mt-2 text-xs font-semibold text-red-600">
                                RETIRED
                            </p>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    @endif


    {{-- MISSING_ASSET_RECOVERY_V1_UI --}}
        {{-- INVENTORY_MISSING_RECOVERY_SCAN_V1 --}}
    @if (
        $asset->status === 'missing'
        && bouncer()->hasPermission('inventory.assets.edit')
    )
        <div class="mt-4 rounded-xl border border-red-200 bg-red-50 p-5 dark:border-red-900 dark:bg-red-950/30">
            <div class="flex items-center justify-between gap-4 max-sm:flex-wrap">
                <div>
                    <p class="text-lg font-bold text-red-800 dark:text-red-200">
                        Missing Asset Recovery
                    </p>

                    <p class="mt-1 text-sm text-red-700 dark:text-red-300">
                        Recovery manual dinonaktifkan. Barang fisik wajib dipindai, lalu kondisi dan lokasi penemuan dikonfirmasi.
                    </p>
                </div>

                <a
                    href="{{ route('admin.inventory.assets.missing-recovery.scan', $asset->id) }}"
                    class="primary-button"
                >
                    Scan Barang Ditemukan
                </a>
            </div>
        </div>
    @endif
</x-admin::layouts>
