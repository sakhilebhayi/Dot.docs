<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Connected template library T5: which templates a person last started a document from, for the gallery's "Recently
 * used" row. One row per person and template, moved forward on each use. A new table, not a column on `documents`:
 * adding a constrained column there makes SQLite rebuild the table and lose the search triggers (.ai/rules/migrations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_template_uses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('document_template_id')->constrained()->cascadeOnDelete();
            $table->timestamp('used_at');
            $table->unique(['user_id', 'document_template_id']);
            $table->index(['user_id', 'used_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_template_uses');
    }
};
