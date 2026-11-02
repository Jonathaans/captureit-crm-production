<?php

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use Webkul\Admin\DataGrids\Inventory\InventoryMovementDataGrid;
use Webkul\Admin\Http\Controllers\Inventory\InventoryAlertController;
use Webkul\Admin\Http\Controllers\Inventory\InventoryDashboardController;
use Webkul\Installer\Http\Middleware\CanInstall;
use Webkul\Invoice\Models\DeliveryOrder;
use Webkul\Invoice\Models\DeliveryOrderInventoryAllocation;
use Webkul\Invoice\Models\DeliveryOrderItem;
use Webkul\Invoice\Services\DeliveryOrderInventoryAllocationService;
use Webkul\Invoice\Services\DeliveryOrderReturnService;
use Webkul\Invoice\Services\DeliveryOrderWarehouseReleaseService;
use Webkul\User\Models\Role;
use Webkul\User\Models\User;
use Webkul\Warehouse\Models\InventoryAsset;
use Webkul\Warehouse\Models\InventoryAssetMaintenance;
use Webkul\Warehouse\Models\InventoryItem;
use Webkul\Warehouse\Models\InventoryStockMovement;
use Webkul\Warehouse\Models\InventoryStockOpnameSession;
use Webkul\Warehouse\Services\InventoryAssetEditService;
use Webkul\Warehouse\Services\InventoryMaintenanceService;
use Webkul\Warehouse\Services\InventoryStockOpnameService;

uses(TestCase::class);

beforeEach(function () {
    $this->previousConnection = DB::getDefaultConnection();
    config(['database.connections.asset_edit_test' => [
        'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
    ], 'app.key' => str_repeat('a', 32)]);
    DB::setDefaultConnection('asset_edit_test');
    Schema::clearResolvedInstance('db.schema');
    $this->travelTo(now()->parse('2026-11-02 10:00:00'));
    Event::fake();
    $this->withoutMiddleware(CanInstall::class);
    foreach (['warehouses', 'warehouse_locations', 'users'] as $name) {
        Schema::create($name, function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
        });
    }
    Schema::create('attributes', function (Blueprint $table) {
        $table->increments('id');
        $table->string('code');
        $table->string('entity_type');
        $table->boolean('quick_add')->default(false);
        $table->integer('sort_order')->default(0);
    });
    Schema::create('delivery_orders', function (Blueprint $table) {
        $table->increments('id');
        $table->string('delivery_order_number');
        $table->string('status')->default('draft');
        $table->unsignedInteger('invoice_id')->nullable();
        $table->unsignedInteger('quote_id')->nullable();
        $table->date('event_date')->nullable();
        $table->date('delivery_date')->nullable();
        $table->dateTime('issued_at')->nullable();
        $table->dateTime('delivered_at')->nullable();
        $table->dateTime('returned_at')->nullable();
        foreach (['project_code', 'project_name', 'customer_name'] as $key) {
            $table->string($key)->nullable();
        }
        $table->text('notes')->nullable();
        $table->timestamps();
    });
    foreach ([
        'database/migrations/2026_08_28_120500_create_inventory_items_table.php',
        'database/migrations/2026_08_28_120510_create_inventory_assets_table.php',
        'database/migrations/2026_08_28_120520_create_inventory_stock_movements_table.php',
        'database/migrations/2026_08_31_102700_create_inventory_asset_maintenances_table.php',
        'database/migrations/2026_08_27_114340_create_delivery_order_items_table.php',
        'database/migrations/2026_08_28_140110_add_inventory_item_id_to_delivery_order_items.php',
        'database/migrations/2026_08_28_145000_create_delivery_order_inventory_allocations_table.php',
        'database/migrations/2026_08_28_153500_add_picking_out_to_delivery_order_inventory_allocations.php',
        'database/migrations/2026_08_28_160000_add_return_checkin_to_delivery_order_inventory_allocations.php',
        'database/migrations/2026_08_31_130000_create_inventory_stock_opname_tables.php',
        'packages/Webkul/Core/src/Database/Migrations/2021_03_12_060658_create_core_config_table.php',
    ] as $migration) {
        (require base_path($migration))->up();
    }
    Schema::table('delivery_order_items', fn (Blueprint $table) => $table->boolean('requires_inventory')->default(true));
    DB::table('warehouses')->insert(['id' => 1, 'name' => 'Main Warehouse']);
    DB::table('users')->insert(['id' => 7, 'name' => 'Warehouse Editor']);
    $this->actingAs(assetEditUser(), 'user');
    InventoryItem::create(['id' => 1, 'code' => 'CAM', 'name' => 'Camera', 'tracking_type' => 'serialized', 'unit' => 'unit', 'warehouse_id' => 1]);
    InventoryItem::create(['id' => 2, 'code' => 'RIBBON', 'name' => 'Ribbon', 'tracking_type' => 'quantity', 'unit' => 'roll', 'warehouse_id' => 1, 'quantity_on_hand' => 20]);
    foreach ([1, 2] as $id) {
        InventoryAsset::create(['id' => $id, 'inventory_item_id' => 1, 'asset_code' => 'CAM-00'.$id, 'barcode_value' => 'CAM-00'.$id,
            'warehouse_id' => 1, 'status' => 'available', 'condition' => 'good', 'notes' => 'Original']);
    }
    $this->service = app(InventoryAssetEditService::class);
});

