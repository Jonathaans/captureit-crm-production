<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\HistoricalDocumentDatabase;
use Tests\TestCase;
use Webkul\Admin\Http\Controllers\Invoice\FinancialReportController;
use Webkul\Admin\Services\FlexibleQuoteBillingService;
use Webkul\Core\Support\DocumentNumbers;
use Webkul\Installer\Http\Middleware\CanInstall;
use Webkul\Invoice\Models\Invoice;
use Webkul\Invoice\Models\Payment;
use Webkul\Quote\Models\Quote;
use Webkul\User\Models\Role;
use Webkul\User\Models\User;

uses(TestCase::class);

beforeEach(function (): void {
    $this->previousConnection = DB::getDefaultConnection();
    config(['database.connections.invoice_issuance_test' => [
        'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
    ], 'app.key' => str_repeat('a', 32)]);
    DB::setDefaultConnection('invoice_issuance_test');
    Schema::clearResolvedInstance('db.schema');
    $this->travelTo(now()->parse('2026-11-10 12:00:00'));
    DB::connection()->getPdo()->sqliteCreateFunction('YEAR', fn ($date) => (int) substr($date, 0, 4));
    DB::connection()->getPdo()->sqliteCreateFunction('MONTH', fn ($date) => (int) substr($date, 5, 2));
    HistoricalDocumentDatabase::createFinancialSchema();
    (require base_path('database/migrations/2026_09_01_130000_create_crm_hardening_core_tables.php'))->up();
    DB::table('users')->insert(['id' => 1, 'name' => 'Admin Sales']);
    $role = (new Role)->forceFill(['permission_type' => 'all']);
    $this->actingAs((new User)->forceFill(['id' => 1, 'name' => 'Admin Sales', 'status' => 1])->setRelation('role', $role), 'user');
    $this->withoutMiddleware(CanInstall::class);

    $this->quote = Quote::create([
        'quote_number' => 'QT 2611-0001', 'subject' => 'Acara Pelanggan', 'business_unit' => 'capture_it',
        'grand_total' => 10000000, 'sub_total' => 10000000, 'event_date' => '2026-11-20',
        'payment_term' => 'DP 30%, sisa sebelum event', 'bill_to_person_name' => 'Pelanggan',
    ]);
    $this->quote->items()->create([
        'name' => 'Photobooth', 'sku' => 'PB', 'day' => 1, 'unit' => 'day', 'quantity' => 1,
        'equipment_quantity' => 1, 'price' => 10000000, 'total' => 10000000,
    ]);
    $this->input = [
        'billing_type' => 'down_payment', 'billing_method' => 'nominal', 'billing_amount' => 3000000,
        'issued_at' => '2026-11-10', 'due_at' => '2026-11-17', 'payment_term' => 'DP 30%, sisa sebelum event',
    ];
    $this->issuance = ['invoice_number_mode' => 'manual', 'invoice_number' => '2610-0128', 'invoice_issued_at' => '2026-10-31'];
    $this->receipt = ['amount' => 3000000, 'paid_at' => '2026-11-10 10:00:00', 'payment_method' => 'Transfer'];
    $this->billing = app(FlexibleQuoteBillingService::class);
    $this->proforma = $this->billing->createFromQuote($this->quote, $this->input, 1);
});

afterEach(function (): void {
    $this->travelBack();
    DB::purge('invoice_issuance_test');
    DB::setDefaultConnection($this->previousConnection);
    Schema::clearResolvedInstance('db.schema');
});

