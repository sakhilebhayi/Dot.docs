<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The starter templates (StarterTemplateSeeder) are shipped with the product,
 * not authored by a user, so a global template has no creator to point at.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_templates', function (Blueprint $table) {
            $table->foreignId('created_by')->nullable()->change();
        });
    }

    public function down(): void
    {
        // The shipped templates have no creator, so they cannot stay in a table that asks for one. `up` and the seeders bring them back.
        DB::table('document_templates')->whereNull('created_by')->delete();

        Schema::table('document_templates', function (Blueprint $table) {
            $table->foreignId('created_by')->nullable(false)->change();
        });
    }
};
