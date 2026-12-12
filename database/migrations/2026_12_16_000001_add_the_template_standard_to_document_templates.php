<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The template standard (connected template library, T1): every built-in template says what it is, which version, who
 * owns it, when it was reviewed and is next due, where it applies, which InfoDot processes and journey stages it serves,
 * and any notice it carries ("A starting point, not legal advice."). All nullable plain columns: a company's own
 * templates leave them empty, and nothing here touches the `documents` table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_templates', function (Blueprint $table) {
            $table->string('template_key', 80)->nullable()->index();
            $table->string('version', 20)->nullable();
            $table->string('status', 20)->nullable();
            $table->string('owner', 80)->nullable();
            $table->date('reviewed_on')->nullable();
            $table->date('review_due_on')->nullable();
            $table->string('jurisdiction', 10)->nullable();
            $table->string('qa_status', 20)->nullable();
            $table->json('processes')->nullable();
            $table->json('stages')->nullable();
            $table->text('notice')->nullable();
            $table->boolean('sample_data')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('document_templates', function (Blueprint $table) {
            $table->dropIndex(['template_key']);
            $table->dropColumn(['template_key', 'version', 'status', 'owner', 'reviewed_on', 'review_due_on', 'jurisdiction', 'qa_status', 'processes', 'stages', 'notice', 'sample_data']);
        });
    }
};