afterEach(function () {
    $this->travelBack();
    DB::purge('asset_edit_test');
    DB::setDefaultConnection($this->previousConnection);
    Schema::clearResolvedInstance('db.schema');
});

function assetEditUser(?array $permissions = null): User
{
    return (new User)->forceFill(['id' => 7, 'name' => 'Warehouse Editor', 'status' => 1])
        ->setRelation('role', (new Role)->forceFill(['permission_type' => $permissions === null ? 'all' : 'custom', 'permissions' => $permissions ?? []]));
}

function assetEditPayload(array $changes = [], int $id = 1): array
{
    $asset = InventoryAsset::findOrFail($id);

    return array_replace($asset->only(['asset_code', 'barcode_value', 'serial_number', 'purchase_date', 'purchase_price', 'notes', 'status', 'condition']), [
        'asset_revision' => app(InventoryAssetEditService::class)->context($asset)['assetRevision'],
        'change_reason' => 'Pemeriksaan fisik dan koreksi pencatatan asset',
    ], $changes);
}

function assetEditOrder(): array
{
    $next = DeliveryOrder::count() + 1;
    $order = DeliveryOrder::create(['delivery_order_number' => 'SJ-TEST-'.$next, 'status' => 'draft', 'project_name' => 'Event']);
    $item = DeliveryOrderItem::create(['delivery_order_id' => $order->id, 'inventory_item_id' => 1, 'name' => 'Camera', 'quantity' => 1, 'unit' => 'unit', 'requires_inventory' => true]);

    return [$order, $item];
}

function assetEditSnapshot(): array
{
    return collect(['inventory_assets', 'inventory_items', 'inventory_asset_maintenances', 'inventory_stock_movements', 'delivery_order_inventory_allocations'])
        ->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->toJson()])->all();
}

it('renders native editable lifecycle fields and records actor reason and before after state without changing other stock', function () {
    $response = $this->get(route('admin.inventory.assets.edit', 1))->assertOk();
    $dom = new DOMDocument;
    @$dom->loadHTML($response->getContent());
    $xpath = new DOMXPath($dom);
    expect($xpath->query('//select[@name="status"]/option[@value="available"][@selected]')->length)->toBe(1)
        ->and($xpath->query('//select[@name="condition"]/option')->length)->toBe(3)
        ->and($xpath->query('//textarea[@name="change_reason"]')->length)->toBe(1)
        ->and($xpath->query('//input[@name="asset_revision"]')->length)->toBe(1);
    $other = InventoryAsset::find(2)->getAttributes();
    $input = assetEditPayload(['status' => 'damaged', 'condition' => 'damaged', 'change_reason' => 'Kabel kamera terputus saat pemeriksaan', 'notes' => 'Updated metadata']);
    $this->put(route('admin.inventory.assets.update', 1), $input)->assertRedirect(route('admin.inventory.assets.edit', 1))->assertSessionHasNoErrors();
    $asset = InventoryAsset::find(1);
    $movement = InventoryStockMovement::sole();
    expect($asset->status)->toBe('damaged')->and($asset->condition)->toBe('damaged')
        ->and($asset->notes)->toBe('Updated metadata')->and($movement->from_status)->toBe('available')
        ->and($movement->to_status)->toBe('damaged')->and($movement->performed_by)->toBe(7)
        ->and($movement->reference_type)->toBe('asset_adjustment')->and($movement->reference_id)->toBe(1)
        ->and($movement->reference_number)->toBe('CAM-001')->and($movement->notes)->toContain($input['change_reason'], 'GOOD -> DAMAGED')
        ->and($movement->occurred_at->format('Y-m-d H:i:s'))->toBe('2026-11-02 10:00:00')
        ->and(InventoryAsset::find(2)->getAttributes())->toBe($other)
        ->and((float) InventoryItem::find(2)->quantity_on_hand)->toBe(20.0)
        ->and(InventoryAsset::available()->count())->toBe(1);
    $dashboard = app(InventoryDashboardController::class)->index()->getData();
    expect($dashboard['summary']['available'])->toBe(1)->and($dashboard['summary']['damaged'])->toBe(1);
    $this->get(route('admin.inventory.assets.edit', 1))->assertOk()->assertSee('Riwayat perubahan manual')
        ->assertSee('Warehouse Editor')->assertSee($input['change_reason'])->assertSee('GOOD -&gt; DAMAGED', false);
    $this->service->save(1, assetEditPayload(), 7);
    expect(InventoryStockMovement::count())->toBe(1);
});

