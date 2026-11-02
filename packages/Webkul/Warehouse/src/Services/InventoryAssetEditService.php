<?php

namespace Webkul\Warehouse\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Webkul\Invoice\Models\DeliveryOrderInventoryAllocation;
use Webkul\Warehouse\Models\InventoryAsset;
use Webkul\Warehouse\Models\InventoryAssetMaintenance;
use Webkul\Warehouse\Models\InventoryStockMovement;

class InventoryAssetEditService
{
    public const MANUAL_STATUSES = ['available', 'damaged', 'missing', 'maintenance', 'retired'];

    public const CONDITIONS = ['good', 'fair', 'damaged'];

    public function context(InventoryAsset $asset): array
    {
        $state = $this->state($asset);

        return [
            'assetRevision' => $this->revision($state),
            'activeAllocations' => $state['allocations']->load('deliveryOrder'),
            'manualChanges' => InventoryStockMovement::with('performedBy')
                ->where('inventory_asset_id', $asset->id)->where('reference_type', 'asset_adjustment')
                ->orderByDesc('id')->limit(10)->get(),
        ];
    }

    /** Metadata, lifecycle, maintenance and the movement ledger commit together. */
    public function save(int $id, array $input, int $actor): InventoryAsset
    {
        return DB::transaction(function () use ($id, $input, $actor) {
            $asset = InventoryAsset::lockForUpdate()->findOrFail($id);
            $before = $this->state($asset);
            $hasState = array_key_exists('status', $input) || array_key_exists('condition', $input);
            foreach (['asset_code', 'barcode_value', 'serial_number', 'change_reason'] as $key) {
                if (isset($input[$key]) && is_string($input[$key])) {
                    $input[$key] = trim($input[$key]);
                }
            }
            if ($hasState) {
                $input['status'] ??= null;
                $input['condition'] ??= null;
            }
            $data = Validator::make($input, [
                'asset_code' => ['required', 'string', 'max:50', Rule::unique('inventory_assets', 'asset_code')->ignore($id)],
                'barcode_value' => ['nullable', 'string', 'max:100', Rule::unique('inventory_assets', 'barcode_value')->ignore($id)],
                'serial_number' => ['nullable', 'string', 'max:150', Rule::unique('inventory_assets', 'serial_number')->ignore($id)],
                'purchase_date' => ['nullable', 'date'],
                'purchase_price' => ['nullable', 'numeric', 'min:0'],
                'notes' => ['nullable', 'string'],
                'status' => ['sometimes', 'required', Rule::in(array_merge(self::MANUAL_STATUSES, DeliveryOrderInventoryAllocation::ACTIVE_STATUSES))],
                'condition' => ['sometimes', 'required', Rule::in(self::CONDITIONS)],
                'asset_revision' => [Rule::requiredIf($hasState), 'nullable', 'regex:/^[a-f0-9]{64}$/'],
                'change_reason' => ['nullable', 'string', 'min:5', 'max:2000'],
            ])->validate();
            if (! empty($data['asset_revision'])) {
                $this->ensure(hash_equals($this->revision($before), $data['asset_revision']), 'asset_revision',
                    'Data asset, alokasi, atau maintenance berubah sejak form dibuka. Muat ulang halaman dan periksa data terbaru.');
            }
            $status = $data['status'] ?? $asset->status;
            $condition = $data['condition'] ?? $asset->condition;
            $changed = $status !== $asset->status || $condition !== $asset->condition;
            $activeJobs = $before['maintenances']->where('status', 'in_progress')->values();
            $createJob = $hasState && $status === 'maintenance' && $activeJobs->isEmpty()
                && ($changed || ! empty($data['change_reason']));
            $needsAdjustment = $changed || $createJob;

            if ($needsAdjustment) {
                $this->ensure(DB::table('users')->where('id', $actor)->exists(), 'actor', 'Pengguna perubahan asset tidak ditemukan.');
                $this->ensure($asset->item?->isSerialized() === true, 'status', 'Perubahan ini hanya untuk asset serialized.');
                $this->ensure(trim((string) ($data['change_reason'] ?? '')) !== '', 'change_reason', 'Isi alasan perubahan status atau kondisi asset.');
                $this->assertRelations($asset, $before, $status, $condition);
                if ($status === 'available') {
                    $this->ensure(in_array($condition, ['good', 'fair'], true), 'condition', 'Asset Available harus berkondisi Good atau Fair.');
                }
                if (in_array($status, ['damaged', 'retired'], true)) {
                    $this->ensure($condition === 'damaged', 'condition', 'Status Damaged / Retired harus berkondisi Damaged.');
                }
                if ($status === 'retired') {
                    abort_unless(bouncer()->hasPermission('inventory.maintenance.retire'), 403);
                }
                if ($createJob) {
                    abort_unless(bouncer()->hasPermission('inventory.maintenance.start'), 403);
                }
                if ($activeJobs->isNotEmpty() && $status === 'available') {
                    abort_unless(bouncer()->hasPermission('inventory.maintenance.complete'), 403);
                }
            }

            $barcode = ($data['barcode_value'] ?? '') ?: $data['asset_code'];
            // Validate the fallback barcode too, after normalization.
            $this->ensure(! InventoryAsset::where('barcode_value', $barcode)->where('id', '<>', $id)->exists(), 'barcode_value', 'Barcode sudah digunakan asset lain.');
            $asset->update([
                'asset_code' => $data['asset_code'], 'barcode_value' => $barcode,
                'serial_number' => ($data['serial_number'] ?? '') ?: null,
                'purchase_date' => $data['purchase_date'] ?? null,
                'purchase_price' => $data['purchase_price'] ?? null, 'notes' => $data['notes'] ?? null,
            ]);

            if ($needsAdjustment) {
                $job = $activeJobs->first();
                $reason = $data['change_reason'];
                if ($createJob) {
                    $job = InventoryAssetMaintenance::create([
                        'inventory_asset_id' => $id, 'status' => 'in_progress', 'problem' => $reason,
                        'repair_cost' => 0, 'started_by' => $actor, 'started_at' => now(),
                    ]);
                    $job->update(['reference_number' => sprintf('MNT-%06d', $job->id)]);
                    $asset->update(['status' => $status, 'condition' => $condition]);
                } elseif ($job && $status === 'available') {
                    app(InventoryMaintenanceService::class)->complete($job, $condition, $job->technician_name,
                        trim(($job->repair_notes ? $job->repair_notes."\n" : '').'Manual asset edit: '.$reason), (float) $job->repair_cost, $actor);
                } elseif ($job && $status === 'retired') {
                    app(InventoryMaintenanceService::class)->retire($job, $reason, $actor);
                } else {
                    $asset->update(['status' => $status, 'condition' => $condition]);
                }
                $asset->refresh();
                InventoryStockMovement::create([
                    'inventory_item_id' => $asset->inventory_item_id, 'inventory_asset_id' => $id,
                    'warehouse_id' => $asset->warehouse_id, 'warehouse_location_id' => $asset->warehouse_location_id,
                    'movement_type' => 'asset_adjustment', 'quantity' => 1,
                    'from_status' => $before['asset']['status'], 'to_status' => $asset->status,
                    'reference_type' => 'asset_adjustment', 'reference_id' => $id, 'reference_number' => $asset->asset_code,
                    'performed_by' => $actor, 'occurred_at' => now(),
                    'notes' => $reason."\n".sprintf('Manual edit. Status: %s -> %s. Condition: %s -> %s.%s',
                        strtoupper($before['asset']['status']), strtoupper($asset->status),
                        strtoupper($before['asset']['condition']), strtoupper($asset->condition),
                        $job ? ' Maintenance: '.$job->reference_number.'.' : ''),
                ]);
            }

            return $asset->fresh();
        }, 3);
    }

