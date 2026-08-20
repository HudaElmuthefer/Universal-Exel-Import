<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connector_capabilities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('target_system_id')->constrained()->cascadeOnDelete();
            $table->json('capabilities'); // {read, insert, update, transactions, schema_discovery, rollback_support}
            $table->timestamp('checked_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connector_capabilities');
    }
};
