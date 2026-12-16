<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per run of a sync with an external system, such as the nightly
     * Brinker stock import (see App\Models\IntegrationRun::track()).
     */
    public function up(): void
    {
        Schema::create('integration_runs', function (Blueprint $table) {
            $table->id();
            $table->string('system', 32);
            $table->string('status', 16);
            $table->json('summary')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['system', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_runs');
    }
};
