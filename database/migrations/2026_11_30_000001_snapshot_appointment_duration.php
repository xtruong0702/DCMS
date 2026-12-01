<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->unsignedInteger('duration_minutes')->nullable();
        });

        DB::table('appointments')->leftJoin('services', 'services.id', '=', 'appointments.service_id')
            ->select('appointments.id', 'services.duration_minutes')
            ->chunkById(500, function ($appointments) {
                foreach ($appointments as $appointment) {
                    DB::table('appointments')->where('id', $appointment->id)->update([
                        'duration_minutes' => $appointment->duration_minutes > 0 ? max(15, $appointment->duration_minutes) : 30,
                    ]);
                }
            }, 'appointments.id', 'id');
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropColumn('duration_minutes');
        });
    }
};
