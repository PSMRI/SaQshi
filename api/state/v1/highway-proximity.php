<?php
/*! SaQshi Open Source | Highway proximity geometry API | 2026-11-18 */
require_once __DIR__ . '/_bootstrap.php';
Security::requireMethod('GET');

function highwayProximityFetch(string $query): string {
    $lastError = '';
    // Public Overpass instances occasionally throttle a request.  Try a
    // second compatible endpoint before reporting an unavailable service.
    foreach (['https://overpass-api.de/api/interpreter', 'https://overpass.kumi.systems/api/interpreter'] as $endpoint) {
        if (function_exists('curl_init')) {
            $curl = curl_init($endpoint);
            curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => 'data=' . rawurlencode($query), CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'], CURLOPT_CONNECTTIMEOUT => 12, CURLOPT_TIMEOUT => 45, CURLOPT_USERAGENT => 'SaQshi-Highway-Proximity/1.0']);
            $body = curl_exec($curl); $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE); $error = curl_error($curl); curl_close($curl);
        } else {
            // Some local PHP installations do not enable ext-curl.  Native
            // streams keep this read-only OSM request working in that setup.
            $context = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/x-www-form-urlencoded\r\nUser-Agent: SaQshi-Highway-Proximity/1.0\r\n", 'content' => 'data=' . rawurlencode($query), 'timeout' => 45, 'ignore_errors' => true]]);
            $body = @file_get_contents($endpoint, false, $context);
            $headers = $http_response_header ?? [];
            preg_match('/\\s(\\d{3})\\s/', (string)($headers[0] ?? ''), $match);
            $status = (int)($match[1] ?? 0); $error = $body === false ? 'HTTP stream request failed' : '';
        }
        if ($body !== false && $status >= 200 && $status < 300) return $body;
        $lastError = $error ?: ('HTTP ' . $status);
    }
    throw new RuntimeException('OpenStreetMap road data is temporarily unavailable' . ($lastError ? ': ' . $lastError : '.'));
}

try {
    $facilityId = (int)($_GET['fac_id'] ?? 0); $facility = null;
    if ($facilityId > 0) {
        // Do not build the entire state map merely to locate one facility.
        // That was slow enough for browsers to cancel the pending request.
        $facilityStmt = $con->prepare('SELECT fac_id, fac_name, NIN_no AS fac_nin, lat, longit FROM facilities WHERE fac_id = ? LIMIT 1');
        if (!$facilityStmt) throw new RuntimeException('Facility lookup could not be prepared.');
        $facilityStmt->bind_param('i', $facilityId);
        $facilityStmt->execute();
        $facilityResult = $facilityStmt->get_result();
        $facility = $facilityResult ? $facilityResult->fetch_assoc() : null;
        if (!$facility) Response::notFound('Facility was not found in your monitoring scope.');
        $lat = (float)($facility['lat'] ?? 0); $lng = (float)($facility['longit'] ?? 0);
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || ($lat == 0.0 && $lng == 0.0)) Response::validation(['coordinates' => 'This facility does not have valid GPS coordinates.']);
        $south = $lat - 0.10; $north = $lat + 0.10; $west = $lng - 0.11; $east = $lng + 0.11;
    } else {
        $south = (float)($_GET['south'] ?? 0); $west = (float)($_GET['west'] ?? 0); $north = (float)($_GET['north'] ?? 0); $east = (float)($_GET['east'] ?? 0);
        if ($south < -90 || $north > 90 || $west < -180 || $east > 180 || $north <= $south || $east <= $west || ($north - $south) > 0.6 || ($east - $west) > 0.6) Response::validation(['bounds' => 'Zoom in before loading highway proximity for this map area.']);
    }
    // Runtime map requests use the locally imported OSM road snapshot. This
    // intentionally avoids a live Overpass request for every facility click.
    $stmt = $con->prepare('SELECT osm_way_id, road_name, road_ref, road_type, geometry_json FROM highway_segments WHERE max_lat >= ? AND min_lat <= ? AND max_lng >= ? AND min_lng <= ?');
    if (!$stmt) throw new RuntimeException('Local highway data is not installed. Run the highway migration and OSM importer first.');
    $stmt->bind_param('dddd', $south, $north, $west, $east);
    $stmt->execute(); $result = $stmt->get_result();
    $features = [];
    while ($way = $result->fetch_assoc()) {
        $coordinates = json_decode((string)$way['geometry_json'], true);
        if (count($coordinates) < 2) continue;
        $type = $way['road_type'] === 'NH' ? 'National Highway' : 'State Highway';
        $features[] = ['type' => 'Feature', 'properties' => ['osm_id' => (int)$way['osm_way_id'], 'name' => (string)($way['road_name'] ?: $way['road_ref'] ?: 'Highway'), 'ref' => (string)$way['road_ref'], 'type' => $type], 'geometry' => ['type' => 'LineString', 'coordinates' => $coordinates]];
    }
    Response::success('Nearby local highway geometry loaded', ['facility' => $facility ? ['fac_id' => (int)$facility['fac_id'], 'fac_name' => (string)($facility['fac_name'] ?? 'Facility'), 'fac_nin' => (string)($facility['fac_nin'] ?? ''), 'lat' => (float)$facility['lat'], 'longit' => (float)$facility['longit']] : null, 'highways' => ['type' => 'FeatureCollection', 'features' => $features], 'source' => 'OpenStreetMap local import']);
} catch (Throwable $e) { Response::serverError($e->getMessage()); }
