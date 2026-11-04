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
            $table->decimal('verified_withholding_amount', 18, 4)->default(0);
            $table->json('withholding_verification')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('invoices')->whereNotNull('withholding_verification')->exists()) {
            throw new RuntimeException('Verified withholding records must be retained.');
        }

        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn(['verified_withholding_amount', 'withholding_verification']));
    }
};
