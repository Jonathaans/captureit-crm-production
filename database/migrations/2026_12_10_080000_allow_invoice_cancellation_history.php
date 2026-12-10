<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Reversals append evidence; the invoice number remains unique on invoices.
        Schema::table('crm_data_corrections', function (Blueprint $table) {
            $table->dropUnique(['invoice_number']);
            $table->index('invoice_number');
        });
    }

    public function down(): void
    {
        if (DB::table('crm_data_corrections')->whereNotNull('invoice_number')
            ->groupBy('invoice_number')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Riwayat pembatalan dan pengaktifan invoice harus dipertahankan.');
        }
        Schema::table('crm_data_corrections', function (Blueprint $table) {
            $table->dropIndex(['invoice_number']);
            $table->unique('invoice_number');
        });
    }
};