it('audits a condition-only change and escapes its reason in both asset history and movements', function () {
    $reason = '<img src=x onerror=alert(1)> hasil pemeriksaan';
    $this->service->save(1, assetEditPayload(['condition' => 'fair', 'change_reason' => $reason]), 7);
    expect(InventoryAsset::find(1)->status)->toBe('available')->and(InventoryAsset::find(1)->condition)->toBe('fair')
        ->and(InventoryAsset::available()->count())->toBe(2)
        ->and(InventoryStockMovement::sole()->notes)->toContain('GOOD -> FAIR');
    $this->get(route('admin.inventory.assets.edit', 1))->assertOk()->assertSee($reason)->assertDontSee($reason, false);
    $grid = app(InventoryMovementDataGrid::class);
    $grid->prepareColumns();
    $notes = collect($grid->getColumns())->first(fn ($column) => $column->getIndex() === 'notes');
    expect(($notes->getClosure())((object) ['notes' => $reason]))->toBe(e($reason));
});

it('supports missing recovery retirement and recommission corrections while preserving historical return records', function () {
    [$order, $item] = assetEditOrder();
    $allocation = DeliveryOrderInventoryAllocation::create(['delivery_order_id' => $order->id, 'delivery_order_item_id' => $item->id,
        'inventory_item_id' => 1, 'inventory_asset_id' => 1, 'tracking_type' => 'serialized', 'status' => 'returned', 'return_condition' => 'missing', 'returned_quantity' => 0]);
    $history = $allocation->fresh()->getAttributes();
    foreach ([['missing', 'good'], ['available', 'fair'], ['retired', 'damaged'], ['available', 'good']] as [$status, $condition]) {
        $this->service->save(1, assetEditPayload(compact('status', 'condition')), 7);
        expect(InventoryAsset::find(1)->status)->toBe($status)->and(InventoryAsset::find(1)->condition)->toBe($condition);
    }
    expect($allocation->fresh()->getAttributes())->toBe($history)->and(InventoryStockMovement::count())->toBe(4)
        ->and((float) InventoryItem::find(2)->quantity_on_hand)->toBe(20.0);
});

it('protects active delivery allocations and still allows unchanged metadata editing', function (string $status) {
    [$order, $item] = assetEditOrder();
    $allocation = app(DeliveryOrderInventoryAllocationService::class)->allocateSerializedAsset($order, $item, InventoryAsset::find(1), 7);
    DB::table('delivery_order_inventory_allocations')->where('id', $allocation->id)->update(['status' => $status]);
    DB::table('inventory_assets')->where('id', 1)->update(['status' => $status]);
    $before = assetEditSnapshot();
    $this->put(route('admin.inventory.assets.update', 1), assetEditPayload(['status' => 'available', 'condition' => 'fair', 'notes' => 'Must roll back']))
        ->assertSessionHasErrors('status');
    expect(assetEditSnapshot())->toBe($before);
    $this->service->save(1, assetEditPayload(['notes' => 'Metadata while in use', 'change_reason' => null]), 7);
    expect(InventoryAsset::find(1)->notes)->toBe('Metadata while in use')->and($allocation->fresh()->status)->toBe($status);
    $page = $this->get(route('admin.inventory.assets.edit', 1))->assertOk()->assertSee('SJ-TEST-1');
    $dom = new DOMDocument;
    @$dom->loadHTML($page->getContent());
    $xpath = new DOMXPath($dom);
    expect($xpath->query('//select[@name="condition"][@disabled]')->length)->toBe(1)
        ->and($xpath->query('//select[@name="status"]/option[@value="available"][@disabled]')->length)->toBe(1);
})->with(['allocated', 'picked', 'out', 'return_pending']);

