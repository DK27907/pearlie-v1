<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('appointment_requests', 'reminder_sent_at')) {
            Schema::table('appointment_requests', function (Blueprint $table): void {
                $table->timestamp('reminder_sent_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('appointment_requests', 'reminder_sent_at')) {
            Schema::table('appointment_requests', function (Blueprint $table): void {
                $table->dropColumn('reminder_sent_at');
            });
        }
    }
};
