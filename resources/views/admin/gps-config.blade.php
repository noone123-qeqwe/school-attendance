@extends('layouts.app')
@section('page-title', 'Classroom location')

@push('styles')
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.css" integrity="sha384-sHL9NAb7lN7rfvG5lfHpm643Xkcjzp4jFvuavGOndn6pjVqS6ny56CAt3nsEVT4H" crossorigin="anonymous"/>
<style>
    #map { height: 400px; width: 100%; border-radius: 12px; z-index: 1; }
    .gps-pin { display: grid; place-items: end center; color: #b3202c; font-size: 2.125rem; line-height: 1; text-shadow: 0 1px 3px rgba(0, 0, 0, .45); }
</style>
@endpush

@section('content')
<div>
    <div>
        <div>
            <header class="admin-section-masthead">
                <div>
                    <h1 data-same-title>Classroom location</h1>
                    <p>Set where the school is and how near students must be to check in.</p>
                </div>
            </header>
            <div class="card">
                <div class="card-body" style="padding:20px;">
                    <div class="af-flash-banner is-info" role="status">
                        <i class="bi bi-geo-alt-fill" aria-hidden="true"></i>
                        <span><strong>Current School Location:</strong> <span id="display-lat">{{ $currentLat }}</span>°N, <span id="display-lng">{{ $currentLng }}</span>°E (<span id="display-radius">{{ $currentRadius }}</span>m radius)</span>
                    </div>
                    
                    <div class="mb-4">
                        <div id="map"></div>
                        <div class="text-muted mt-2 small"><i class="bi bi-info-circle"></i> Drag the marker or click on the map to set the school location.</div>
                    </div>

                    <form data-guard-unsaved method="POST" action="{{ route('admin.gps.update') }}">
                        @csrf
                        
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="latitude" class="form-label">Latitude</label>
                                    <input type="number" step="any" min="-90" max="90" class="form-control @error('latitude') is-invalid @enderror" 
                                           id="latitude" name="latitude" value="{{ old('latitude', $currentLat) }}" required>
                                    @error('latitude')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                            </div>
                            
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="longitude" class="form-label">Longitude</label>
                                    <input type="number" step="any" min="-180" max="180" class="form-control @error('longitude') is-invalid @enderror" 
                                           id="longitude" name="longitude" value="{{ old('longitude', $currentLng) }}" required>
                                    @error('longitude')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label for="radius" class="form-label">Allowed Radius (meters)</label>
                            <input type="number" class="form-control @error('radius') is-invalid @enderror" 
                                   id="radius" name="radius" value="{{ old('radius', $currentRadius) }}" 
                                   min="10" max="1000" required>
                            <div class="form-text">Students must be within this distance to clock in (10-1000 meters)</div>
                            @error('radius')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>
                        
                        <div class="mb-3">
                            <button type="button" id="getCurrentLocation" class="btn btn-outline-secondary">
                                <i class="bi bi-crosshair"></i> Use My Current Location
                            </button>
                        </div>
                        
                        <div class="ac-form-actions">
                            <button type="submit" class="btn btn-primary">
                                <i class="bi bi-check-circle"></i> Update GPS Settings
                            </button>
                            <button type="button" class="btn btn-outline-info" onclick="document.getElementById('getCurrentLocation').click()">
                                <i class="bi bi-speedometer2"></i> Test GPS Signal
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script @cspNonce src="https://cdn.jsdelivr.net/npm/leaflet@1.9.4/dist/leaflet.js" integrity="sha384-cxOPjt7s7Iz04uaHJceBmS+qpjv2JkIHNVcuOrM+YHwZOmJGBXI00mdUXEq65HTH" crossorigin="anonymous"></script>
<script @cspNonce>
document.addEventListener('DOMContentLoaded', function() {
    const parsedLat = parseFloat(document.getElementById('latitude').value);
    const parsedLng = parseFloat(document.getElementById('longitude').value);
    const parsedRadius = parseFloat(document.getElementById('radius').value);
    let currentLat = Number.isFinite(parsedLat) && Math.abs(parsedLat) <= 90 ? parsedLat : 12.37186;
    let currentLng = Number.isFinite(parsedLng) && Math.abs(parsedLng) <= 180 ? parsedLng : 123.62011;
    let currentRadius = Number.isFinite(parsedRadius) && parsedRadius >= 10 && parsedRadius <= 1000 ? parsedRadius : @json(\App\Services\LocationIntegrityService::DEFAULT_SESSION_RADIUS_METERS);
    
    // The map comes from another site. If it is blocked, the boxes and the location button still work.
    const noMap = { setView() {}, on() {}, setLatLng() {}, setRadius() {} };
    let map = noMap, marker = noMap, circle = noMap;
    if (window.L) {
        map = L.map('map').setView([currentLat, currentLng], 17);

        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '© OpenStreetMap'
        }).addTo(map);

        marker = L.marker([currentLat, currentLng], {
            draggable: true,
            title: 'Campus location. Drag to move.',
            // The default pin is an image from a site the security policy blocks.
            icon: L.divIcon({ className: 'gps-pin', html: '<i class="bi bi-geo-alt-fill" aria-hidden="true"></i>', iconSize: [36, 36], iconAnchor: [18, 34] })
        }).addTo(map);
        circle = L.circle([currentLat, currentLng], {
            color: 'blue',
            fillColor: '#3085d6',
            fillOpacity: 0.2,
            radius: currentRadius
        }).addTo(map);
    } else {
        document.getElementById('map').textContent = 'The map could not load. You can still type the coordinates or use your current location.';
    }

    function updateInputs(lat, lng) {
        document.getElementById('latitude').value = lat.toFixed(6);
        document.getElementById('longitude').value = lng.toFixed(6);
        document.getElementById('display-lat').innerText = lat.toFixed(6);
        document.getElementById('display-lng').innerText = lng.toFixed(6);
    }
    
    marker.on('dragend', function(e) {
        let position = marker.getLatLng();
        updateInputs(position.lat, position.lng);
        circle.setLatLng(position);
    });
    
    map.on('click', function(e) {
        marker.setLatLng(e.latlng);
        circle.setLatLng(e.latlng);
        updateInputs(e.latlng.lat, e.latlng.lng);
    });
    
    document.getElementById('radius').addEventListener('input', function(e) {
        let r = Math.min(1000, Math.max(10, parseFloat(e.target.value) || 10));
        circle.setRadius(r);
        document.getElementById('display-radius').innerText = r;
    });

    document.getElementById('latitude').addEventListener('input', function(e) {
        let lat = parseFloat(e.target.value);
        let lng = parseFloat(document.getElementById('longitude').value);
        if (!Number.isFinite(lat) || !Number.isFinite(lng) || Math.abs(lat) > 90 || Math.abs(lng) > 180) return;
        let newLatLng = [lat, lng];
        marker.setLatLng(newLatLng);
        circle.setLatLng(newLatLng);
        map.setView(newLatLng);
        document.getElementById('display-lat').innerText = lat.toFixed(6);
    });

    document.getElementById('longitude').addEventListener('input', function(e) {
        let lat = parseFloat(document.getElementById('latitude').value);
        let lng = parseFloat(e.target.value);
        if (!Number.isFinite(lat) || !Number.isFinite(lng) || Math.abs(lat) > 90 || Math.abs(lng) > 180) return;
        let newLatLng = [lat, lng];
        marker.setLatLng(newLatLng);
        circle.setLatLng(newLatLng);
        map.setView(newLatLng);
        document.getElementById('display-lng').innerText = lng.toFixed(6);
    });
    
    document.getElementById('getCurrentLocation').addEventListener('click', async function() {
        const btn = this;
        btn.disabled = true;
        btn.innerHTML = '<i class="bi bi-hourglass-split"></i> Locking GPS...';

        if (!navigator.geolocation || !window.GpsSampler) {
            window.showAfToast?.('GPS capture is not supported on this device or browser.', 'error');
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-crosshair"></i> Use My Current Location';
            return;
        }

        const result = await window.GpsSampler.capturePosition({
            timeoutMs: 15000,
            settleMs: 4000,
            targetAccuracy: 12,
            maxAcceptableAccuracy: 50,
            minClusterSamples: 3,
            maxSamples: 6,
            allowSingleFallback: true,
            onSample: ({ estimate, bestRawAccuracy, sampleCount }) => {
                if (estimate) {
                    btn.innerHTML = '<i class="bi bi-hourglass-split"></i> Averaging (±' + Math.round(estimate.acc) + 'm, ' + sampleCount + ')...';
                } else if (Number.isFinite(bestRawAccuracy)) {
                    btn.innerHTML = '<i class="bi bi-hourglass-split"></i> Refining (±' + Math.round(bestRawAccuracy) + 'm)...';
                }
            },
        });

        if (!result.ok || !result.fix || result.fix.acc > 50) {
            const msg = result.reason === 'permission_denied'
                ? 'GPS Error: Permission denied'
                : (Number.isFinite(result.bestRawAccuracy)
                    ? 'GPS accuracy is too low (±' + Math.round(result.bestRawAccuracy) + 'm). Move near a window or use a device with GPS.'
                    : 'GPS Error: Unable to obtain a reliable fix');
            window.showAfToast?.(msg, 'error', 5200);
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-crosshair"></i> Use My Current Location';
            return;
        }

        const lat = result.fix.lat;
        const lng = result.fix.lng;

        updateInputs(lat, lng);
        const newLatLng = [lat, lng];
        marker.setLatLng(newLatLng);
        circle.setLatLng(newLatLng);
        map.setView(newLatLng, 17);

        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-check-circle"></i> Updated (±' + Math.round(result.fix.acc) + 'm)';
        btn.classList.remove('btn-outline-secondary');
        btn.classList.add('btn-success');

        setTimeout(() => {
            btn.innerHTML = '<i class="bi bi-crosshair"></i> Use My Current Location';
            btn.classList.remove('btn-success');
            btn.classList.add('btn-outline-secondary');
        }, 2500);
    });
});
</script>
@endpush
@endsection