it('can repair a mismatched asset status only to its existing allocation without altering the Surat Jalan', function () {
    [$order, $item] = assetEditOrder();
    $allocation = app(DeliveryOrderInventoryAllocationService::class)->allocateSerializedAsset($order, $item, InventoryAsset::find(1), 7);
    DB::table('inventory_assets')->where('id', 1)->update(['status' => 'available']);
    $original = $allocation->fresh()->getAttributes();
    $this->service->save(1, assetEditPayload(['status' => 'allocated']), 7);
    expect(InventoryAsset::find(1)->status)->toBe('allocated')->and($allocation->fresh()->getAttributes())->toBe($original)
        ->and($order->fresh()->status)->toBe('draft');
});

it('continues the real allocation issue return and reuse flow after manual corrections', function () {
    $this->service->save(1, assetEditPayload(['status' => 'damaged', 'condition' => 'damaged']), 7);
    [$order, $item] = assetEditOrder();
    $allocator = app(DeliveryOrderInventoryAllocationService::class);
    expect(fn () => $allocator->allocateSerializedAsset($order, $item, InventoryAsset::find(1), 7))->toThrow(ValidationException::class);
    $this->service->save(1, assetEditPayload(['status' => 'available', 'condition' => 'fair']), 7);
    $allocation = $allocator->allocateSerializedAsset($order, $item, InventoryAsset::find(1), 7);
    app(DeliveryOrderWarehouseReleaseService::class)->releaseOnIssue($order, 7);
    $order->update(['status' => 'delivered']);
    $returns = app(DeliveryOrderReturnService::class);
    $returns->scanReturnSerialized($order, $allocation->fresh(), 7);
    expect(fn () => $this->service->save(1, assetEditPayload(['status' => 'available']), 7))->toThrow(ValidationException::class);
    $returns->finalizeReturnBatch($order->fresh(), [$allocation->id => 'damaged'], [], 7, [$allocation->id => 'Retak setelah event']);
    expect(InventoryAsset::find(1)->status)->toBe('damaged')->and($allocation->fresh()->status)->toBe('returned');
    $historicalReturn = $allocation->fresh()->getAttributes();
    $this->service->save(1, assetEditPayload(['status' => 'available', 'condition' => 'good']), 7);
    [$nextOrder, $nextItem] = assetEditOrder();
    $allocator->allocateSerializedAsset($nextOrder, $nextItem, InventoryAsset::find(1), 7);
    expect($allocation->fresh()->getAttributes())->toBe($historicalReturn)
        ->and(InventoryAsset::find(1)->status)->toBe('allocated')
        ->and((float) InventoryItem::find(2)->quantity_on_hand)->toBe(20.0);
});

it('opens and completes real maintenance records from manual edits without losing repair costs or history', function () {
    $this->service->save(1, assetEditPayload(['status' => 'maintenance']), 7);
    $job = InventoryAssetMaintenance::sole();
    expect($job->status)->toBe('in_progress')->and($job->started_by)->toBe(7)->and($job->reference_number)->toBe('MNT-000001')
        ->and(InventoryAsset::find(1)->status)->toBe('maintenance');
    $job->update(['repair_cost' => 125000, 'technician_name' => 'Teknisi', 'repair_notes' => 'Catatan awal perbaikan']);
    $startedAt = $job->started_at;
    $this->service->save(1, assetEditPayload(['status' => 'available', 'condition' => 'fair']), 7);
    $job->refresh();
    expect($job->status)->toBe('completed')->and($job->completed_by)->toBe(7)->and($job->result_condition)->toBe('fair')
        ->and((float) $job->repair_cost)->toBe(125000.0)->and($job->technician_name)->toBe('Teknisi')
        ->and($job->repair_notes)->toContain('Catatan awal perbaikan', 'Manual asset edit:')
        ->and($job->started_at->eq($startedAt))->toBeTrue()
        ->and(InventoryAssetMaintenance::where('status', 'in_progress')->count())->toBe(0)
        ->and(InventoryAsset::find(1)->isAvailable())->toBeTrue()
        ->and(InventoryStockMovement::where('reference_type', 'asset_adjustment')->count())->toBe(2)
        ->and(InventoryStockMovement::where('movement_type', 'maintenance_completed')->count())->toBe(1);
    expect(fn () => app(InventoryMaintenanceService::class)->complete($job, 'good', null, null, 0, 7))->toThrow(ValidationException::class);
});

