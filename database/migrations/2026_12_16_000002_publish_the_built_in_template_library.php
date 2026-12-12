<?php

use Database\Seeders\DocumentTemplateSeeder;
use Database\Seeders\StarterTemplateSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * Publishes the built-in template library with the template standard (T1): the three starters, the ten business
 * templates, and the standard on the four general templates where they exist (the project proposal's budget now in
 * rand). The production deploy runs `migrate --force` and never seeders, so this is how the library reaches it. Both
 * seeders find a row by its key (or, once, by name) and update it, so running this twice changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(StarterTemplateSeeder::class)->run();
        DocumentTemplateSeeder::upgradeExisting();
    }

    public function down(): void
    {
        // The templates stay: documents made from them do not depend on them, and the columns' own migration drops the standard.
    }
};
