<?php
/*! SaQshi Open Source | Same-origin OSRM route proxy | 2026-11-18 */
require_once __DIR__ . '/_bootstrap.php';
Security::requireMethod('GET');

// ErrorHandler normally converts every PHP warning straight into a generic
// 500 response.  Route-provider warnings need to reach the handler below so
// the UI can show the useful SSL/connectivity reason instead.
set_error_handler(static function (int $severity, string $message, string $file, int $line): void {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

function highwayRouteFetch(string $url): array {
    $lastError = '';
    foreach (['https://router.project-osrm.org', 'https://routing.openstreetmap.de/routed-car'] as $host) {
        $target = $host . $url;
        if (function_exists('curl_init')) {
            $curl = curl_init($target);
            curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30, CURLOPT_USERAGENT => 'SaQshi-Highway-Route/1.0']);
            // curl_close() is deprecated in PHP 8.5; the handle is released
            // automatically when it goes out of scope.
            $body = curl_exec($curl); $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE); $error = curl_error($curl);
        } else {
            $context = stream_context_create(['http' => ['timeout' => 30, 'ignore_errors' => true, 'header' => "User-Agent: SaQshi-Highway-Route/1.0\r\n"]]);
            $body = @file_get_contents($target, false, $context); $headers = $http_response_header ?? [];
            preg_match('/\\s(\\d{3})\\s/', (string)($headers[0] ?? ''), $match);
            $status = (int)($match[1] ?? 0); $error = $body === false ? 'HTTP stream request failed' : '';
        }
        if ($body !== false && $status >= 200 && $status < 300) {
            $data = json_decode($body, true);
            if (is_array($data['routes'] ?? null) && isset($data['routes'][0])) {
                return ['routes' => $data['routes'], 'waypoints' => $data['waypoints'] ?? []];
            }
        }
        $lastError = $error ?: ('HTTP ' . $status);
    }
    throw new RuntimeException('Road routing service is unavailable' . ($lastError ? ': ' . $lastError : '.'));
}

try {
    $fromLat = (float)($_GET['from_lat'] ?? 0); $fromLng = (float)($_GET['from_lng'] ?? 0);
    $toLat = (float)($_GET['to_lat'] ?? 0); $toLng = (float)($_GET['to_lng'] ?? 0);
    foreach ([[$fromLat, -90, 90], [$toLat, -90, 90], [$fromLng, -180, 180], [$toLng, -180, 180]] as [$value, $min, $max]) if ($value < $min || $value > $max) Response::validation(['coordinates' => 'Valid route coordinates are required.']);
    $path = '/route/v1/driving/' . rawurlencode((string)$fromLng) . ',' . rawurlencode((string)$fromLat) . ';' . rawurlencode((string)$toLng) . ',' . rawurlencode((string)$toLat) . '?overview=full&geometries=geojson&alternatives=true';
    Response::success('Road routes loaded', ['route_data' => highwayRouteFetch($path)]);
} catch (Throwable $e) {
    // A public route-provider outage must not become an opaque browser-level
    // “Something went wrong” error.  Return a normal payload so the map can
    // explain why an actual road distance is unavailable.
    Response::success('Road route unavailable', ['route_data' => ['routes' => [], 'waypoints' => []], 'route_error' => $e->getMessage()]);
}
