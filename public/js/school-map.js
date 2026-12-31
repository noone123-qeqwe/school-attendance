/**
 * The pictures under the maps: satellite with streets and place names, or the plain street map.
 * Returns both, so the page can tell the teacher when a part does not load.
 */
window.addSchoolMapLayers = function (map) {
    const esri = (name, options) => L.tileLayer(
        `https://server.arcgisonline.com/ArcGIS/rest/services/${name}/MapServer/tile/{z}/{y}/{x}`,
        { maxZoom: 21, ...options },
    );
    // The satellite pictures of the school go up to zoom 18 and the names up to 17. Closer in they are enlarged,
    // and the names are left out once they would cover the buildings.
    const satellite = L.layerGroup([
        esri('World_Imagery', { maxNativeZoom: 18, attribution: 'Tiles © Esri, Maxar, Earthstar Geographics' }),
        esri('Reference/World_Transportation', { maxNativeZoom: 17, maxZoom: 18, zIndex: 2 }),
        esri('Reference/World_Boundaries_and_Places', { maxNativeZoom: 17, maxZoom: 18, zIndex: 3 }),
    ]);
    const street = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxNativeZoom: 19, maxZoom: 21, attribution: '© OpenStreetMap',
    });
    satellite.addTo(map);
    L.control.layers({ Satellite: satellite, Street: street }, null, { collapsed: false }).addTo(map);
    return [...satellite.getLayers(), street];
};
