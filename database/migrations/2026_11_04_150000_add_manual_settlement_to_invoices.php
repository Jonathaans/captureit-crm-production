<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->decimal('manual_settlement_amount', 18, 4)->default(0);
            $table->json('manual_settlement')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('invoices')->whereNotNull('manual_settlement')->exists()) {
            throw new RuntimeException('Manual settlement records must be retained.');
        }

        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn(['manual_settlement_amount', 'manual_settlement']));
    }
};
