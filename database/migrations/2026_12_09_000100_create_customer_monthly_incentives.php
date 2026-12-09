<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('customer_monthly_incentive_rates')) {
            Schema::create('customer_monthly_incentive_rates', function (Blueprint $table) {
                $table->id();
                $table->foreignId('customer_id')->constrained()->restrictOnDelete();
                $table->foreignId('product_id')->nullable()->constrained()->restrictOnDelete();
                $table->date('effective_month');
                $table->string('mode', 12);
                $table->unsignedBigInteger('rate');
                $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $table->timestamp('created_at')->useCurrent();
                $table->index(['customer_id', 'effective_month', 'product_id'], 'customer_incentive_rates_scope');
            });
        }
        if (! Schema::hasTable('customer_monthly_incentive_payouts')) {
            Schema::create('customer_monthly_incentive_payouts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('customer_id')->constrained()->restrictOnDelete();
                $table->date('incentive_month');
                $table->date('paid_on');
                $table->unsignedBigInteger('amount_paisa');
                $table->boolean('historical');
                $table->foreignId('account_id')->nullable()->constrained('financial_accounts')->restrictOnDelete();
                $table->string('reference', 120);
                $table->string('notes', 500)->nullable();
                $table->uuid('request_key')->unique();
                $table->string('reference_key', 64)->unique();
                $table->json('basis')->nullable();
                $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $table->timestamp('created_at')->useCurrent();
                $table->timestamp('reversed_at')->nullable();
                $table->foreignId('reversed_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->string('reversal_reason', 500)->nullable();
                $table->index(['customer_id', 'incentive_month'], 'customer_incentive_payouts_month');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_monthly_incentive_payouts');
        Schema::dropIfExists('customer_monthly_incentive_rates');
    }
};
