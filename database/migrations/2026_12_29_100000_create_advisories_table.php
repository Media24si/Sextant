<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Security advisories with the exact versions they affect (SPEC §3.24),
     * any number per package or software, beside the minimums.
     */
    public function up(): void
    {
        Schema::create('advisories', function (Blueprint $table) {
            $table->id();
            $table->string('software', 20)->nullable();
            $table->string('ecosystem', 10)->nullable();
            $table->string('name', 214)->nullable();
            $table->string('identifier', 50)->nullable();
            $table->string('title', 255);
            $table->string('url', 255)->nullable();
            $table->string('severity', 10);
            $table->json('affected');
            $table->string('note', 255)->nullable();
            $table->foreignId('set_by')->constrained('users');
            $table->timestamps();

            $table->index(['ecosystem', 'name']);
            $table->index('software');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('advisories');
    }
};
