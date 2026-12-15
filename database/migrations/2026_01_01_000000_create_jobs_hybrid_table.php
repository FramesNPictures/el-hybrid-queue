<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Same columns as Laravel's own jobs table. The only difference is the index on
 * available_at, which keeps the relay query cheap with millions of future jobs.
 */
return new class() extends Migration
{
    public function up(): void
    {
        Schema::create('jobs_hybrid', function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedSmallInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at')->index();
            $table->unsignedInteger('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jobs_hybrid');
    }
};
