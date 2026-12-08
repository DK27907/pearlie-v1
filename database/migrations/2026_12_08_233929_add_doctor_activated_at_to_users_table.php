<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('doctor_activated_at')->nullable()->after('is_doctor');
        });

        DB::table('users')
            ->where(fn ($query) => $query
                ->where('is_doctor', true)
                ->orWhere('role', 'doctor'))
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('doctor_invites')
                    ->whereColumn('doctor_invites.doctor_id', 'users.id')
                    ->whereNull('doctor_invites.used_at')
                    ->where('doctor_invites.expires_at', '>', now());
            })
            ->update(['doctor_activated_at' => now()]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('doctor_activated_at');
        });
    }
};
