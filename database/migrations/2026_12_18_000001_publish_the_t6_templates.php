<?php

use Database\Seeders\StarterTemplateSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Connected template library T6: publishes the Priority 2 templates (capability statement, employee handbook,
 * partnership or joint venture agreement, supplier agreement, meeting agenda, press release). The deploy runs
 * `migrate --force` and never seeders, so this is how they reach production. The seeder finds each row by its key and
 * updates it, so running this again changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(StarterTemplateSeeder::class)->run();
    }

    public function down(): void
    {
        // The templates stay: documents made from them do not depend on them.
    }
};