it('closes an active maintenance as retired and preserves that history when an asset is later recommissioned', function () {
    $this->service->save(1, assetEditPayload(['status' => 'maintenance', 'condition' => 'damaged']), 7);
    $job = InventoryAssetMaintenance::sole();
    $this->service->save(1, assetEditPayload(['status' => 'retired', 'condition' => 'damaged']), 7);
    expect($job->fresh()->status)->toBe('retired')->and($job->fresh()->retired_by)->toBe(7)
        ->and($job->fresh()->retirement_reason)->toBe('Pemeriksaan fisik dan koreksi pencatatan asset');
    $history = $job->fresh()->getAttributes();
    $this->service->save(1, assetEditPayload(['status' => 'available', 'condition' => 'good']), 7);
    expect($job->fresh()->getAttributes())->toBe($history)->and(InventoryAsset::find(1)->status)->toBe('available');
});

it('rejects contradictory conditions orphan operational statuses and missing audit details atomically', function (array $changes, string $error) {
    $before = assetEditSnapshot();
    $this->put(route('admin.inventory.assets.update', 1), assetEditPayload($changes + ['notes' => 'Rejected metadata']))->assertSessionHasErrors($error);
    expect(assetEditSnapshot())->toBe($before);
})->with([
    'available damaged' => [['condition' => 'damaged'], 'condition'],
    'damaged good' => [['status' => 'damaged'], 'condition'],
    'retired good' => [['status' => 'retired'], 'condition'],
    'orphan allocated' => [['status' => 'allocated'], 'status'],
    'orphan out' => [['status' => 'out'], 'status'],
    'unknown status' => [['status' => 'custom status'], 'status'],
    'unknown condition' => [['condition' => 'broken'], 'condition'],
    'blank reason' => [['condition' => 'fair', 'change_reason' => '  '], 'change_reason'],
    'short reason' => [['condition' => 'fair', 'change_reason' => 'x'], 'change_reason'],
    'missing version' => [['condition' => 'fair', 'asset_revision' => null], 'asset_revision'],
]);

it('keeps maintenance active until an allowed completion and rejects damaged or missing exits', function (string $target) {
    $this->service->save(1, assetEditPayload(['status' => 'maintenance', 'condition' => 'damaged']), 7);
    $before = assetEditSnapshot();
    $this->put(route('admin.inventory.assets.update', 1), assetEditPayload(['status' => $target]))->assertSessionHasErrors('status');
    expect(assetEditSnapshot())->toBe($before);
})->with(['missing', 'damaged']);

it('requires asset edit and keeps existing maintenance start complete and retirement permissions', function () {
    $url = route('admin.inventory.assets.update', 1);
    $this->actingAs(assetEditUser(['inventory', 'inventory.assets']), 'user');
    $this->putJson($url, assetEditPayload(['condition' => 'fair']))->assertUnauthorized();
    $permissions = ['inventory', 'inventory.assets', 'inventory.assets.edit'];
    $this->actingAs(assetEditUser($permissions), 'user');
    $this->put($url, assetEditPayload(['condition' => 'fair']))->assertRedirect()->assertSessionHasNoErrors();
    $before = assetEditSnapshot();
    $this->putJson($url, assetEditPayload(['status' => 'maintenance']))->assertForbidden();
    expect(assetEditSnapshot())->toBe($before);
    $this->actingAs(assetEditUser(), 'user');
    $this->service->save(1, assetEditPayload(['status' => 'maintenance']), 7);
    $this->actingAs(assetEditUser($permissions), 'user');
    $before = assetEditSnapshot();
    $this->putJson($url, assetEditPayload(['status' => 'available']))->assertForbidden();
    $this->putJson($url, assetEditPayload(['status' => 'retired', 'condition' => 'damaged']))->assertForbidden();
    expect(assetEditSnapshot())->toBe($before);
});

