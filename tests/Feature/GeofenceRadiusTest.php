<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\LocationIntegrityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Every session checks 25 meters unless an administrator sets another radius or turns the check off. */
class GeofenceRadiusTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_radius_is_25_meters_when_nothing_is_saved(): void
    {
        Setting::where('key', 'gps_radius')->delete();

        $this->assertSame(25, LocationIntegrityService::defaultCampusRadius());
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function savedRadii(): array
    {
        return ['the old default' => ['50', 25], 'a wide area' => ['200', 25], 'a small area' => ['10', 25], 'turned off' => ['0', 0], 'left empty' => ['', 25]];
    }

    #[DataProvider('savedRadii')]
    public function test_the_update_changes_a_saved_radius_to_25_meters(string $saved, int $expected): void
    {
        Setting::updateOrCreate(['key' => 'gps_radius'], ['value' => $saved]);

        (require database_path('migrations/2026_12_29_000001_set_geofence_radius_to_25_meters.php'))->up();

        $this->assertSame($expected, LocationIntegrityService::defaultCampusRadius());
    }

    public function test_a_25_meter_area_accepts_only_readings_inside_it(): void
    {
        $integrity = new LocationIntegrityService();

        foreach ([[5, 15, true, false], [13, 20, true, false], [25, 25, true, false], [10, 26, false, true], [26, 5, false, true], [40, 20, false, true], [40, 5, false, false]] as [$distance, $accuracy, $inside, $uncertain]) {
            $this->assertSame($inside, $integrity->isInside($distance, 25, $accuracy), "{$distance} m, exact to {$accuracy} m");
            $this->assertSame($uncertain, $integrity->isUncertainBoundary($distance, 25, $accuracy), "{$distance} m, exact to {$accuracy} m");
        }
    }
}
