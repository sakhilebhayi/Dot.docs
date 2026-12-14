<?php

use Database\Seeders\DocumentTemplateSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Rewrites the four general templates (professional resume, project proposal, meeting notes, blog post), which were
 * thin HTML placeholders, from their Markdown under resources/templates/. The deploy runs `migrate --force` and never
 * seeders, so this is how the new text reaches production. It updates the rows that exist and makes none, and running
 * it again changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        DocumentTemplateSeeder::upgradeExisting();
    }

    public function down(): void
    {
        // The templates stay: documents made from them do not depend on them.
    }
};
