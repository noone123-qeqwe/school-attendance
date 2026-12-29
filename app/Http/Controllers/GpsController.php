<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Rules\ValidCoordinate;
use App\Services\LocationIntegrityService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class GpsController extends Controller
{
    public function showConfig()
    {
        abort_unless(Auth::user()?->canMutateAsAdmin(), 403, 'Unauthorized. Administrator access required.');

        $rawLat = Setting::get('gps_lat', '12.37186');
        $rawLng = Setting::get('gps_lng', '123.62011');
        $rawRadius = Setting::get('gps_radius', (string) LocationIntegrityService::DEFAULT_SESSION_RADIUS_METERS);
        $currentLat = is_numeric($rawLat) ? (string) $rawLat : '12.37186';
        $currentLng = is_numeric($rawLng) ? (string) $rawLng : '123.62011';
        $currentRadius = is_numeric($rawRadius) ? (string) max(10, min(1000, (int) $rawRadius)) : (string) LocationIntegrityService::DEFAULT_SESSION_RADIUS_METERS;

        return view('admin.gps-config', compact('currentLat', 'currentLng', 'currentRadius'));
    }

    public function updateConfig(Request $request)
    {
        abort_unless(Auth::user()?->canMutateAsAdmin(), 403, 'Unauthorized. Administrator access required.');

        $validated = $request->validate([
            'latitude' => ['required', ValidCoordinate::latitude()],
            'longitude' => ['required', ValidCoordinate::longitude()],
            'radius' => 'required|integer|min:10|max:1000',
        ]);

        $lat = (float) $validated['latitude'];
        $lng = (float) $validated['longitude'];
        if (LocationIntegrityService::isNullIsland($lat, $lng)) {
            return back()->withErrors(['latitude' => 'Invalid coordinates (0, 0 is not a valid campus location).'])->withInput();
        }
        $radius = (int) $validated['radius'];

        DB::transaction(function () use ($lat, $lng, $radius): void {
            Setting::set('gps_lat', number_format($lat, 6, '.', ''));
            Setting::set('gps_lng', number_format($lng, 6, '.', ''));
            Setting::set('gps_radius', (string) $radius);
        });
        Setting::flushCache();

        activity('security')
            ->causedBy(Auth::user())
            ->withProperties([
                'gps_lat' => number_format($lat, 6, '.', ''),
                'gps_lng' => number_format($lng, 6, '.', ''),
                'gps_radius' => $radius,
                'ip' => $request->ip(),
            ])
            ->log('Updated campus GPS geofence configuration');

        return redirect()->back()->with('success', 'GPS coordinates updated successfully!');
    }

    public function quickUpdate(Request $request)
    {
        abort_unless(Auth::user()?->canMutateAsAdmin(), 403, 'Unauthorized. Administrator access required.');

        $validated = $request->validate([
            'latitude' => ['required', ValidCoordinate::latitude()],
            'longitude' => ['required', ValidCoordinate::longitude()],
            'radius' => 'nullable|integer|min:10|max:1000',
        ]);

        $lat = (float) $validated['latitude'];
        $lng = (float) $validated['longitude'];
        if (LocationIntegrityService::isNullIsland($lat, $lng)) {
            return response()->json(['success' => false, 'message' => 'Invalid coordinates (0, 0 is not a valid campus location).'], 422);
        }

        // Preserve configured campus radius unless explicitly provided
        $radius = isset($validated['radius'])
            ? (int) $validated['radius']
            : (LocationIntegrityService::defaultCampusRadius() ?: LocationIntegrityService::DEFAULT_SESSION_RADIUS_METERS);

        DB::transaction(function () use ($lat, $lng, $radius): void {
            Setting::set('gps_lat', number_format($lat, 6, '.', ''));
            Setting::set('gps_lng', number_format($lng, 6, '.', ''));
            Setting::set('gps_radius', (string) $radius);
        });
        Setting::flushCache();

        activity('security')
            ->causedBy(Auth::user())
            ->withProperties([
                'gps_lat' => number_format($lat, 6, '.', ''),
                'gps_lng' => number_format($lng, 6, '.', ''),
                'gps_radius' => $radius,
                'ip' => $request->ip(),
            ])
            ->log('Quick-updated campus GPS geofence coordinates');

        return response()->json(['success' => true, 'message' => 'Coordinates updated successfully!', 'radius' => $radius], 200, ['Cache-Control' => 'private, no-store']);
    }
}
