<?php
/*! SaQshi Open Source | Highway proximity facility export | 2026-11-20 */
require_once __DIR__ . '/_bootstrap.php';
Security::requireMethod('GET');

function hpRadians(float $degrees): float { return $degrees * M_PI / 180; }
function hpDistance(array $a, array $b): float {
    $earth = 6371008.8; $dLat = hpRadians($b[0] - $a[0]); $dLng = hpRadians($b[1] - $a[1]);
    $h = sin($dLat / 2) ** 2 + cos(hpRadians($a[0])) * cos(hpRadians($b[0])) * sin($dLng / 2) ** 2;
    return 2 * $earth * asin(min(1, sqrt($h)));
}
function hpClosest(array $point, array $a, array $b): array {
    $scaleX = 111320 * cos(hpRadians($point[0])); $scaleY = 110540;
    $ax = ($a[1] - $point[1]) * $scaleX; $ay = ($a[0] - $point[0]) * $scaleY;
    $bx = ($b[1] - $point[1]) * $scaleX; $by = ($b[0] - $point[0]) * $scaleY;
    $dx = $bx - $ax; $dy = $by - $ay; $length = $dx * $dx + $dy * $dy;
    $t = $length > 0 ? max(0, min(1, -($ax * $dx + $ay * $dy) / $length)) : 0;
    return [$a[0] + ($b[0] - $a[0]) * $t, $a[1] + ($b[1] - $a[1]) * $t];
}
function hpNearest(array $facility, array $segments, array $grid, float $cellSize): ?array {
    $row = (int)floor(($facility[0] + 90) / $cellSize); $column = (int)floor(($facility[1] + 180) / $cellSize); $ids = [];
    // Begin with a very small local window; only remote facilities expand
    // their search. This avoids evaluating most of Bihar's 7k segments for
    // every export row.
    for ($radius = 1; $radius <= 20 && !$ids; $radius++) for ($y = $row - $radius; $y <= $row + $radius; $y++) for ($x = $column - $radius; $x <= $column + $radius; $x++) foreach ($grid[$y . ':' . $x] ?? [] as $id) $ids[$id] = true;
    if (!$ids) $ids = array_fill_keys(array_keys($segments), true);
    $best = null;
    foreach (array_keys($ids) as $id) {
        $segment = $segments[$id]; $coordinates = $segment['coordinates'];
        for ($i = 1, $count = count($coordinates); $i < $count; $i++) {
            $a = [(float)$coordinates[$i - 1][1], (float)$coordinates[$i - 1][0]]; $b = [(float)$coordinates[$i][1], (float)$coordinates[$i][0]];
            $access = hpClosest($facility, $a, $b); $distance = hpDistance($facility, $access);
            if ($best === null || $distance < $best['distance']) $best = $segment + ['distance' => $distance, 'access' => $access];
        }
    }
    return $best;
}

