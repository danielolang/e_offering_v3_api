<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Banks maintained by FMDQ Admin. They are offered next to the banks from Paystack wherever
 * bank details are collected, so a bank Paystack does not list can still be selected.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banks', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            // The bank's code at Paystack, when it has one: account names are looked up with it.
            $table->string('code', 20)->nullable();
            // An inactive bank is left out of the list, including a Paystack bank of the same name.
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banks');
    }
};
