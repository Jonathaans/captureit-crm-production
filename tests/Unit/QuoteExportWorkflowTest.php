<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Support\HistoricalDocumentDatabase;
use Tests\TestCase;
use Webkul\Core\Facades\Core;
use Webkul\Installer\Http\Middleware\CanInstall;
use Webkul\User\Models\Role;
use Webkul\User\Models\User;

uses(TestCase::class);

beforeEach(function (): void {
    $this->previousConnection = DB::getDefaultConnection();
    config(['database.connections.quote_export_test' => [
        'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
    ], 'app.key' => str_repeat('a', 32)]);
    DB::setDefaultConnection('quote_export_test');
    Schema::clearResolvedInstance('db.schema');
    HistoricalDocumentDatabase::createFinancialSchema();
    $this->withoutMiddleware(CanInstall::class);
    app()->setLocale('en');
    $this->role = (new Role)->forceFill(['permission_type' => 'custom', 'permissions' => ['quotes']]);
    $this->user = (new User)->forceFill(['id' => 1, 'name' => 'Sales A', 'status' => 1, 'view_permission' => 'individual'])
        ->setRelation('role', $this->role);
    $this->actingAs($this->user, 'user');
    DB::table('users')->insert([['id' => 1, 'name' => 'Sales A'], ['id' => 2, 'name' => 'Sales B']]);
    DB::table('organizations')->insert([['id' => 1, 'name' => 'PT Alpha & Co'], ['id' => 2, 'name' => 'PT Beta']]);
    DB::table('persons')->insert([['id' => 1, 'name' => 'Awin & Rekan', 'organization_id' => 1], ['id' => 2, 'name' => 'Budi', 'organization_id' => 2]]);
    $base = [
        'user_id' => 1, 'person_id' => 1, 'subject' => 'Event Utama, "Jakarta"', 'business_unit' => 'capture_it',
        'document_date' => '2026-10-15', 'created_at' => '2026-11-12 10:00:00', 'expired_at' => '2026-12-31',
        'grand_total' => 1234567.1234, 'bill_to_company_name' => 'Old Company Snapshot',
    ];
    for ($i = 1; $i <= 25; $i++) {
        DB::table('quotes')->insert(array_replace($base, [
            'quote_number' => 'QT 2610-'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
            'project_code' => 'PRJ-'.$i,
            'document_date' => match ($i) {
                1 => '2026-10-01', 25 => '2026-10-31', default => '2026-10-15'
            },
        ]));
    }
    foreach ([['user_id' => 2], ['person_id' => 2], ['business_unit' => 'vartech'], ['document_date' => '2026-11-01']] as $index => $override) {
        DB::table('quotes')->insert(array_replace($base, ['quote_number' => 'QT-EXCLUDED-'.$index], $override));
    }
    $this->filters = [
        'company_name' => ['PT Alpha & Co'], 'business_unit' => ['capture_it'],
        'document_date' => [['2026-10-01', '2026-10-31']], 'all' => ['Event Utama'],
    ];
});

afterEach(function (): void {
    DB::purge('quote_export_test');
    DB::setDefaultConnection($this->previousConnection);
    Schema::clearResolvedInstance('db.schema');
});

function quoteExportRows($response): array
{
    $response->assertOk();
    expect($response->baseResponse)->toBeInstanceOf(BinaryFileResponse::class);
    $path = $response->baseResponse->getFile()->getPathname();
    $spreadsheet = IOFactory::load($path);
    try {
        $rows = $spreadsheet->getActiveSheet()->toArray(null, true, true, false);
        $headings = array_shift($rows);

        return array_map(fn ($row) => array_combine($headings, $row), $rows);
    } finally {
        $spreadsheet->disconnectWorksheets();
        unlink($path);
    }
}

