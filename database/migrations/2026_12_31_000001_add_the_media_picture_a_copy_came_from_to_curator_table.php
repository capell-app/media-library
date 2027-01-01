<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A picture chosen from Media is copied for the page. The copy says which picture it came from, on which site, and what
 * that file held, so that only the people of that site see the copy and the same file is copied once.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('curator')) {
            return;
        }

        foreach (['capell_media_id', 'capell_media_site_id'] as $column) {
            if (! Schema::hasColumn('curator', $column)) {
                Schema::table('curator', static fn (Blueprint $blueprint) => $blueprint->unsignedBigInteger($column)->nullable()->index($column . '_lookup'));
            }
        }

        if (! Schema::hasColumn('curator', 'capell_media_checksum')) {
            Schema::table('curator', static fn (Blueprint $blueprint) => $blueprint->string('capell_media_checksum', 64)->nullable());
        }

        // The window opens with the newest files of the library first.
        if (! Schema::hasIndex('curator', ['created_at'])) {
            Schema::table('curator', static fn (Blueprint $blueprint) => $blueprint->index('created_at', 'curator_created_at_lookup'));
        }
    }

    public function down(): void
    {
        // @migration-forward-only Without these columns a copy would be open to every site. Rolling back must keep saying whose it is.
    }
};
