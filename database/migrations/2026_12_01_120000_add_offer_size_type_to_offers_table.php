<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Offer size is either "fixed" (exactly this amount) or "up_to" (any amount up to it).
 * Existing offers were all shown as "Up to", so that is the default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offers', function (Blueprint $table) {
            $table->string('offer_size_type', 10)->default('up_to')->after('offer_size');
        });
    }

    public function down(): void
    {
        Schema::table('offers', function (Blueprint $table) {
            $table->dropColumn('offer_size_type');
        });
    }
};
