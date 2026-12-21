(() => {
    'use strict';

    const DETAIL_ZOOM_THRESHOLD = 13.5;
    const state = {
        initialized: false,
        activeParcel: null,
        basket: new Map(),
        territories: [],
        overviewMarkers: [],
        fetchController: null,
        debounceTimer: null,
        searchTimer: null,
    };

    const el = {
        statusMode: document.getElementById('status-mode'),
        statusMetrics: document.getElementById('status-metrics'),
        emptyBanner: document.getElementById('empty-db-banner'),
        filterKu: document.getElementById('filter-ku'),
        filterType: document.getElementById('filter-type'),
        filterArea: document.getElementById('filter-area'),
        basemapSelect: document.getElementById('basemap-select'),
        searchInput: document.getElementById('search-input'),
        searchResults: document.getElementById('search-results'),
        detailDrawer: document.getElementById('detail-drawer'),
        detailClose: document.getElementById('detail-close'),
        detailTypeBadge: document.getElementById('detail-type-badge'),
        detailTitle: document.getElementById('detail-title'),
        detailKu: document.getElementById('detail-ku'),
        detailArea: document.getElementById('detail-area'),
        detailPerimeter: document.getElementById('detail-perimeter'),
        detailRef: document.getElementById('detail-ref'),
        detailCoords: document.getElementById('detail-coords'),
        detailValid: document.getElementById('detail-valid'),
        btnToggleBasket: document.getElementById('btn-toggle-basket'),
        btnCopyInfo: document.getElementById('btn-copy-info'),
        btnClearBasket: document.getElementById('btn-clear-basket'),
        btnExportCsv: document.getElementById('btn-export-csv'),
        basketCount: document.getElementById('basket-count'),
        basketList: document.getElementById('basket-list'),
        basketSummary: document.getElementById('basket-summary'),
        basketTotalArea: document.getElementById('basket-total-area'),
        basketTotalPrice: document.getElementById('basket-total-price'),
        pricePerM2: document.getElementById('price-per-m2'),
    };

    if (typeof maplibregl === 'undefined') {
        el.statusMode.textContent = 'Chyba: MapLibre GL se nenačetl';
        return;
    }

    const map = new maplibregl.Map({
        container: 'map',
        center: [15.3518, 50.4371],
        zoom: 14.6,
        maxZoom: 20,
        minZoom: 9,
        style: {
            version: 8,
            sources: {
                osm: {
                    type: 'raster',
                    tiles: ["https://tile.openstreetmap.org/{z}/{x}/{y}.png"],
                    tileSize: 256,
                    attribution: '&copy; OpenStreetMap, CARTO &amp; ČÚZK (INSPIRE CP)',
                },
                orto: {
                    type: 'raster',
                    tiles: [
                        'https://ags.cuzk.gov.cz/arcgis1/services/ORTOFOTO/MapServer/WMSServer?SERVICE=WMS&VERSION=1.3.0&REQUEST=GetMap&FORMAT=image/jpeg&TRANSPARENT=false&LAYERS=0&CRS=EPSG:3857&STYLES=&WIDTH=256&HEIGHT=256&BBOX={bbox-epsg-3857}',
                    ],
                    tileSize: 256,
                    attribution: '&copy; ČÚZK Ortofoto',
                },
            },
            layers: [
                { id: 'layer-osm', type: 'raster', source: 'osm' },
                { id: 'layer-orto', type: 'raster', source: 'orto', layout: { visibility: 'none' } },
            ],
        },
    });

    map.addControl(new maplibregl.NavigationControl(), 'bottom-right');
    map.addControl(new maplibregl.ScaleControl({ maxWidth: 140, unit: 'metric' }), 'bottom-right');
    map.boxZoom.disable();

    let isShiftDown = false;
    window.addEventListener('keydown', (e) => { if (e.key === 'Shift') isShiftDown = true; });
    window.addEventListener('keyup', (e) => { if (e.key === 'Shift') isShiftDown = false; });
    window.addEventListener('blur', () => { isShiftDown = false; });

    async function bootstrapApp() {
        if (state.initialized) return;
        state.initialized = true;
        try {
            initMapLayers();
            await loadOverview();
            await loadViewportData();
        } catch (err) {
            el.statusMode.textContent = 'Chyba načítání';
            el.statusMetrics.textContent = err.message || String(err);
            console.error(err);
        }
    }

    map.on('style.load', bootstrapApp);
    map.on('load', bootstrapApp);
    if (map.isStyleLoaded()) {
        bootstrapApp();
    }

    map.on('moveend', () => scheduleViewportLoad(120));

    function initMapLayers() {
        map.addSource('parcels', {
            type: 'geojson',
            data: { type: 'FeatureCollection', features: [] },
        });

        map.addSource('selected-parcels', {
            type: 'geojson',
            data: { type: 'FeatureCollection', features: [] },
        });

        map.addLayer({
            id: 'parcels-fill',
            type: 'fill',
            source: 'parcels',
            paint: {
                'fill-color': [
                    'case',
                    ['==', ['get', 't'], 'stavebni'],
                    '#f97316',
                    ['>=', ['get', 'a'], 5000],
                    '#10b981',
                    '#0ea5e9',
                ],
                'fill-opacity': [
                    'case',
                    ['boolean', ['feature-state', 'hover'], false],
                    0.52,
                    0.28,
                ],
            },
        });

        map.addLayer({
            id: 'parcels-outline',
            type: 'line',
            source: 'parcels',
            paint: {
                'line-color': [
                    'case',
                    ['==', ['get', 't'], 'stavebni'],
                    '#c2410c',
                    '#0369a1',
                ],
                'line-width': ['interpolate', ['linear'], ['zoom'], 13.5, 0.7, 17, 1.8],
                'line-opacity': 0.85,
            },
        });

        map.addLayer({
            id: 'selected-fill',
            type: 'fill',
            source: 'selected-parcels',
            paint: {
                'fill-color': '#f59e0b',
                'fill-opacity': 0.55,
            },
        });

        map.addLayer({
            id: 'selected-outline',
            type: 'line',
            source: 'selected-parcels',
            paint: {
                'line-color': '#b45309',
                'line-width': 2.6,
            },
        });

        map.addSource('active-parcel', {
            type: 'geojson',
            data: { type: 'FeatureCollection', features: [] },
        });

        map.addLayer({
            id: 'active-outline',
            type: 'line',
            source: 'active-parcel',
            paint: {
                'line-color': '#0f172a',
                'line-width': 3,
                'line-dasharray': [2, 1.5],
            },
        });

        map.addLayer({
            id: 'parcels-labels',
            type: 'symbol',
            source: 'parcels',
            minzoom: 15.6,
            layout: {
                'text-field': ['get', 'p'],
                'text-size': 11,
                'text-allow-overlap': false,
            },
            paint: {
                'text-color': '#0f172a',
                'text-halo-color': '#ffffff',
                'text-halo-width': 1.5,
            },
        });

        let hoveredId = null;
        map.on('mousemove', 'parcels-fill', (e) => {
            map.getCanvas().style.cursor = 'pointer';
            if (!e.features || e.features.length === 0) return;
            const id = e.features[0].id;
            if (hoveredId !== null && hoveredId !== id) {
                map.setFeatureState({ source: 'parcels', id: hoveredId }, { hover: false });
            }
            hoveredId = id;
            map.setFeatureState({ source: 'parcels', id: hoveredId }, { hover: true });
        });

        map.on('mouseleave', 'parcels-fill', () => {
            map.getCanvas().style.cursor = '';
            if (hoveredId !== null) {
                map.setFeatureState({ source: 'parcels', id: hoveredId }, { hover: false });
                hoveredId = null;
            }
        });

        map.on('click', 'parcels-fill', async (e) => {
            if (!e.features || e.features.length === 0) return;
            const parcelId = Number(e.features[0].properties.id);
            const isShift = Boolean(isShiftDown || (e.originalEvent && e.originalEvent.shiftKey));
            await openParcelDetail(parcelId, isShift);
        });
    }
    async function loadOverview() {
        const res = await fetch('/api/overview');
        if (!res.ok) throw new Error(`API overview HTTP ${res.status}`);
        const data = await res.json();
        state.territories = data.territories || [];
        const totalParcels = Number(data.stats?.total_parcels || 0);

        if (totalParcels === 0) {
            el.emptyBanner.classList.remove('hidden');
            el.statusMode.textContent = 'Prázdná databáze';
            return;
        }

        el.emptyBanner.classList.add('hidden');
        for (const ku of state.territories) {
            const opt = document.createElement('option');
            opt.value = String(ku.ku_code);
            opt.textContent = `${ku.ku_name} (${Number(ku.parcel_count).toLocaleString('cs-CZ')})`;
            el.filterKu.appendChild(opt);
        }
    }

    function scheduleViewportLoad(delayMs) {
        clearTimeout(state.debounceTimer);
        state.debounceTimer = setTimeout(loadViewportData, delayMs);
    }

    async function loadViewportData() {
        if (!state.initialized) return;
        const zoom = map.getZoom();

        if (zoom < DETAIL_ZOOM_THRESHOLD) {
            clearParcelSource();
            renderOverviewClusters();
            el.statusMode.className = 'pill pill-overview';
            el.statusMode.textContent = 'Přehled okresu (k.ú.)';
            el.statusMetrics.textContent = `${state.territories.length} k.ú. • přibližte pro parcely`;
            return;
        }

        clearOverviewClusters();

        if (state.fetchController) {
            state.fetchController.abort();
        }
        state.fetchController = new AbortController();

        const bounds = map.getBounds();
        const params = new URLSearchParams({
            bbox: [
                bounds.getWest().toFixed(6),
                bounds.getSouth().toFixed(6),
                bounds.getEast().toFixed(6),
                bounds.getNorth().toFixed(6),
            ].join(','),
            zoom: zoom.toFixed(2),
            minArea: el.filterArea.value,
            type: el.filterType.value,
            ku: el.filterKu.value,
        });

        try {
            const res = await fetch(`/api/parcels?${params.toString()}`, {
                signal: state.fetchController.signal,
            });
            if (!res.ok) throw new Error(`API parcels HTTP ${res.status}`);
            const geojson = await res.json();
            const src = map.getSource('parcels');
            if (src) {
                src.setData(geojson);
            }

            el.statusMode.className = 'pill pill-info';
            el.statusMode.textContent = geojson.truncated
                ? `Limit ${geojson.count} parcel (přibližte)`
                : 'Detail parcel';
            el.statusMetrics.textContent = `${Number(geojson.count).toLocaleString('cs-CZ')} parcel • ${geojson.meta_ms ?? 0} ms`;
        } catch (err) {
            if (err.name !== 'AbortError') {
                el.statusMode.textContent = 'Chyba API';
                el.statusMetrics.textContent = err.message || String(err);
                console.error(err);
            }
        }
    }

    function clearParcelSource() {
        const src = map.getSource('parcels');
        if (src) {
            src.setData({ type: 'FeatureCollection', features: [] });
        }
    }

    function renderOverviewClusters() {
        if (state.overviewMarkers.length > 0) return;

        for (const ku of state.territories) {
            const badge = document.createElement('div');
            badge.className = 'ku-cluster-marker';
            badge.textContent = `${ku.ku_name} (${Number(ku.parcel_count).toLocaleString('cs-CZ')})`;
            badge.title = `Přiblížit na k.ú. ${ku.ku_name}`;
            badge.addEventListener('click', () => {
                map.flyTo({
                    center: [Number(ku.center_lon), Number(ku.center_lat)],
                    zoom: 14.5,
                    duration: 900,
                });
            });

            const marker = new maplibregl.Marker({ element: badge })
                .setLngLat([Number(ku.center_lon), Number(ku.center_lat)])
                .addTo(map);
            state.overviewMarkers.push(marker);
        }
    }

    function clearOverviewClusters() {
        for (const m of state.overviewMarkers) {
            m.remove();
        }
        state.overviewMarkers = [];
    }

    async function openParcelDetail(parcelId, toggleBasketImmediately = false) {
        const res = await fetch(`/api/parcel?id=${parcelId}`);
        if (!res.ok) return;
        const data = await res.json();
        const p = data.parcel;
        if (!p) return;

        state.activeParcel = p;

        if (toggleBasketImmediately) {
            toggleParcelInBasket(p);
        }

        el.detailDrawer.classList.remove('hidden');
        el.detailTitle.textContent = `Parcela č. ${p.parcel_number}`;
        el.detailTypeBadge.textContent = p.parcel_type === 'stavebni' ? 'Stavební parcela' : 'Pozemková parcela';
        el.detailKu.textContent = `${p.ku_name} (${p.ku_code})`;

        const ha = (p.area_m2 / 10000).toFixed(4);
        el.detailArea.textContent = `${Number(p.area_m2).toLocaleString('cs-CZ')} m² (${ha} ha)`;
        el.detailPerimeter.textContent = `${Number(p.perimeter_m).toLocaleString('cs-CZ')} m`;
        el.detailRef.textContent = p.national_ref || `${p.ku_code}/${p.parcel_number}`;
        el.detailCoords.textContent = `${p.center_lat.toFixed(6)}, ${p.center_lon.toFixed(6)}`;
        el.detailValid.textContent = p.valid_from || 'Neuvedeno';

        const knLink = el.detailDrawer.querySelector('a[href*="cuzk"]');
        if (knLink) {
            const [jtskX, jtskY] = wgs84ToSjtsk(Number(p.center_lon), Number(p.center_lat));
            knLink.href = `https://nahlizenidokn.cuzk.gov.cz/MapaIdentifikace.aspx?l=KN&x=${Math.round(-jtskY)}&y=${Math.round(-jtskX)}`;
        }

        updateBasketButtonLabel();
        syncSelectedPolygons();
    }

    function toggleParcelInBasket(parcel) {
        if (state.basket.has(parcel.id)) {
            state.basket.delete(parcel.id);
        } else {
            state.basket.set(parcel.id, parcel);
        }
        renderBasket();
        updateBasketButtonLabel();
        syncSelectedPolygons();
    }

    function updateBasketButtonLabel() {
        if (!state.activeParcel) return;
        const inBasket = state.basket.has(state.activeParcel.id);
        el.btnToggleBasket.textContent = inBasket
            ? '✓ Odebrat z výběru k výkupu'
            : '+ Přidat do výběru k výkupu';
    }

    function syncSelectedPolygons() {
        const basketFeatures = [];
        for (const [id, p] of state.basket.entries()) {
            if (!p.geometry) continue;
            basketFeatures.push({
                type: 'Feature',
                geometry: p.geometry,
                properties: { id },
            });
        }

        const selectedSrc = map.getSource('selected-parcels');
        if (selectedSrc) {
            selectedSrc.setData({ type: 'FeatureCollection', features: basketFeatures });
        }

        const activeFeatures = [];
        if (state.activeParcel && state.activeParcel.geometry) {
            activeFeatures.push({
                type: 'Feature',
                geometry: state.activeParcel.geometry,
                properties: { id: state.activeParcel.id },
            });
        }

        const activeSrc = map.getSource('active-parcel');
        if (activeSrc) {
            activeSrc.setData({ type: 'FeatureCollection', features: activeFeatures });
        }
    }

    function renderBasket() {
        const items = Array.from(state.basket.values());
        el.basketCount.textContent = String(items.length);
        el.basketList.innerHTML = '';

        if (items.length === 0) {
            el.basketSummary.classList.add('hidden');
            return;
        }

        el.basketSummary.classList.remove('hidden');
        let totalM2 = 0;

        for (const p of items) {
            totalM2 += Number(p.area_m2 || 0);
            const row = document.createElement('div');
            row.className = 'basket-item';
            row.innerHTML = `
                <span><strong>${escapeHtml(p.parcel_number)}</strong> • ${escapeHtml(p.ku_name)} (${Number(p.area_m2).toLocaleString('cs-CZ')} m²)</span>
                <button title="Odebrat">&times;</button>
            `;
            row.querySelector('button').addEventListener('click', () => toggleParcelInBasket(p));
            el.basketList.appendChild(row);
        }

        const totalHa = (totalM2 / 10000).toFixed(4);
        el.basketTotalArea.textContent = `${Math.round(totalM2).toLocaleString('cs-CZ')} m² (${totalHa} ha)`;

        const price = Math.max(0, Number(el.pricePerM2.value || 0));
        const totalCzk = Math.round(totalM2 * price);
        el.basketTotalPrice.textContent = `${totalCzk.toLocaleString('cs-CZ')} Kč`;
    }

    el.searchInput.addEventListener('input', () => {
        clearTimeout(state.searchTimer);
        const q = el.searchInput.value.trim();
        if (q.length < 1) {
            el.searchResults.classList.add('hidden');
            return;
        }

        state.searchTimer = setTimeout(async () => {
            const res = await fetch(`/api/search?q=${encodeURIComponent(q)}`);
            const data = await res.json();
            const results = data.results || [];
            el.searchResults.innerHTML = '';

            if (results.length === 0) {
                el.searchResults.innerHTML = '<div class="search-item"><small>Žádná parcela nenalezena.</small></div>';
                el.searchResults.classList.remove('hidden');
                return;
            }

            for (const item of results) {
                const div = document.createElement('div');
                div.className = 'search-item';
                div.innerHTML = `
                    <div>
                        <strong>p. č. ${escapeHtml(item.parcel_number)}</strong>
                        <small> • ${escapeHtml(item.ku_name)}</small>
                    </div>
                    <small>${Number(item.area_m2).toLocaleString('cs-CZ')} m²</small>
                `;
                div.addEventListener('click', async () => {
                    el.searchResults.classList.add('hidden');
                    map.flyTo({
                        center: [Number(item.center_lon), Number(item.center_lat)],
                        zoom: 17,
                        duration: 900,
                    });
                    await openParcelDetail(Number(item.id), false);
                });
                el.searchResults.appendChild(div);
            }
            el.searchResults.classList.remove('hidden');
        }, 180);
    });

    document.addEventListener('click', (e) => {
        if (!e.target.closest('.search-box')) {
            el.searchResults.classList.add('hidden');
        }
    });

    el.filterKu.addEventListener('change', () => {
        const selectedKu = Number(el.filterKu.value);
        if (selectedKu > 0) {
            const ku = state.territories.find((t) => Number(t.ku_code) === selectedKu);
            if (ku) {
                map.flyTo({
                    center: [Number(ku.center_lon), Number(ku.center_lat)],
                    zoom: 14.5,
                    duration: 800,
                });
            }
        }
        scheduleViewportLoad(0);
    });

    el.filterType.addEventListener('change', () => scheduleViewportLoad(0));
    el.filterArea.addEventListener('change', () => scheduleViewportLoad(0));

    el.basemapSelect.addEventListener('change', () => {
        const isOrto = el.basemapSelect.value === 'orto';
        map.setLayoutProperty('layer-osm', 'visibility', isOrto ? 'none' : 'visible');
        map.setLayoutProperty('layer-orto', 'visibility', isOrto ? 'visible' : 'none');
    });

    el.detailClose.addEventListener('click', () => {
        el.detailDrawer.classList.add('hidden');
        state.activeParcel = null;
        syncSelectedPolygons();
    });

    el.btnToggleBasket.addEventListener('click', () => {
        if (state.activeParcel) {
            toggleParcelInBasket(state.activeParcel);
        }
    });

    el.btnCopyInfo.addEventListener('click', async () => {
        if (!state.activeParcel) return;
        const p = state.activeParcel;
        const text = `Parcela č. ${p.parcel_number}, k.ú. ${p.ku_name} (${p.ku_code}), výměra ${p.area_m2} m²`;
        await navigator.clipboard.writeText(text);
        el.btnCopyInfo.textContent = '✓ Zkopírováno do schránky';
        setTimeout(() => {
            el.btnCopyInfo.textContent = 'Zkopírovat identifikaci parcely';
        }, 1600);
    });

    el.btnClearBasket.addEventListener('click', () => {
        state.basket.clear();
        renderBasket();
        updateBasketButtonLabel();
        syncSelectedPolygons();
    });

    el.pricePerM2.addEventListener('input', renderBasket);

    el.btnExportCsv.addEventListener('click', () => {
        const items = Array.from(state.basket.values());
        if (items.length === 0) return;

        const price = Math.max(0, Number(el.pricePerM2.value || 0));
        const rows = [
            ['Parcelní číslo', 'Typ parcely', 'Katastrální území', 'Kód k.ú.', 'Výměra (m2)', 'Odhad ceny (Kč)', 'GPS Lat', 'GPS Lon'],
        ];

        for (const p of items) {
            rows.push([
                p.parcel_number,
                p.parcel_type,
                p.ku_name,
                p.ku_code,
                p.area_m2,
                Math.round(p.area_m2 * price),
                p.center_lat,
                p.center_lon,
            ]);
        }

        const csv = '\uFEFF' + rows.map((r) => r.map((v) => `"${String(v).replaceAll('"', '""')}"`).join(';')).join('\r\n');
        const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = `viagem-vykup-jicin-${new Date().toISOString().slice(0, 10)}.csv`;
        a.click();
        URL.revokeObjectURL(url);
    });

    function wgs84ToSjtsk(lonDeg, latDeg) {
        const deg2rad = Math.PI / 180;
        const lon = lonDeg * deg2rad;
        const lat = latDeg * deg2rad;

        const aWgs = 6378137.0, fWgs = 1 / 298.257223563;
        const e2Wgs = 2 * fWgs - fWgs * fWgs;
        const nWgs = aWgs / Math.sqrt(1 - e2Wgs * Math.sin(lat) ** 2);
        const h = 250.0;
        const xw = (nWgs + h) * Math.cos(lat) * Math.cos(lon);
        const yw = (nWgs + h) * Math.cos(lat) * Math.sin(lon);
        const zw = (nWgs * (1 - e2Wgs) + h) * Math.sin(lat);

        const dx = 570.8, dy = 85.7, dz = 462.8;
        const wx = 4.998 / 206264.806247096, wy = 1.587 / 206264.806247096, wz = 5.261 / 206264.806247096;
        const scale = 1 + 3.56e-6;
        const tx = (xw - dx) / scale, ty = (yw - dy) / scale, tz = (zw - dz) / scale;
        const xb = tx - wz * ty + wy * tz;
        const yb = wz * tx + ty - wx * tz;
        const zb = -wy * tx + wx * ty + tz;

        const aBes = 6377397.155, fBes = 1 / 299.1528128;
        const e2Bes = 2 * fBes - fBes * fBes, eBes = Math.sqrt(e2Bes);
        const p = Math.hypot(xb, yb);
        const lBes = Math.atan2(yb, xb);
        let bBes = Math.atan2(zb, p * (1 - e2Bes));
        for (let i = 0; i < 5; i++) {
            const nBes = aBes / Math.sqrt(1 - e2Bes * Math.sin(bBes) ** 2);
            bBes = Math.atan2(zb + e2Bes * nBes * Math.sin(bBes), p);
        }

        const alpha = 1.000597498371542, k = 1.003419163966575;
        const eSinB = eBes * Math.sin(bBes);
        const u = 2 * Math.atan(k * Math.tan(bBes / 2 + Math.PI / 4) ** alpha * ((1 - eSinB) / (1 + eSinB)) ** (alpha * eBes / 2)) - Math.PI / 2;
        const dv = alpha * (0.433423430911925 - lBes);

        const z0 = 0.528627763018432, s0 = 1.370083462815552;
        const s = Math.asin(Math.max(-1, Math.min(1, Math.sin(u) * Math.cos(z0) + Math.cos(u) * Math.sin(z0) * Math.cos(dv))));
        const d = Math.asin(Math.max(-1, Math.min(1, (Math.cos(u) * Math.sin(dv)) / Math.cos(s))));

        const n = 0.97992470462083, rho0 = 1298039.0046;
        const rho = rho0 * (Math.tan(Math.PI / 4 + s0 / 2) / Math.tan(Math.PI / 4 + s / 2)) ** n;
        const eps = n * d;
        return [rho * Math.cos(eps), rho * Math.sin(eps)];
    }

    function escapeHtml(str) {
        return String(str)
            .replaceAll('&', '&amp;')
            .replaceAll('<', '&lt;')
            .replaceAll('>', '&gt;')
            .replaceAll('"', '&quot;');
    }
})();