    private function assertRelations(InventoryAsset $asset, array $state, string $status, string $condition): void
    {
        $allocations = $state['allocations'];
        $jobs = $state['maintenances']->where('status', 'in_progress');
        $this->ensure($jobs->count() <= 1, 'status', 'Asset mempunyai lebih dari satu maintenance aktif. Periksa riwayat maintenance terlebih dahulu.');
        if ($allocations->isNotEmpty()) {
            $numbers = $allocations->load('deliveryOrder')->map(fn ($a) => $a->deliveryOrder?->delivery_order_number ?: '#'.$a->delivery_order_id)->unique()->implode(', ');
            $this->ensure($allocations->count() === 1 && $status === $allocations->first()->status
                && $condition === $asset->condition && $jobs->isEmpty(), 'status',
                'Asset masih terikat Surat Jalan '.$numbers.'. Gunakan alokasi / return Surat Jalan untuk mengubah status atau kondisi.');
        } else {
            $this->ensure(in_array($status, self::MANUAL_STATUSES, true), 'status',
                'Status Allocated, Picked, Out, dan Return Pending harus berasal dari alokasi Surat Jalan aktif.');
        }
        if ($jobs->isNotEmpty()) {
            $this->ensure($asset->status === 'maintenance' || $status === 'maintenance', 'status',
                'Maintenance aktif tidak sesuai status asset. Sinkronkan status ke Maintenance sebelum menyelesaikan atau menutupnya.');
            $this->ensure(in_array($status, ['maintenance', 'available', 'retired'], true), 'status',
                'Maintenance aktif harus tetap Maintenance, diselesaikan menjadi Available, atau ditutup sebagai Retired.');
        }
    }

    private function state(InventoryAsset $asset): array
    {
        return [
            'asset' => $asset->getAttributes(),
            'allocations' => DeliveryOrderInventoryAllocation::where('inventory_asset_id', $asset->id)
                ->whereIn('status', DeliveryOrderInventoryAllocation::ACTIVE_STATUSES)->orderBy('id')->get(),
            'maintenances' => InventoryAssetMaintenance::where('inventory_asset_id', $asset->id)->orderBy('id')->get(),
            'movement_version' => (int) InventoryStockMovement::where('inventory_asset_id', $asset->id)->max('id'),
        ];
    }

    private function revision(array $state): string
    {
        $state['allocations'] = $state['allocations']->map(fn ($row) => $row->getAttributes())->all();
        $state['maintenances'] = $state['maintenances']->map(fn ($row) => $row->getAttributes())->all();

        return hash('sha256', json_encode($state, JSON_THROW_ON_ERROR));
    }

    private function ensure(bool $condition, string $field, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }
}