it('issues a backdated manual invoice through either conversion form and retries without consuming another number', function (string $action) {
    $this->get(route('admin.proformas.show', $this->proforma->id))->assertOk()
        ->assertSee('Tanggal &amp; nomor invoice', false)->assertSee('invoice_number_mode')->assertSee('Manual — ketik nomor sendiri');
    $payload = $this->issuance + ($action === 'approve' ? ['event_confirmed' => 1] : $this->receipt);
    $url = route('admin.proformas.'.$action, $this->proforma->id);
    $this->postJson($url, $payload)->assertRedirect(route('admin.proformas.show', $this->proforma->id));
    $this->postJson($url, $payload)->assertRedirect();
    $invoice = Invoice::firstOrFail();
    expect(Invoice::count())->toBe(1)->and($invoice->invoice_number)->toBe('INV 2610-0128')
        ->and($invoice->issued_at->toDateString())->toBe('2026-10-31')
        ->and($invoice->created_at->toDateString())->toBe('2026-11-10')
        ->and($invoice->status)->toBe($action === 'approve' ? 'unpaid' : 'paid')
        ->and(Payment::count())->toBe($action === 'approve' ? 0 : 1)
        ->and($this->proforma->fresh()->invoice_id)->toBe($invoice->id)
        ->and($this->proforma->fresh()->issued_at->toDateString())->toBe('2026-11-10')
        ->and(DB::table('crm_document_numbers')->where('type', 'invoice')->pluck('number')->all())->toBe(['INV 2610-0128']);
    $audit = DB::table('crm_audit_logs')->where('table_name', 'invoices')->where('action', 'created')->first();
    expect(json_decode($audit->new_values, true)['invoice_number'])->toBe('INV 2610-0128')
        ->and($audit->user_id)->toBe(1);

    $report = app(FinancialReportController::class);
    $october = $report->index(Request::create('/', 'GET', ['year' => 2026, 'month' => 10]))->getData()['financialSummary'];
    $november = $report->index(Request::create('/', 'GET', ['year' => 2026, 'month' => 11]))->getData()['financialSummary'];
    expect($october['invoiced'])->toBe(3000000.0)->and($october['received'])->toBe(0.0)
        ->and($november['invoiced'])->toBe(0.0)->and($november['received'])->toBe($action === 'approve' ? 0.0 : 3000000.0);

    $settlement = $this->billing->createFromQuote($this->quote, array_replace($this->input, ['billing_type' => 'settlement']), 1);
    $this->postJson(route('admin.proformas.approve', $settlement->id), [
        'event_confirmed' => 1, 'invoice_number_mode' => 'auto', 'invoice_issued_at' => '2026-10-31',
        'invoice_number' => 'ignored stale manual value',
    ])->assertRedirect();
    expect($settlement->fresh()->invoice->invoice_number)->toBe('INV 2610-0129')
        ->and((float) $settlement->fresh()->invoice->grand_total)->toBe(7000000.0);
})->with(['approve', 'payment']);

it('continues auto numbering from the highest used number in the selected month', function (string $mode, string $manualNumber) {
    Invoice::create(['invoice_number' => 'INV 2610-0200', 'status' => 'void', 'issued_at' => '2026-10-01']);
    $this->postJson(route('admin.proformas.approve', $this->proforma->id), [
        'event_confirmed' => 1, 'invoice_number_mode' => $mode, 'invoice_number' => $manualNumber,
        'invoice_issued_at' => '2026-10-31',
    ])->assertRedirect();
    $invoice = $this->proforma->fresh()->invoice;
    expect($invoice->invoice_number)->toBe($mode === 'manual' ? 'INV 2610-0128' : 'INV 2610-0201');
    $settlement = $this->billing->createFromQuote($this->quote, array_replace($this->input, ['billing_type' => 'settlement']), 1);
    $next = $this->billing->approveProforma($settlement, 1, issuance: ['invoice_issued_at' => '2026-10-31']);
    expect($next->invoice_number)->toBe($mode === 'manual' ? 'INV 2610-0201' : 'INV 2610-0202')
        ->and(app(DocumentNumbers::class)->nextForDate('invoice', now()))->toBe('INV 2611-0001');
})->with([['manual', ' inv-2610-000128 '], ['auto', '']]);

it('rejects manual numbers already used by live void or reserved documents', function (string $source, string $existing) {
    if ($source === 'registry') {
        DB::transaction(function () use ($existing) {
            $numbers = app(DocumentNumbers::class);
            $numbers->lock('invoice');
            $numbers->reserve('invoice', $existing);
        });
    } else {
        Invoice::create(['invoice_number' => $existing, 'status' => $source, 'issued_at' => '2026-10-01']);
    }
    $invoiceCount = Invoice::count();
    $reservationCount = DB::table('crm_document_numbers')->count();
    $this->postJson(route('admin.proformas.payment', $this->proforma->id), $this->receipt + $this->issuance)
        ->assertUnprocessable()->assertJsonValidationErrors('invoice_number');
    expect(Invoice::count())->toBe($invoiceCount)->and(Payment::count())->toBe(0)
        ->and(DB::table('crm_document_numbers')->count())->toBe($reservationCount)
        ->and($this->proforma->fresh()->status)->toBe('issued');
})->with([
    ['unpaid', 'INV 2610-0128'], ['void', 'INV 2610-0128'],
    ['paid', 'inv-2610-0128'], ['unpaid', 'INV 2610-128'], ['registry', 'INV 2610-0128'],
]);

