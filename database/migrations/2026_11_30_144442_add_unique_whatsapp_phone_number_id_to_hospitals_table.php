<?php

use App\Models\HospitalIntegrationCredential;
use Illuminate\Contracts\Encryption\DecryptException;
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
        $phoneNumberHospitalIds = [];
        $hospitals = DB::table('hospitals')
            ->select('id', 'whatsapp_phone_number_id')
            ->whereNotNull('whatsapp_phone_number_id')
            ->get();

        foreach ($hospitals as $hospital) {
            $phoneNumberId = (string) $hospital->whatsapp_phone_number_id;
            if (isset($phoneNumberHospitalIds[$phoneNumberId])
                && $phoneNumberHospitalIds[$phoneNumberId] !== (int) $hospital->id
            ) {
                throw new RuntimeException(
                    'Cannot add WhatsApp phone number uniqueness while duplicate tenant claims exist.',
                );
            }

            $phoneNumberHospitalIds[$phoneNumberId] = (int) $hospital->id;
        }

        $credentials = HospitalIntegrationCredential::withoutGlobalScopes()
            ->where('provider', HospitalIntegrationCredential::PROVIDER_WHATSAPP)
            ->get();
        foreach ($credentials as $credential) {
            try {
                $phoneNumberId = data_get($credential->credentials, 'phone_number_id');
            } catch (DecryptException $exception) {
                throw new RuntimeException(
                    'Cannot verify WhatsApp phone number uniqueness because stored credentials are unreadable.',
                    previous: $exception,
                );
            }

            if (! is_string($phoneNumberId) || $phoneNumberId === '') {
                continue;
            }

            $hospitalId = (int) $credential->hospital_id;
            if (isset($phoneNumberHospitalIds[$phoneNumberId])
                && $phoneNumberHospitalIds[$phoneNumberId] !== $hospitalId
            ) {
                throw new RuntimeException(
                    'Cannot add WhatsApp phone number uniqueness while duplicate tenant claims exist.',
                );
            }

            $phoneNumberHospitalIds[$phoneNumberId] = $hospitalId;
        }

        Schema::table('hospitals', function (Blueprint $table) {
            $table->unique('whatsapp_phone_number_id', 'hospitals_whatsapp_phone_number_id_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('hospitals', function (Blueprint $table) {
            $table->dropUnique('hospitals_whatsapp_phone_number_id_unique');
        });
    }
};
