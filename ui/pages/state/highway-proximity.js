/*! SaQshi Open Source | Highway Proximity Map | 2026-11-18 */
(function (window, document) {
    "use strict";
    window.SQ = window.SQ || {};
    const SQ = window.SQ;
    let map, facilityMarker, highwayLayer, nearestMarker, routeLayer, routeLabel, circles, allFacilityLayer, allFacilities = [], mapConfig = {}, boundaryData = null, boundaryLayer = null, boundaryMaskLayer = null, viewportTimer, analysisRequestId = 0, routeRequestId = 0;
    let selected = null;

    const esc = value => String(value ?? "").replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/\"/g, "&quot;");
    const point = item => [Number(item.lat), Number(item.longit)];
    const googleDirectionsUrl = item => `https://www.google.com/maps/dir/?api=1&destination=${encodeURIComponent(`${Number(item.lat)},${Number(item.longit)}`)}&travelmode=driving`;
    const googleRouteUrl = (origin, destination) => `https://www.google.com/maps/dir/?api=1&origin=${encodeURIComponent(`${origin[0]},${origin[1]}`)}&destination=${encodeURIComponent(`${destination[0]},${destination[1]}`)}&travelmode=driving`;
    const validPoint = value => Array.isArray(value) && value.every(Number.isFinite);
    const radians = degrees => degrees * Math.PI / 180;
    const metresBetween = (a, b) => {
        const earth = 6371008.8, dLat = radians(b[0] - a[0]), dLng = radians(b[1] - a[1]);
        const h = Math.sin(dLat / 2) ** 2 + Math.cos(radians(a[0])) * Math.cos(radians(b[0])) * Math.sin(dLng / 2) ** 2;
        return 2 * earth * Math.asin(Math.min(1, Math.sqrt(h)));
    };
    const formatRouteDistance = metres => metres < 1000 ? `${Math.round(metres)} m` : `${(metres / 1000).toFixed(2)} km`;
    const formatRouteDuration = seconds => seconds < 60 ? "<1 min" : `${Math.round(seconds / 60)} min`;
    // Local equirectangular projection is accurate enough for the 10 km search area.
    function closestOnSegment(p, a, b) {
        const scaleX = 111320 * Math.cos(radians(p[0])), scaleY = 110540;
        const ax = (a[1] - p[1]) * scaleX, ay = (a[0] - p[0]) * scaleY;
        const bx = (b[1] - p[1]) * scaleX, by = (b[0] - p[0]) * scaleY;
        const dx = bx - ax, dy = by - ay, length = dx * dx + dy * dy;
        const t = length ? Math.max(0, Math.min(1, -(ax * dx + ay * dy) / length)) : 0;
        return [a[0] + (b[0] - a[0]) * t, a[1] + (b[1] - a[1]) * t];
    }
    function nearestRoad(facility, features) {
        let best = null;
        features.forEach(feature => {
            const coordinates = feature.geometry?.coordinates || [];
            for (let index = 1; index < coordinates.length; index++) {
                const a = [Number(coordinates[index - 1][1]), Number(coordinates[index - 1][0])];
                const b = [Number(coordinates[index][1]), Number(coordinates[index][0])];
                if (!validPoint(a) || !validPoint(b)) continue;
                const nearest = closestOnSegment(facility, a, b), distance = metresBetween(facility, nearest);
                if (!best || distance < best.distance) best = { distance, nearest, feature };
            }
        });
        return best;
    }
    function nearestRoadCandidates(facility, features) {
        const candidates = [];
        features.forEach(feature => {
            const coordinates = feature.geometry?.coordinates || [];
            for (let index = 1; index < coordinates.length; index++) {
                const a = [Number(coordinates[index - 1][1]), Number(coordinates[index - 1][0])];
                const b = [Number(coordinates[index][1]), Number(coordinates[index][0])];
                if (!validPoint(a) || !validPoint(b)) continue;
                const nearest = closestOnSegment(facility, a, b);
                candidates.push({ distance:metresBetween(facility, nearest), coordinates:nearest, feature });
            }
        });
        candidates.sort((left, right) => left.distance - right.distance);
        const unique = [];
        candidates.forEach(candidate => {
            if (unique.length < 8 && !unique.some(item => metresBetween(item.coordinates, candidate.coordinates) < 40)) unique.push(candidate);
        });
        return unique;
    }
    function initMap(center) {
        if (!window.L) throw new Error("Map library could not be loaded.");
        if (map) map.remove();
        map = L.map("highwayMap", { maxZoom:Number(mapConfig.max_zoom) || 18 }).setView(center, 12);
        // Use the same shared base-map definition used by the Certification
        // facility map, rather than a module-specific tile style.
        L.tileLayer(mapConfig.tile_url || "https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
            attribution:mapConfig.attribution || "&copy; OpenStreetMap contributors",
            maxZoom:Number(mapConfig.max_zoom) || 18,
            noWrap:true
        }).addTo(map);
        L.control.scale({ imperial: false, position: "bottomleft" }).addTo(map);
        map.on("moveend zoomend", scheduleVisibleClassification);
        renderBoundary();
    }
    async function renderBoundary() {
        if (!map || !mapConfig.boundary_url) return;
        try {
            if (!boundaryData) {
                const response = await fetch(mapConfig.boundary_url, { cache:"no-store" });
                const payload = await response.json();
                boundaryData = payload?.status === "success" && payload.data ? payload.data : payload;
            }
            if (!map || boundaryData?.type !== "FeatureCollection") return;
            if (boundaryLayer) map.removeLayer(boundaryLayer);
            if (boundaryMaskLayer) map.removeLayer(boundaryMaskLayer);
            const holes = [];
            (boundaryData.features || []).forEach(feature => {
                const geometry = feature?.geometry;
                const addRing = ring => {
                    const points = (ring || []).map(coordinate => [Number(coordinate?.[1]), Number(coordinate?.[0])]).filter(validPoint);
                    if (points.length >= 4) holes.push(points);
                };
                if (geometry?.type === "Polygon") addRing(geometry.coordinates?.[0]);
                if (geometry?.type === "MultiPolygon") (geometry.coordinates || []).forEach(polygon => addRing(polygon?.[0]));
            });
            boundaryMaskLayer = L.polygon([[[-90, -360], [-90, 360], [90, 360], [90, -360]]].concat(holes), { stroke:false, fillColor:"#f8fafc", fillOpacity:.68, interactive:false }).addTo(map);
            boundaryLayer = L.geoJSON(boundaryData, { style:{ color:"#334155", weight:1.5, fillColor:"#dbeafe", fillOpacity:.06, interactive:false } }).addTo(map);
            boundaryMaskLayer.bringToBack(); boundaryLayer.bringToBack();
            if (!selected && boundaryLayer.getBounds().isValid()) map.fitBounds(boundaryLayer.getBounds(), { padding:[18, 18], maxZoom:9 });
        } catch (error) { console.warn("[Highway proximity] Boundary skipped", error); }
    }
    function selectFacility(facilityId) {
        const select = document.getElementById("highwayFacility");
        select.value = String(facilityId);
        analyse();
    }
    function allFacilityColor(distance) {
        if (!Number.isFinite(distance)) return "#64748b";
        if (distance <= 1000) return "#16a34a";
        if (distance <= 2000) return "#f59e0b";
        if (distance <= 3000) return "#dc2626";
        return "#64748b";
    }
    function facilityIcon(color) {
        return L.divIcon({ className:"sq-highway-facility-icon", html:`<span style="--facility-colour:${esc(color)}"></span>`, iconSize:[14, 14], iconAnchor:[7, 7], popupAnchor:[0, -8] });
    }
    function facilityTooltip(facility, distance) {
        const proximity = Number.isFinite(distance) ? `<br><b>${band(distance)} of NH/SH (${formatRouteDistance(distance)})</b>` : "";
        return `<strong>${esc(facility.fac_name)}</strong><br>${esc(facility.district || "-")}<br>NIN: ${esc(facility.fac_nin || "-")}${proximity}`;
    }
    function renderAllFacilities() {
        if (!map) return;
        if (allFacilityLayer) map.removeLayer(allFacilityLayer);
        allFacilityLayer = typeof L.markerClusterGroup === "function"
            ? L.markerClusterGroup({
                maxClusterRadius:48, showCoverageOnHover:false, spiderfyOnMaxZoom:true,
                removeOutsideVisibleBounds:true, chunkedLoading:true, chunkInterval:80, chunkDelay:16,
                iconCreateFunction: cluster => L.divIcon({ html:`<div><span>${cluster.getChildCount()}</span></div>`, className:"sq-highway-map-cluster", iconSize:L.point(48, 48) })
            })
            : L.layerGroup();
        allFacilities.forEach(facility => {
            const coordinates = point(facility); if (!validPoint(coordinates)) return;
            const marker = L.marker(coordinates, { icon:facilityIcon("#64748b") });
            marker.bindTooltip(facilityTooltip(facility), { direction:"top", sticky:true, opacity:.96 });
            marker.bindPopup(`<strong>${esc(facility.fac_name)}</strong><br>${esc(facility.district || "-")}<br><div class="sq-highway-popup-actions"><button class="sq-btn sq-btn-primary" type="button" data-route-facility="${Number(facility.fac_id)}">Show highway route</button><a class="sq-btn sq-btn-muted" href="${esc(googleDirectionsUrl(facility))}" target="_blank" rel="noopener">Open in Google Maps</a></div>`);
            marker.on("click", () => selectFacility(facility.fac_id));
            marker.on("popupopen", event => {
                event.popup.getElement()?.querySelector("[data-route-facility]")?.addEventListener("click", () => selectFacility(facility.fac_id), { once:true });
            });
            marker.facility = facility; marker.addTo(allFacilityLayer);
        });
        allFacilityLayer.addTo(map);
    }
    function scheduleVisibleClassification() {
        window.clearTimeout(viewportTimer);
        viewportTimer = window.setTimeout(classifyVisibleFacilities, 250);
    }
    async function classifyVisibleFacilities() {
        if (!map || !allFacilityLayer || map.getZoom() < 10) return;
        const bounds = map.getBounds(), visible = allFacilities.filter(facility => bounds.contains(point(facility)));
        if (!visible.length) return;
        try {
            const response = await SQ.api.get("/state/v1/highway-proximity.php", { south:bounds.getSouth(), west:bounds.getWest(), north:bounds.getNorth(), east:bounds.getEast() }, { loader:false, showError:false, timeout:60000 });
            const features = response.data?.highways?.features || [];
            allFacilityLayer.eachLayer(marker => {
                if (!bounds.contains(marker.getLatLng())) return;
                const result = nearestRoad(point(marker.facility), features), distance = result?.distance;
                marker.setIcon(facilityIcon(allFacilityColor(distance)));
                marker.setTooltipContent(facilityTooltip(marker.facility, distance));
            });
        } catch (error) { /* Keep the neutral all-facility view if a public OSM service is busy. */ }
    }
    function band(distance) {
        if (distance <= 1000) return "Within 1 km";
        if (distance <= 2000) return "Within 2 km";
        if (distance <= 3000) return "Within 3 km";
        return "More than 3 km";
    }
    function clearMapData() {
        [facilityMarker, highwayLayer, nearestMarker, routeLayer, routeLabel].forEach(layer => { if (layer && map) map.removeLayer(layer); });
        (circles || []).forEach(layer => map && map.removeLayer(layer));
        facilityMarker = highwayLayer = nearestMarker = routeLayer = routeLabel = null; circles = [];
    }
    async function toggleFullscreenMap() {
        const target = document.querySelector(".sq-highway-map-card");
        if (!target) return;
        if (document.fullscreenElement) await document.exitFullscreen(); else await target.requestFullscreen();
        window.setTimeout(() => map?.invalidateSize(), 100);
    }
    function render(facility, features) {
        const center = point(facility); initMap(center); renderAllFacilities(); clearMapData();
        facilityMarker = L.circleMarker(center, { radius:12, color:"#fff", weight:3, fillColor:"#0f9d94", fillOpacity:1 }).addTo(map).bindPopup(`<strong>${esc(facility.fac_name)}</strong><br>${esc(facility.fac_nin || "")}<br><div class="sq-highway-popup-actions"><a class="sq-btn sq-btn-muted" href="${esc(googleDirectionsUrl(facility))}" target="_blank" rel="noopener">Open in Google Maps</a></div>`).openPopup();
        highwayLayer = L.geoJSON({ type:"FeatureCollection", features }, { style:feature => ({ color:feature?.properties?.type === "National Highway" ? "#16a34a" : "#e9a52d", weight:7, opacity:.95 }), onEachFeature:(feature, layer) => layer.bindPopup(`<strong>${esc(feature.properties.name || feature.properties.ref || "Highway")}</strong><br>${esc(feature.properties.type || "NH/SH")}`) }).addTo(map);
        const nearest = nearestRoad(center, features);
        if (!nearest) throw new Error("No mapped National or State Highway was found within 10 km of this facility.");
        nearestMarker = L.circleMarker(nearest.nearest, { radius:11, color:"#fff", weight:3, fillColor:"#2563eb", fillOpacity:1 }).addTo(map).bindPopup(`Highway access point<br><div class="sq-highway-popup-actions"><a class="sq-btn sq-btn-muted" href="${esc(googleRouteUrl(nearest.nearest, center))}" target="_blank" rel="noopener">NH/SH to facility in Google Maps</a></div>`);
        const road = nearest.feature.properties.name || nearest.feature.properties.ref || "Nearest highway";
        document.getElementById("highwaySummary").innerHTML = `<strong>${esc(facility.fac_name)}</strong> → ${esc(road)}. Loading route…`;
        document.getElementById("highwayDetails").innerHTML = `<strong>${esc(road)}</strong><div>${esc(nearest.feature.properties.type || "National / State Highway")}</div><div>Nearest highway access point identified.</div>`;
        selected = { facility, nearest, candidates:nearestRoadCandidates(center, features) }; document.getElementById("highwayRoute").disabled = false;
        const bounds = L.latLngBounds([center, nearest.nearest]); map.fitBounds(bounds.pad(.25), { maxZoom:14 });
    }
    async function analyse() {
        const requestId = ++analysisRequestId;
        // Any previous route belongs to an older facility selection.
        ++routeRequestId;
        const id = Number(document.getElementById("highwayFacility").value || 0);
        if (!id) {
            initMap(allFacilities.length ? point(allFacilities[0]) : [25.0961, 85.3131]);
            renderAllFacilities();
            const bounds = L.latLngBounds(allFacilities.map(point)); if (allFacilities.length > 1 && bounds.isValid()) map.fitBounds(bounds.pad(.06));
            document.getElementById("highwayRoute").disabled = true;
            document.getElementById("highwaySummary").textContent = "Select a facility to show its travel route to the nearest NH/SH.";
            return;
        }
        document.getElementById("highwayRoute").disabled = true;
        document.getElementById("highwaySummary").textContent = "Loading nearby NH/SH road geometry…";
        try {
            const response = await SQ.api.get("/state/v1/highway-proximity.php", { fac_id:id }, { loader:true, showError:false, timeout:60000 });
            if (requestId !== analysisRequestId) return;
            const data = response.data || {}, facility = data.facility || {}, features = data.highways?.features || [];
            if (!features.length) throw new Error("No NH/SH geometry was returned for this area.");
            render(facility, features);
            await showRoute();
        } catch (error) {
            if (requestId !== analysisRequestId) return;
            document.getElementById("highwaySummary").textContent = error.message || "Unable to load highway proximity.";
            document.getElementById("highwayDetails").textContent = "Try again shortly, or verify the facility GPS coordinates.";
        }
    }
    async function showRoute(origin = null, originLabel = "Highway") {
        if (!selected || !map) return;
        const requestId = ++routeRequestId;
        const start = point(selected.facility);
        document.getElementById("highwayRoute").disabled = true;
        if (routeLayer) map.removeLayer(routeLayer);
        if (routeLabel) map.removeLayer(routeLabel);
        routeLayer = routeLabel = null;
        document.getElementById("highwaySummary").innerHTML = `<strong>${esc(selected.facility.fac_name)}</strong> → highway. Finding the actual road route…`;
        try {
            // The origin can be the highway access point or a searched place;
            // every route finishes at the selected facility.
            const origins = origin
                ? [{ coordinates:origin, label:originLabel }]
                : (selected.candidates || []).map((candidate, index) => ({ coordinates:candidate.coordinates, label:index === 0 ? "Highway" : "Nearest routeable highway access" }));
            let routeEntries = [], activeOrigin = null, activeRouteData = {}, routeData = {}, routeError = "No drivable route is available to nearby highway access points.";
            for (const candidate of origins.slice(0, 4)) {
                const end = candidate.coordinates;
                const response = await SQ.api.get("/state/v1/highway-route.php", {
                    from_lat: end[0], from_lng: end[1], to_lat: start[0], to_lng: start[1]
                }, { loader:false, showError:false, timeout:70000 });
                if (requestId !== routeRequestId) return;
                routeData = response.data?.route_data || {};
                const candidateRoutes = routeData.routes || [];
                routeError = response.data?.route_error || routeError;
                if (candidateRoutes.length && !activeOrigin) { activeOrigin = candidate; activeRouteData = routeData; }
                candidateRoutes.forEach(route => {
                    const duplicate = routeEntries.some(entry => Math.abs(entry.route.distance - route.distance) < 25 && Math.abs(entry.route.duration - route.duration) < 60);
                    if (!duplicate && routeEntries.length < 3) routeEntries.push({ route, origin:candidate });
                });
                if (routeEntries.length >= 3) break;
            }
            if (requestId !== routeRequestId) return;
            if (!routeEntries.length || !activeOrigin) throw new Error(routeError);
            // OSRM reports how far each input coordinate was snapped to a
            // routable road.  A large facility snap means it has snapped to
            // the highway itself, so its short result is not a real access
            // route to the facility and must not be displayed as one.
            const facilitySnapMetres = Number(activeRouteData.waypoints?.[1]?.distance || 0);
            if (routeLayer) map.removeLayer(routeLayer);
            if (routeLabel) map.removeLayer(routeLabel);
            routeLayer = L.featureGroup().addTo(map);
            routeLabel = L.layerGroup().addTo(map);
            const snappedFacilityPoint = activeRouteData.waypoints?.[1]?.location;
            if (facilitySnapMetres > 30 && Array.isArray(snappedFacilityPoint)) {
                const snappedLatLng = [Number(snappedFacilityPoint[1]), Number(snappedFacilityPoint[0])];
                if (validPoint(snappedLatLng)) {
                    L.polyline([snappedLatLng, start], { color:"#64748b", weight:4, opacity:.9, dashArray:"4 8" }).addTo(routeLayer).bindTooltip(`GPS-to-road gap: ${Math.round(facilitySnapMetres)} m`, { sticky:true });
                    document.getElementById("highwayDetails").insertAdjacentHTML("beforeend", `<div><b>Facility access gap:</b> ${Math.round(facilitySnapMetres)} m from the nearest routable road. The grey dotted segment is an unverified GPS-to-road connection and is not included in the road-route distance.</div>`);
                }
            }
            const routeColors = ["#2563eb", "#7c3aed", "#0f766e"];
            const routeLines = [];
            const routeDetails = routeEntries.map(function (entry, index) {
                const route = entry.route;
                const routeHeading = origin ? `${originLabel} → Facility` : "Highway → Facility";
                const text = `${routeHeading} · ${formatRouteDistance(route.distance)} · ${formatRouteDuration(route.duration)}`;
                const line = L.geoJSON(route.geometry, { style:{ color:routeColors[index] || "#475569", weight:index === 0 ? 6 : 5, opacity:index === 0 ? .95 : .8, dashArray:index === 0 ? "12 10" : "7 9", lineCap:"butt" } }).addTo(routeLayer);
                line.bindTooltip(`${index === 0 ? "Recommended route" : "Alternative " + (index + 1)}: ${formatRouteDistance(route.distance)} · ${formatRouteDuration(route.duration)}`, { sticky:true, direction:"top" });
                routeLines.push(line);
                if (index === 0) L.marker(line.getBounds().getCenter(), { interactive:false, icon:L.divIcon({ className:"sq-route-distance-label", html:esc(text), iconSize:[260, 34], iconAnchor:[130, 17] }) }).addTo(routeLabel);
                return `<div class="sq-route-option"><i style="background:${routeColors[index] || "#475569"}"></i><b>${index === 0 ? "Recommended" : "Alternative " + (index + 1)}:</b> ${esc(text)}</div>`;
            });
            // Draw the recommended route above overlapping alternatives so it
            // remains clear, while alternate-only stretches stay visible.
            routeLines[0]?.eachLayer(layer => layer.bringToFront?.());
            if (!origin && nearestMarker) {
                // Use OSRM's snapped start location rather than the geometric
                // highway point, so the blue marker sits exactly where the
                // actual road route enters/leaves the highway.
                const snappedHighwayPoint = activeRouteData.waypoints?.[0]?.location;
                const routeStart = Array.isArray(snappedHighwayPoint)
                    ? [Number(snappedHighwayPoint[1]), Number(snappedHighwayPoint[0])]
                    : activeOrigin.coordinates;
                nearestMarker.setLatLng(validPoint(routeStart) ? routeStart : activeOrigin.coordinates).bindPopup("Nearest routeable highway access point");
            }
            document.getElementById("highwaySummary").innerHTML = `<strong>${esc(activeOrigin.label)}</strong> → <strong>${esc(selected.facility.fac_name)}</strong>: <strong>${routeEntries.length}</strong> available road route${routeEntries.length === 1 ? "" : "s"}.`;
            document.getElementById("highwayDetails").insertAdjacentHTML("beforeend", `<div><b>Actual road routes</b>${routeDetails.join("")}</div>`);
            map.fitBounds(routeLayer.getBounds().pad(.15));
        } catch (error) {
            if (requestId !== routeRequestId) return;
            const reason = error.message || "The routing service did not return a drivable path.";
            document.getElementById("highwaySummary").innerHTML = `<strong>${esc(selected.facility.fac_name)}</strong>: actual road route is currently unavailable.`;
            document.getElementById("highwayDetails").insertAdjacentHTML("beforeend", `<div><b>Road route:</b> unavailable — no straight-line distance is displayed.</div><div class="sq-help-text"><b>Route provider:</b> ${esc(reason)}</div>`);
            SQ.notification?.error(reason);
        }
        finally { if (requestId === routeRequestId) document.getElementById("highwayRoute").disabled = false; }
    }
    function routeFromCurrentLocation() {
        if (!selected) { SQ.notification?.error("Select a facility first."); return; }
        if (!navigator.geolocation) { SQ.notification?.error("This browser does not support current location."); return; }
        const button = document.getElementById("highwayCurrentRoute");
        button.disabled = true;
        navigator.geolocation.getCurrentPosition(function (position) {
            const origin = [Number(position.coords.latitude), Number(position.coords.longitude)];
            if (!validPoint(origin)) { SQ.notification?.error("Current location is invalid."); button.disabled = false; return; }
            L.circleMarker(origin, { radius:10, color:"#fff", weight:3, fillColor:"#7c3aed", fillOpacity:1 }).addTo(map).bindPopup("Your current location");
            showRoute(origin, "Current location").finally(() => { button.disabled = false; });
        }, function (error) {
            button.disabled = false;
            SQ.notification?.error(error.code === error.PERMISSION_DENIED ? "Allow location access to route from your current location." : "Unable to determine your current location.");
        }, { enableHighAccuracy:true, timeout:15000, maximumAge:60000 });
    }
    function moveToolbarIntoPageHeader() {
        const title = document.getElementById("sq-page-title");
        const toolbar = document.querySelector(".sq-highway-page > .sq-highway-toolbar");
        if (!title || !toolbar || toolbar.classList.contains("sq-highway-header-toolbar")) return;
        const row = document.createElement("div");
        row.className = "sq-highway-page-title-row";
        title.parentNode.insertBefore(row, title);
        row.appendChild(title);
        toolbar.classList.add("sq-highway-header-toolbar");
        row.appendChild(toolbar);
    }
    async function downloadFacilityExport() {
        const button = document.getElementById("highwayExport");
        const originalHtml = button.innerHTML;
        try {
            button.disabled = true;
            button.innerHTML = '<i class="bi bi-hourglass-split"></i> Preparing…';
            const response = await fetch("/api/state/v1/highway-proximity-export.php", { credentials:"same-origin", cache:"no-store" });
            if (!response.ok) {
                const error = await response.text();
                throw new Error(error || "The facility export could not be created.");
            }
            const file = await response.blob();
            const contentDisposition = response.headers.get("content-disposition") || "";
            const filename = contentDisposition.match(/filename=\"?([^\";]+)\"?/i)?.[1] || "facility_highway_proximity.csv";
            const link = document.createElement("a");
            link.href = URL.createObjectURL(file); link.download = filename; link.style.display = "none";
            document.body.appendChild(link); link.click(); link.remove();
            window.setTimeout(() => URL.revokeObjectURL(link.href), 1000);
        } catch (error) { SQ.notification?.error(error.message || "Unable to download the facility export."); }
        finally { button.disabled = false; button.innerHTML = originalHtml; }
    }
    async function init() {
        moveToolbarIntoPageHeader();
        const select = document.getElementById("highwayFacility");
        try {
            const response = await SQ.api.get("/state/v1/map.php", { _:Date.now() }, { loader:true, showError:false, timeout:60000 });
            const points = (response.data?.map_points || []).filter(item => validPoint(point(item)));
            mapConfig = response.data?.map_config || {};
            allFacilities = points;
            select.innerHTML = `<option value="">Select a facility</option>${points.sort((a,b) => String(a.fac_name).localeCompare(String(b.fac_name))).map(item => `<option value="${Number(item.fac_id)}">${esc(item.fac_name)}${item.district ? " — " + esc(item.district) : ""}</option>`).join("")}`;
            initMap(points.length ? point(points[0]) : [25.0961, 85.3131]);
            renderAllFacilities();
            const bounds = L.latLngBounds(points.map(point)); if (points.length > 1 && bounds.isValid()) map.fitBounds(bounds.pad(.06));
        } catch (error) { select.innerHTML = "<option value=\"\">Unable to load facilities</option>"; SQ.notification?.error(error.message || "Unable to load facilities."); }
        select.addEventListener("change", analyse); document.getElementById("highwayRefresh").addEventListener("click", analyse); document.getElementById("highwayRoute").addEventListener("click", () => showRoute()); document.getElementById("highwayCurrentRoute").addEventListener("click", routeFromCurrentLocation); document.getElementById("highwayExport").addEventListener("click", downloadFacilityExport);
        document.getElementById("highwayFullscreen").addEventListener("click", toggleFullscreenMap);
        document.addEventListener("fullscreenchange", function () { window.setTimeout(() => map?.invalidateSize(), 100); });
    }
    SQ.stateHighwayProximity = { init };
})(window, document);
