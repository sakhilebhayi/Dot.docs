<?php

use Database\Seeders\DocumentTemplateSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Makes the four general templates (professional resume, project proposal, meeting notes, blog post) where they are
 * missing. Live Docs never had them, so InfoDot's links and work orders for meeting notes found nothing. They belong to
 * no account, like the starter set. Rows that exist are brought up to date, and running this again changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        DocumentTemplateSeeder::publish();
    }

    public function down(): void
    {
        // The templates stay: documents made from them do not depend on them.
    }
};
