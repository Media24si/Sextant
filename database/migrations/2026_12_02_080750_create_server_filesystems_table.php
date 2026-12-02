<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations (SPEC §3.14): each server's filesystems at the last
     * reading, written by `server.versions` and judged by `server.disk`.
     */
    public function up(): void
    {
        Schema::create('server_filesystems', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->string('mount', 255);
            $table->string('device', 100)->nullable();
            $table->string('type', 100)->nullable();
            $table->unsignedBigInteger('size_bytes');
            $table->unsignedBigInteger('used_bytes');
            $table->unsignedBigInteger('available_bytes');
            $table->unsignedBigInteger('inodes_total')->nullable();
            $table->unsignedBigInteger('inodes_used')->nullable();
            $table->timestamp('read_at');

            $table->unique(['server_id', 'mount']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('server_filesystems');
    }
};
