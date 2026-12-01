<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // New entries already have a duration. Existing entries can have clinic-specific values.
    }

    public function down(): void
    {
        // Older runs did not record the original values. Preserve current durations.
    }
};