it('validates the chosen number and period before saving any invoice', function (array $overrides, string $field) {
    $this->postJson(route('admin.proformas.approve', $this->proforma->id), ['event_confirmed' => 1] + array_replace($this->issuance, $overrides))
        ->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(Invoice::count())->toBe(0)->and(DB::table('crm_document_numbers')->count())->toBe(0)
        ->and($this->proforma->fresh()->status)->toBe('issued');
})->with([
    [['invoice_number' => '2611-0128'], 'invoice_number'],
    [['invoice_number' => 'QT 2610-0128'], 'invoice_number'],
    [['invoice_number' => '2610-0000'], 'invoice_number'],
    [['invoice_number' => '2610-12x8'], 'invoice_number'],
    [['invoice_number' => null], 'invoice_number'],
    [['invoice_number' => ['2610-0128']], 'invoice_number'],
    [['invoice_number' => '2610-'.str_repeat('9', 22)], 'invoice_number'],
    [['invoice_number_mode' => 'invalid'], 'invoice_number_mode'],
    [['invoice_issued_at' => '2026-10-32'], 'invoice_issued_at'],
    [['invoice_issued_at' => '2026-11-11'], 'invoice_issued_at'],
]);

it('respects closed invoice periods for both numbering modes', function (string $mode) {
    DB::table('financial_period_locks')->insert(['period' => '2026-10', 'starts_at' => '2026-10-01', 'ends_at' => '2026-10-31']);
    $this->postJson(route('admin.proformas.approve', $this->proforma->id), ['event_confirmed' => 1] + array_replace($this->issuance, ['invoice_number_mode' => $mode]))
        ->assertUnprocessable()->assertJsonValidationErrors('invoice_issued_at');
    expect(Invoice::count())->toBe(0)->and(DB::table('crm_document_numbers')->count())->toBe(0);
})->with(['auto', 'manual']);

it('keeps the manual input and payment form open when a browser submission has a numbering error', function () {
    $page = route('admin.proformas.show', $this->proforma->id);
    $this->from($page)->post(route('admin.proformas.payment', $this->proforma->id), $this->receipt + array_replace($this->issuance, ['invoice_number' => '2611-0128']))
        ->assertRedirect($page)->assertSessionHasErrors('invoice_number');
    $response = $this->get($page)->assertOk()->assertSee('value="2611-0128"', false)->assertSee('value="manual" selected', false)
        ->assertSee('Gunakan nomor sesuai tanggal invoice');
    preg_match_all('/<details[^>]*>/', $response->getContent(), $details);
    expect($details[0][0])->not->toContain('open')->and($details[0][1])->toContain('open');
});

it('prevents a settlement invoice from being backdated before its DP invoice', function () {
    $this->billing->approveProforma($this->proforma, 1);
    $settlement = $this->billing->createFromQuote($this->quote, array_replace($this->input, ['billing_type' => 'settlement']), 1);
    $this->postJson(route('admin.proformas.approve', $settlement->id), ['event_confirmed' => 1] + $this->issuance)
        ->assertUnprocessable()->assertJsonValidationErrors('invoice_issued_at');
    expect(Invoice::count())->toBe(1)->and($settlement->fresh()->status)->toBe('issued')
        ->and(DB::table('crm_document_numbers')->count())->toBe(1);
});

it('rolls back the number reservation when payment fails and allows retrying the same number', function (string $mode) {
    $this->issuance['invoice_number_mode'] = $mode;
    $failPayment = true;
    Payment::creating(function () use (&$failPayment): void {
        if ($failPayment) {
            throw new RuntimeException('Simulated payment failure');
        }
    });
    expect(fn () => $this->billing->confirmProformaPayment($this->proforma, $this->receipt, 1, $this->issuance))
        ->toThrow(RuntimeException::class, 'Simulated payment failure');
    expect(Invoice::count())->toBe(0)->and(Payment::count())->toBe(0)
        ->and(DB::table('crm_document_numbers')->count())->toBe(0)
        ->and($this->proforma->fresh()->status)->toBe('issued');
    $failPayment = false;
    $invoice = $this->billing->confirmProformaPayment($this->proforma, $this->receipt, 1, $this->issuance);
    expect($invoice->invoice_number)->toBe($mode === 'manual' ? 'INV 2610-0128' : 'INV 2610-0001')->and($invoice->status)->toBe('paid')
        ->and(Invoice::count())->toBe(1)->and(Payment::count())->toBe(1);
})->with(['auto', 'manual']);
