<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('airtime_purchases', function (Blueprint $table) {
            $table->unique('checking_id');
        });

        Schema::table('mobile_to_bitcoins', function (Blueprint $table) {
            $table->unique('external_id');
        });

        Schema::table('bit_coin_to_mobile_money', function (Blueprint $table) {
            $table->string('payout_status')->nullable()->after('payment_status');
        });

        Schema::table('bit_coin_to_bank_accounts', function (Blueprint $table) {
            $table->string('payout_status')->nullable()->after('payment_status');
        });
    }

    public function down(): void
    {
        Schema::table('airtime_purchases', function (Blueprint $table) {
            $table->dropUnique(['checking_id']);
        });

        Schema::table('mobile_to_bitcoins', function (Blueprint $table) {
            $table->dropUnique(['external_id']);
        });

        Schema::table('bit_coin_to_mobile_money', function (Blueprint $table) {
            $table->dropColumn('payout_status');
        });

        Schema::table('bit_coin_to_bank_accounts', function (Blueprint $table) {
            $table->dropColumn('payout_status');
        });
    }
};