try {
    $roads = $con->query('SELECT road_name, road_ref, road_type, geometry_json, min_lat, max_lat, min_lng, max_lng FROM highway_segments');
    if (!$roads) throw new RuntimeException('Local highway data is not installed. Run the highway importer first.');
    $segments = []; $grid = []; $cellSize = 0.05;
    while ($road = $roads->fetch_assoc()) {
        $coordinates = json_decode((string)$road['geometry_json'], true); if (!is_array($coordinates) || count($coordinates) < 2) continue;
        $id = count($segments);
        $segments[$id] = ['name' => (string)($road['road_name'] ?: $road['road_ref'] ?: 'Highway'), 'ref' => (string)$road['road_ref'], 'type' => $road['road_type'] === 'NH' ? 'National Highway' : 'State Highway', 'coordinates' => $coordinates];
        // Index real OSM vertices, not the complete segment bounding box.
        // A diagonal highway's box can span many unrelated facilities and
        // was the primary cause of slow all-facility exports.
        $segmentCells = [];
        foreach ($coordinates as $coordinate) {
            $key = (int)floor(((float)$coordinate[1] + 90) / $cellSize) . ':' . (int)floor(((float)$coordinate[0] + 180) / $cellSize);
            if (!isset($segmentCells[$key])) { $grid[$key][] = $id; $segmentCells[$key] = true; }
        }
    }
    if (!$segments) throw new RuntimeException('No local NH/SH segments are available.');
    $facilityTypeMap = [];
    $facilityTypePath = dirname(__DIR__, 2) . '/config/masters/facility_types.json';
    $facilityTypeRows = is_file($facilityTypePath) ? json_decode((string)file_get_contents($facilityTypePath), true) : [];
    foreach (is_array($facilityTypeRows) ? $facilityTypeRows : [] as $typeRow) {
        $typeId = (int)($typeRow['fac_type_id'] ?? 0);
        $typeLabel = trim((string)($typeRow['fac'] ?? $typeRow['facilities_type'] ?? ''));
        if ($typeId > 0 && $typeLabel !== '') $facilityTypeMap[$typeId] = $typeLabel;
    }
    $facilities = $con->query('SELECT f.fac_id, f.fac_name, f.NIN_no, f.Dist_Name, f.Block_Name, f.Health_facilty_type AS facility_type_id, f.lat, f.longit FROM facilities f ORDER BY f.Dist_Name, f.Block_Name, f.fac_name');
    if (!$facilities) throw new RuntimeException('Facility data could not be read.');
    header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="facility_highway_proximity_' . date('Y-m-d') . '.csv"'); header('Cache-Control: no-store');
    $out = fopen('php://output', 'w'); fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['District', 'Block', 'Facility name', 'NIN', 'Facility type', 'Facility ID', 'Latitude', 'Longitude', 'GPS status', 'Nearest highway', 'Highway reference', 'Highway type', 'Nearest highway latitude', 'Nearest highway longitude', 'Distance to nearest NH/SH (km)', 'Google Maps route'], ',', '"', '');
    while ($facility = $facilities->fetch_assoc()) {
        $hasGps = is_numeric($facility['lat']) && is_numeric($facility['longit']) && (float)$facility['lat'] >= -90 && (float)$facility['lat'] <= 90 && (float)$facility['longit'] >= -180 && (float)$facility['longit'] <= 180 && ((float)$facility['lat'] != 0.0 || (float)$facility['longit'] != 0.0);
        $lat = $hasGps ? (float)$facility['lat'] : ''; $lng = $hasGps ? (float)$facility['longit'] : ''; $nearest = $hasGps ? hpNearest([$lat, $lng], $segments, $grid, $cellSize) : null;
        $accessLat = $nearest ? round($nearest['access'][0], 7) : ''; $accessLng = $nearest ? round($nearest['access'][1], 7) : '';
        $maps = $nearest ? 'https://www.google.com/maps/dir/?api=1&origin=' . rawurlencode($accessLat . ',' . $accessLng) . '&destination=' . rawurlencode($lat . ',' . $lng) . '&travelmode=driving' : '';
        $mapsLink = $maps === '' ? '' : '=HYPERLINK("' . str_replace('"', '""', $maps) . '","Open route")';
        $facilityType = $facilityTypeMap[(int)($facility['facility_type_id'] ?? 0)] ?? 'Unspecified';
        fputcsv($out, [(string)$facility['Dist_Name'], (string)$facility['Block_Name'], (string)$facility['fac_name'], (string)$facility['NIN_no'], $facilityType, (int)$facility['fac_id'], $lat, $lng, $hasGps ? 'Valid' : 'Missing or invalid GPS', $nearest['name'] ?? '', $nearest['ref'] ?? '', $nearest['type'] ?? '', $accessLat, $accessLng, $nearest ? number_format($nearest['distance'] / 1000, 3, '.', '') : '', $mapsLink], ',', '"', '');
    }
    fclose($out);
} catch (Throwable $e) { Response::serverError($e->getMessage()); }