it('rejects stale forms even after a same-time round trip back to the original lifecycle state', function () {
    $stale = assetEditPayload(['notes' => 'Must not overwrite current notes']);
    $this->service->save(1, assetEditPayload(['status' => 'damaged', 'condition' => 'damaged']), 7);
    $this->service->save(1, assetEditPayload(['status' => 'available', 'condition' => 'good']), 7);
    $before = assetEditSnapshot();
    $this->put(route('admin.inventory.assets.update', 1), $stale)->assertRedirect(route('admin.inventory.assets.edit', 1))
        ->assertSessionHasErrors('asset_revision');
    expect(assetEditSnapshot())->toBe($before);
});

it('rolls back metadata lifecycle maintenance and movements if the manual audit cannot be written', function (string $action) {
    if ($action !== 'start') {
        $this->service->save(1, assetEditPayload(['status' => 'maintenance', 'condition' => 'damaged']), 7);
    }
    $input = assetEditPayload(match ($action) {
        'start' => ['status' => 'maintenance'],
        'complete' => ['status' => 'available', 'condition' => 'fair'],
        'retire' => ['status' => 'retired', 'condition' => 'damaged'],
    } + ['notes' => 'Must roll back']);
    $before = assetEditSnapshot();
    DB::statement("CREATE TRIGGER reject_manual_asset_audit BEFORE INSERT ON inventory_stock_movements WHEN NEW.reference_type = 'asset_adjustment' BEGIN SELECT RAISE(ABORT, 'Audit unavailable'); END");
    expect(fn () => $this->service->save(1, $input, 7))->toThrow(QueryException::class);
    expect(assetEditSnapshot())->toBe($before);
})->with(['start', 'complete', 'retire']);

it('uses the newest manual damage reason in alerts and lets later return damage take precedence', function () {
    [$order, $item] = assetEditOrder();
    $base = ['delivery_order_id' => $order->id, 'delivery_order_item_id' => $item->id, 'inventory_item_id' => 1, 'inventory_asset_id' => 1,
        'tracking_type' => 'serialized', 'status' => 'returned', 'return_condition' => 'damaged', 'checked_in_at' => now()];
    DeliveryOrderInventoryAllocation::create($base + ['return_notes' => 'Old event damage']);
    $this->service->save(1, assetEditPayload(['status' => 'damaged', 'condition' => 'damaged', 'change_reason' => 'New manual damage inspection']), 7);
    $alert = app(InventoryAlertController::class)->index()->getData()['alerts']->firstWhere('type', 'damaged_asset');
    expect($alert['damage_reason'])->toContain('New manual damage inspection')->and($alert['damage_reference'])->toBe('CAM-001');
    DeliveryOrderInventoryAllocation::create($base + ['return_notes' => 'Later event damage']);
    InventoryStockMovement::create(['inventory_item_id' => 1, 'inventory_asset_id' => 1, 'warehouse_id' => 1, 'quantity' => 1,
        'movement_type' => 'damaged', 'from_status' => 'return_pending', 'to_status' => 'damaged', 'reference_type' => 'delivery_order',
        'reference_id' => $order->id, 'reference_number' => $order->delivery_order_number, 'performed_by' => 7, 'occurred_at' => now()]);
    $alert = app(InventoryAlertController::class)->index()->getData()['alerts']->firstWhere('type', 'damaged_asset');
    expect($alert['damage_reason'])->toBe('Later event damage')->and($alert['damage_reference'])->toBe('SJ-TEST-1');
});

