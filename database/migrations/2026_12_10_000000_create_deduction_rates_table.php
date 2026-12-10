<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Service charge, insurance / handling and withholding tax rates of the Check Voucher, set on the
 * Deduction Rates page. A row applies from its crop year and week until the next row, so a voucher of
 * an earlier week keeps the rates it was computed with.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('deduction_rates')) {
            return;
        }

        Schema::create('deduction_rates', function (Blueprint $table) {
            $table->id();
            $table->string('crop_year', 8);
            $table->unsignedSmallInteger('effective_week');
            $table->decimal('sugar_b_service_per_lkg', 12, 4);
            $table->decimal('sugar_d_service_per_lkg', 12, 4);
            $table->decimal('sugar_insurance_per_lkg', 12, 4);
            $table->decimal('sugar_tax_percent', 8, 4);
            $table->decimal('molasses_service_per_mt', 12, 4);
            $table->decimal('molasses_handling_per_mt', 12, 4);
            $table->decimal('molasses_doc_stamp', 12, 4);
            $table->decimal('molasses_tax_percent', 8, 4);
            $table->decimal('transloading_per_ton', 12, 4);
            $table->string('notes')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['crop_year', 'effective_week']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deduction_rates');
    }
};
