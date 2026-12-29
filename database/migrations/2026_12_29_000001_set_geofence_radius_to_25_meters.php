<?php

use App\Models\Setting;
use App\Services\LocationIntegrityService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** Every new session checks 25 meters. A radius that an administrator turned off (0) stays off. */
    public function up(): void
    {
        $saved = Setting::where('key', 'gps_radius')->value('value');
        if (is_numeric($saved) && (int) $saved > 0) {
            Setting::set('gps_radius', (string) LocationIntegrityService::DEFAULT_SESSION_RADIUS_METERS, false);
        }
    }

    public function down(): void
    {
        // The earlier radius is not known here. An administrator can change it in the settings.
    }
};
