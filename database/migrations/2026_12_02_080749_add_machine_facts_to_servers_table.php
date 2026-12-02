<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations (SPEC §3.2, §11.5): the machine facts the collector
     * reports from version 6, written by `server.versions`.
     */
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->unsignedBigInteger('memory_bytes')->nullable()->after('collector_version');
            $table->unsignedBigInteger('memory_available_bytes')->nullable()->after('memory_bytes');
            $table->timestamp('booted_at')->nullable()->after('memory_available_bytes');
            $table->boolean('reboot_required')->nullable()->after('booted_at');
            $table->timestamp('reboot_required_since')->nullable()->after('reboot_required');
            $table->json('reboot_required_packages')->nullable()->after('reboot_required_since');
            $table->timestamp('machine_read_at')->nullable()->after('reboot_required_packages');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table) {
            $table->dropColumn(['memory_bytes', 'memory_available_bytes', 'booted_at', 'reboot_required', 'reboot_required_since', 'reboot_required_packages', 'machine_read_at']);
        });
    }
};
