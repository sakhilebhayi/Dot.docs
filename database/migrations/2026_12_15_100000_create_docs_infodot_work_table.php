<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Actionable workflows W2 (work contract 0.4.2): a step of a business process in InfoDot that is done here as a
 * document. One row per InfoDot step; the source is unique, so the same step sent twice finds the document already made.
 * The table is prefixed because this database has been shared with other Dot platforms (see the users migration).
 *
 * A document is finished when someone marks it final: `review_state` (there since 2026-09-07, always "draft" until now)
 * becomes "final", and who did it and when are kept so InfoDot can say who closed the step.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('docs_infodot_work', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->string('source', 120)->collation(in_array(DB::getDriverName(), ['mysql', 'mariadb'], true) ? 'utf8mb4_bin' : null)->unique();
            // Null once the document is gone for good (a binned document keeps its row: reported as cancelled).
            $table->foreignId('document_id')->nullable()->constrained('documents')->nullOnDelete();
            $table->string('link', 500)->nullable();
            $table->string('context', 255)->nullable();
            $table->timestamps();
            $table->index('document_id');
        });

        // Plain columns, no foreign key: on SQLite a constrained column makes Laravel rebuild `documents`, which drops the
        // full-text search triggers (see .ai/rules/migrations.md). A finaliser whose account is gone simply reads as nobody.
        Schema::table('documents', function (Blueprint $table) {
            $table->unsignedBigInteger('finalised_by')->nullable()->after('review_state');
            $table->timestamp('finalised_at')->nullable()->after('finalised_by');
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn(['finalised_by', 'finalised_at']);
        });

        Schema::dropIfExists('docs_infodot_work');
    }
};
