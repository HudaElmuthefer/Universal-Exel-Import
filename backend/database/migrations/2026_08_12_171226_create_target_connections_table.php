<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('target_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('target_system_id')->constrained()->cascadeOnDelete();

            // Direct-database mode
            $table->enum('database_type', ['mysql', 'mariadb', 'postgresql', 'sqlserver', 'sqlite', 'oracle'])->nullable();
            $table->string('host')->nullable();
            $table->integer('port')->nullable();
            $table->string('database_name')->nullable();
            $table->string('schema_name')->nullable();
            $table->string('username')->nullable();
            // Encrypted at rest via Eloquent 'encrypted' cast (Model). Never returned in plain text.
            $table->text('password')->nullable();
            $table->text('token')->nullable();

            // API mode (structure only in this milestone; not yet wired to a real connector)
            $table->string('base_url')->nullable();
            $table->string('api_url')->nullable();

            $table->boolean('ssl_enabled')->default(false);
            $table->boolean('ssh_tunnel_enabled')->default(false);
            $table->integer('connection_timeout')->default(10);
            $table->integer('read_timeout')->default(30);
            $table->integer('write_timeout')->default(30);

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('target_connections');
    }
};
