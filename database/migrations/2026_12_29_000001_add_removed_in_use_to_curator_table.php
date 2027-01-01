<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('curator') || Schema::hasColumn('curator', 'capell_removed_in_use_at')) {
            return;
        }

        // Says that somebody removed the file while it was in use, so the daily clean-up does not bring it back.
        Schema::table('curator', function (Blueprint $table): void {
            $table->timestamp('capell_removed_in_use_at')->nullable();
        });
    }

    public function down(): void
    {
        // The table belongs to the host's media library. Rolling back must retain what people removed.
    }
};
