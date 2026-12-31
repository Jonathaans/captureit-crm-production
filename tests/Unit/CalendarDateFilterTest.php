<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Webkul\DataGrid\ColumnTypes\Date;

uses(TestCase::class);

beforeEach(function (): void {
    $this->previousConnection = DB::getDefaultConnection();
    config(['database.connections.calendar_date_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
    DB::setDefaultConnection('calendar_date_test');
    Schema::clearResolvedInstance('db.schema');
    Schema::create('date_records', function (Blueprint $table) {
        $table->increments('id');
        $table->date('document_date')->nullable();
        $table->dateTime('created_at')->nullable();
    });
    foreach (['2026-09-30', '2026-10-01', '2026-10-31', '2026-11-01', null] as $date) {
        DB::table('date_records')->insert([
            'document_date' => $date,
            'created_at' => $date === null ? null : $date.($date === '2026-10-31' ? ' 23:59:59' : ' 00:00:00'),
        ]);
    }
});

afterEach(function (): void {
    DB::purge('calendar_date_test');
    DB::setDefaultConnection($this->previousConnection);
    Schema::clearResolvedInstance('db.schema');
});

it('includes calendar boundaries for both date and timestamp fields', function (string $field, array|string $range, array $ids) {
    $column = new Date(['index' => $field, 'label' => 'Date', 'type' => 'date']);
    $query = $column->processFilter(DB::table('date_records'), $range);
    expect($query->orderBy('id')->pluck('id')->all())->toBe($ids);
})->with(['document_date', 'created_at'])->with([
    [[['2026-10-01', '2026-10-31']], [2, 3]],
    [[['2026-10-01', '']], [2, 3, 4]],
    [[['', '2026-10-31']], [1, 2, 3]],
    ['2026-10-01', [2]],
    [[['', '']], [1, 2, 3, 4, 5]],
]);