it('exports every matching quote across all pages in the chosen format', function (string $format) {
    $before = DB::table('quotes')->orderBy('id')->get()->toJson();
    $params = ['filters' => $this->filters, 'sort' => ['column' => 'quote_number', 'order' => 'asc']];
    $listed = [];
    foreach ([1, 2, 3] as $page) {
        $response = $this->getJson(route('admin.quotes.index', $params + ['pagination' => ['page' => $page, 'per_page' => 10]]), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->assertJsonPath('meta.total', 25);
        $listed = array_merge($listed, array_column($response->json('records'), 'quote_number'));
    }
    $response = $this->get(route('admin.quotes.index', $params + [
        'export' => 1, 'format' => $format, 'pagination' => ['page' => 2, 'per_page' => 10],
    ]));
    $rows = quoteExportRows($response);
    expect($rows)->toHaveCount(25)->and(array_column($rows, 'Quote Number'))->toBe($listed)
        ->and($rows[0]['Company'])->toBe('PT Alpha & Co')
        ->and((float) $rows[0]['Grand Total'])->toEqualWithDelta(1234567.1234, 0.00001)
        ->and(array_column($rows, 'Quote Number'))->toContain('QT 2610-0001', 'QT 2610-0025')
        ->and(DB::table('quotes')->orderBy('id')->get()->toJson())->toBe($before)
        ->and(DB::table('invoices')->count())->toBe(0)->and(DB::table('payments')->count())->toBe(0);
    expect(json_encode($rows))->not->toContain('<a ', '&amp;');
})->with(['csv', 'xls', 'xlsx']);

it('exports all visible quotes without filters and keeps the global owner scope', function () {
    $this->user->view_permission = 'global';
    $rows = quoteExportRows($this->get(route('admin.quotes.index', ['export' => 1, 'format' => 'xlsx'])));
    expect($rows)->toHaveCount(29)->and(array_column($rows, 'Quote Number'))->toContain('QT-EXCLUDED-0');
});

it('includes a legacy quote created at midnight on the first selected date', function () {
    $legacy = (array) DB::table('quotes')->first();
    unset($legacy['id']);
    DB::table('quotes')->insert(array_replace($legacy, [
        'quote_number' => 'QT-LEGACY', 'document_date' => null, 'created_at' => '2026-10-01 00:00:00',
    ]));
    $rows = quoteExportRows($this->get(route('admin.quotes.index', [
        'export' => 1, 'format' => 'xlsx', 'filters' => $this->filters,
    ])));
    expect($rows)->toHaveCount(26)->and(array_column($rows, 'Quote Number'))->toContain('QT-LEGACY');
    $rows = quoteExportRows($this->get(route('admin.quotes.index', [
        'export' => 1, 'format' => 'csv', 'filters' => ['created_at' => [['2026-10-01', '2026-10-01']]],
    ])));
    expect(array_column($rows, 'Quote Number'))->toBe(['QT-LEGACY']);
});

it('keeps individual sales restricted even when export filters request another owner', function () {
    $rows = quoteExportRows($this->get(route('admin.quotes.index', [
        'export' => 1, 'format' => 'csv', 'filters' => ['sales_person' => ['Sales B']],
    ])));
    expect($rows)->toBe([]);
    $rows = quoteExportRows($this->get(route('admin.quotes.index', ['export' => 1, 'format' => 'xlsx'])));
    expect($rows)->toHaveCount(28)->and(array_column($rows, 'Quote Number'))->not->toContain('QT-EXCLUDED-0');
});

it('supports ajax downloads and displays the export control on the quote page', function () {
    // Currency localization belongs to the layout, outside this export workflow.
    Core::partialMock()->shouldReceive('currencySymbol')->andReturn('Rp');
    $this->get(route('admin.quotes.index'))->assertOk()->assertSee('v-datagrid-export', false);
    $rows = quoteExportRows($this->get(route('admin.quotes.index', ['export' => 1, 'format' => 'csv']), ['X-Requested-With' => 'XMLHttpRequest']));
    expect($rows)->toHaveCount(28);
});

it('requires quote list permission for direct export requests', function () {
    $this->role->permissions = ['dashboard'];
    $this->getJson(route('admin.quotes.index', ['export' => 1, 'format' => 'xlsx']), ['X-Requested-With' => 'XMLHttpRequest'])->assertUnauthorized();
});

it('validates the requested export format', function (?string $format) {
    $params = ['export' => 1];
    if ($format !== null) {
        $params['format'] = $format;
    }
    $this->getJson(route('admin.quotes.index', $params))->assertUnprocessable()->assertJsonValidationErrors('format');
})->with(['pdf', null]);
