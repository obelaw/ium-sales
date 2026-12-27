<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Obelaw\Ium\Sales\Base\MigrationBase;

return new class extends MigrationBase {
    public function up(): void
    {
        Schema::table($this->prefix . 'fulfillment_batches', function (Blueprint $table): void {
            $table->string('stock_status', 16)->default('none')->index();
            $table->text('stock_failure_reason')->nullable();
        });

        Schema::table($this->prefix . 'fulfillment_batch_lines', function (Blueprint $table): void {
            // Null until the stock answers, and when a lot has no price
            $table->decimal('cost', 15, 4)->nullable();
            $table->json('stock_lots')->nullable();
        });

        Schema::table($this->prefix . 'rma_lines', function (Blueprint $table): void {
            $table->string('stock_status', 16)->default('none')->index();
            $table->text('stock_failure_reason')->nullable();
            // A bin of the inventory module, which is optional: no foreign key
            $table->unsignedBigInteger('destination_bin_id')->nullable();
            $table->json('serial_numbers')->nullable();
            $table->json('stock_lots')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table($this->prefix . 'rma_lines', function (Blueprint $table): void {
            $table->dropIndex(['stock_status']);
            $table->dropColumn(['stock_status', 'stock_failure_reason', 'destination_bin_id', 'serial_numbers', 'stock_lots']);
        });
        Schema::table($this->prefix . 'fulfillment_batch_lines', fn (Blueprint $table) => $table->dropColumn(['cost', 'stock_lots']));
        Schema::table($this->prefix . 'fulfillment_batches', function (Blueprint $table): void {
            $table->dropIndex(['stock_status']);
            $table->dropColumn(['stock_status', 'stock_failure_reason']);
        });
    }
};
