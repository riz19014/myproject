<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_id')->constrained('banks')->cascadeOnDelete();
            $table->string('name', 160);
            $table->string('account_number', 64)->nullable();
            $table->timestamps();

            $table->unique(['bank_id', 'account_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounts');
    }
};
