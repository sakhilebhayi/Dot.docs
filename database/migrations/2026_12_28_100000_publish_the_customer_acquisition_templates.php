<?php

use Database\Seeders\StarterTemplateSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Customer acquisition C5: publishes the marketing permission request, the sales call guide, the introduction request and the
 * referral partner agreement. The deploy runs `migrate --force` and never seeders, so this is how they reach production.
 * The seeder finds each row by its key and updates it, so running this again changes nothing.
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
