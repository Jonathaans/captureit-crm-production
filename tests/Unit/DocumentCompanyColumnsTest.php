<?php

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\HistoricalDocumentDatabase;
use Tests\TestCase;
use Webkul\Admin\DataGrids\Invoice\InvoiceDataGrid;
use Webkul\Admin\DataGrids\Quote\QuoteDataGrid;
use Webkul\DataGrid\DataGrid;
use Webkul\Invoice\Models\Invoice;
use Webkul\Quote\Models\Quote;
use Webkul\User\Models\Role;
use Webkul\User\Models\User;

uses(TestCase::class);

beforeEach(function (): void {
    $this->previousConnection = DB::getDefaultConnection();
    config(['database.connections.company_columns_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
    DB::setDefaultConnection('company_columns_test');
    Schema::clearResolvedInstance('db.schema');
    HistoricalDocumentDatabase::createFinancialSchema();
    $this->actingAs((new User)->forceFill(['id' => 1, 'status' => 1])
        ->setRelation('role', (new Role)->forceFill(['permission_type' => 'all'])), 'user');
    DB::table('users')->insert(['id' => 1, 'name' => 'Admin Sales']);
    DB::table('organizations')->insert([['id' => 1, 'name' => 'PT Current'], ['id' => 2, 'name' => 'PT Quote Contact']]);
    DB::table('persons')->insert([['id' => 1, 'name' => 'Awink', 'organization_id' => 1], ['id' => 2, 'name' => 'Quote Contact', 'organization_id' => 2]]);
    $this->quote = Quote::create(['quote_number' => 'QT-COMPANY', 'user_id' => 1, 'person_id' => 2, 'bill_to_company_name' => 'PT Quote Snapshot', 'grand_total' => 1000]);
    $this->invoice = Invoice::create(['invoice_number' => 'INV-COMPANY', 'person_id' => 1, 'quote_id' => $this->quote->id,
        'bill_to_person_name' => 'Awink', 'bill_to_company_name' => 'PT Invoice Snapshot', 'status' => 'unpaid']);
});

afterEach(function (): void {
    DB::purge('company_columns_test');
    DB::setDefaultConnection($this->previousConnection);
    Schema::clearResolvedInstance('db.schema');
});

trait CompanyColumnQueries
{
    public function applyCompanyFilters(array $filters): Builder
    {
        return $this->processRequestedFilters($filters);
    }

    public function applyCompanySort(): Builder
    {
        return $this->processRequestedSorting(['column' => 'company_name', 'order' => 'asc']);
    }
}

function companyColumnGrid(string $type): DataGrid
{
    $grid = $type === 'invoice'
        ? new class extends InvoiceDataGrid
        {
            use CompanyColumnQueries;
        }
    : new class extends QuoteDataGrid
    {
        use CompanyColumnQueries;
    };
    $grid->prepareColumns();
    $query = $grid->prepareQueryBuilder();
    // Product aggregation uses MySQL syntax; isolate the company query on SQLite.
    $query->columns = array_values(array_filter($query->columns, fn ($column) => ! $column instanceof Expression
        || ! str_ends_with($column->getValue(DB::connection()->getQueryGrammar()), ' as products')));
    $grid->setQueryBuilder($query);

    return $grid;
}

it('places the searchable company immediately after Bill To and escapes its rendered value', function (string $type) {
    $grid = companyColumnGrid($type);
    $columns = $grid->getColumns();
    $indices = array_map(fn ($column) => $column->getIndex(), $columns);
    $company = $columns[array_search('company_name', $indices)];
    expect(array_search('company_name', $indices))->toBe(array_search('person_name', $indices) + 1)
        ->and($company->getSearchable())->toBeTrue()->and($company->getSortable())->toBeTrue()->and($company->getFilterable())->toBeTrue();
    $closure = $company->getClosure();
    expect($closure((object) ['company_name' => '<script>alert(1)</script>']))->toBe('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->and($closure((object) ['company_name' => null]))->toBe('-');
})->with(['invoice', 'quote']);

it('matches the invoice Bill To identity for live and historical company data', function (array $invoice, array $contact, array $quote, string $expected) {
    DB::table('invoices')->where('id', $this->invoice->id)->update($invoice ?: ['bill_to_display_mode' => 'person']);
    if ($contact) {
        DB::table('persons')->where('id', 1)->update($contact);
    }
    if ($quote) {
        DB::table('quotes')->where('id', $this->quote->id)->update($quote);
    }
    $grid = companyColumnGrid('invoice');
    $row = $grid->getQueryBuilder()->where('invoices.id', $this->invoice->id)->first();
    expect($row->company_name)->toBe($expected)
        ->and($this->invoice->fresh()->billToIdentity()['company_name'])->toBe($expected)
        ->and($grid->getQueryBuilder()->count())->toBe(1);
})->with([
    [[], [], [], 'PT Current'],
    [[], ['organization_id' => null], [], 'PT Invoice Snapshot'],
    [['person_id' => null], [], [], 'PT Invoice Snapshot'],
    [['person_id' => null, 'bill_to_person_name' => null, 'bill_to_company_name' => null], [], [], 'PT Quote Contact'],
    [['bill_to_person_name' => null, 'bill_to_company_name' => null], ['organization_id' => null], [], 'PT Quote Snapshot'],
    [['person_id' => null, 'bill_to_person_name' => null, 'bill_to_company_name' => null], [], ['person_id' => null], 'PT Quote Snapshot'],
]);

it('finds companies through global search and the company filter without multiplying rows', function (string $type) {
    $grid = companyColumnGrid($type);
    $term = $type === 'invoice' ? 'PT Current' : 'PT Quote Contact';
    $query = $grid->applyCompanyFilters(['all' => [$term]]);
    expect($query->count())->toBe(1)->and($query->first()->company_name)->toBe($term);
    $grid = companyColumnGrid($type);
    expect($grid->applyCompanyFilters(['company_name' => [$term]])->count())->toBe(1);
    $grid = companyColumnGrid($type);
    expect($grid->applyCompanyFilters(['company_name' => ['Unknown Company']])->count())->toBe(0);
})->with(['invoice', 'quote']);

it('falls back to the quote company snapshot when the contact is missing', function () {
    DB::table('quotes')->where('id', $this->quote->id)->update(['person_id' => null]);
    expect(companyColumnGrid('quote')->getQueryBuilder()->first()->company_name)->toBe('PT Quote Snapshot');
});

it('sorts and paginates by company using the native datagrid sorting', function (string $type) {
    $document = $type === 'invoice' ? $this->invoice : $this->quote;
    $other = $document->replicate()->forceFill([$type.'_number' => strtoupper($type).'-SECOND', 'person_id' => $type === 'invoice' ? 2 : 1]);
    $other->save();
    $query = companyColumnGrid($type)->applyCompanySort();
    expect($query->count())->toBe(2)->and($query->get()->pluck('company_name')->all())->toBe(['PT Current', 'PT Quote Contact'])
        ->and($query->skip(1)->take(1)->get()->pluck('company_name')->all())->toBe(['PT Quote Contact']);
})->with(['invoice', 'quote']);

it('keeps company searches within the authorized quote owners', function () {
    DB::table('users')->insert(['id' => 2, 'name' => 'Other Sales']);
    $this->quote->replicate()->forceFill(['quote_number' => 'QT-OTHER-SALES', 'user_id' => 2, 'person_id' => 1])->save();
    expect(companyColumnGrid('quote')->applyCompanyFilters(['all' => ['PT Current']])->count())->toBe(0)
        ->and(companyColumnGrid('quote')->getQueryBuilder()->count())->toBe(1);
});
