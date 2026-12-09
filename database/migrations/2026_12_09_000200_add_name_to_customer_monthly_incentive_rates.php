<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('customer_monthly_incentive_rates', 'name')) {
            Schema::table('customer_monthly_incentive_rates', fn (Blueprint $table) => $table->string('name', 120)->nullable());
        }
    }

    public function down(): void
    {
        Schema::table('customer_monthly_incentive_rates', fn (Blueprint $table) => $table->dropColumn('name'));
    }
};