it('does not let stock opname overwrite a manual lifecycle change made after its snapshot', function (array $changes) {
    $session = InventoryStockOpnameSession::create(['warehouse_id' => 1, 'status' => 'review', 'created_by' => 7]);
    DB::table('inventory_stock_opname_entries')->insert(['stock_opname_session_id' => $session->id, 'inventory_asset_id' => 1, 'inventory_item_id' => 1,
        'entry_type' => 'serialized', 'expected_presence' => true, 'expected_status' => 'available', 'expected_condition' => 'good', 'result' => 'missing']);
    $this->service->save(1, assetEditPayload($changes), 7);
    app(InventoryStockOpnameService::class)->finalize($session, 7);
    expect(InventoryAsset::find(1)->status)->toBe($changes['status'] ?? 'available')
        ->and(InventoryAsset::find(1)->condition)->toBe($changes['condition'])
        ->and(InventoryStockMovement::where('movement_type', 'stock_opname_missing')->count())->toBe(0)
        ->and(InventoryStockMovement::where('reference_type', 'asset_adjustment')->count())->toBe(1);
})->with([
    'status changed' => [['status' => 'damaged', 'condition' => 'damaged']],
    'condition only changed' => [['condition' => 'fair']],
]);

it('keeps metadata-only clients compatible and ignores forged stock ownership and audit actor fields', function () {
    $input = assetEditPayload(['notes' => 'Metadata only', 'warehouse_id' => 999, 'inventory_item_id' => 2, 'performed_by' => 999]);
    unset($input['status'], $input['condition'], $input['asset_revision'], $input['change_reason']);
    $this->put(route('admin.inventory.assets.update', 1), $input)->assertRedirect()->assertSessionHasNoErrors();
    $asset = InventoryAsset::find(1);
    expect($asset->notes)->toBe('Metadata only')->and($asset->warehouse_id)->toBe(1)
        ->and($asset->inventory_item_id)->toBe(1)->and($asset->status)->toBe('available')
        ->and(InventoryStockMovement::count())->toBe(0);
    $this->service->save(1, assetEditPayload(['condition' => 'fair', 'performed_by' => 999]), 7);
    expect(InventoryStockMovement::sole()->performed_by)->toBe(7);
});

it('rejects duplicate active relations and inconsistent maintenance without partially saving metadata', function (string $case) {
    if ($case === 'allocation') {
        [$order, $item] = assetEditOrder();
        $allocation = app(DeliveryOrderInventoryAllocationService::class)->allocateSerializedAsset($order, $item, InventoryAsset::find(1), 7);
        [$otherOrder, $otherItem] = assetEditOrder();
        $allocation->replicate()->fill(['delivery_order_id' => $otherOrder->id, 'delivery_order_item_id' => $otherItem->id])->save();
    } else {
        $this->service->save(1, assetEditPayload(['status' => 'maintenance']), 7);
        if ($case === 'duplicate maintenance') {
            InventoryAssetMaintenance::sole()->replicate()->fill(['reference_number' => 'MNT-SECOND'])->save();
        } else {
            DB::table('inventory_assets')->where('id', 1)->update(['status' => 'available']);
        }
    }
    $before = assetEditSnapshot();
    $this->put(route('admin.inventory.assets.update', 1), assetEditPayload(['status' => 'damaged', 'condition' => 'damaged', 'notes' => 'Rejected']))
        ->assertSessionHasErrors('status');
    expect(assetEditSnapshot())->toBe($before);
})->with(['allocation', 'duplicate maintenance', 'mismatched maintenance']);

it('repairs the asset side of a single active maintenance relation without starting a duplicate job', function () {
    $this->service->save(1, assetEditPayload(['status' => 'maintenance']), 7);
    $job = InventoryAssetMaintenance::sole()->getAttributes();
    DB::table('inventory_assets')->where('id', 1)->update(['status' => 'available']);
    $this->service->save(1, assetEditPayload(['status' => 'maintenance']), 7);
    expect(InventoryAsset::find(1)->status)->toBe('maintenance')
        ->and(InventoryAssetMaintenance::sole()->getAttributes())->toBe($job);
});

it('protects a stale form after allocation and release even when the asset returns to Available', function () {
    $stale = assetEditPayload(['condition' => 'fair']);
    [$order, $item] = assetEditOrder();
    $allocator = app(DeliveryOrderInventoryAllocationService::class);
    $allocator->allocateSerializedAsset($order, $item, InventoryAsset::find(1), 7);
    $allocator->releaseItem($order, $item, 7);
    expect(InventoryAsset::find(1)->status)->toBe('available');
    $before = assetEditSnapshot();
    $this->put(route('admin.inventory.assets.update', 1), $stale)->assertSessionHasErrors('asset_revision');
    expect(assetEditSnapshot())->toBe($before);
});
