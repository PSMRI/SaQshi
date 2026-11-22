<?php
/*! SaQshi Open Source | Same-origin place-name geocoder | 2026-11-19 */
require_once __DIR__ . '/_bootstrap.php';
Security::requireMethod('GET');
set_error_handler(static function (int $severity, string $message, string $file, int $line): void { throw new ErrorException($message, 0, $severity, $file, $line); });

try {
    $query = trim((string)($_GET['q'] ?? ''));
    if (mb_strlen($query) < 3) Response::validation(['q' => 'Enter at least three characters for a place name.']);
    $url = 'https://nominatim.openstreetmap.org/search?format=jsonv2&limit=1&countrycodes=in&q=' . rawurlencode($query);
    if (function_exists('curl_init')) {
        $curl = curl_init($url);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 25, CURLOPT_HTTPHEADER => ['Accept: application/json'], CURLOPT_USERAGENT => 'SaQshi-Place-Route/1.0']);
        $body = curl_exec($curl); $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE); $error = curl_error($curl);
    } else {
        $context = stream_context_create(['http' => ['timeout' => 25, 'header' => "Accept: application/json\r\nUser-Agent: SaQshi-Place-Route/1.0\r\n"]]);
        $body = @file_get_contents($url, false, $context); $status = $body === false ? 0 : 200; $error = $body === false ? 'HTTP stream request failed' : '';
    }
    if ($body === false || $status < 200 || $status >= 300) throw new RuntimeException('Place search service is unavailable' . ($error ? ': ' . $error : '.'));
    $rows = json_decode($body, true);
    $place = is_array($rows) ? ($rows[0] ?? null) : null;
    if (!$place || !isset($place['lat'], $place['lon'])) Response::notFound('No matching place was found in India.');
    Response::success('Place found', ['place' => ['label' => (string)($place['display_name'] ?? $query), 'lat' => (float)$place['lat'], 'lng' => (float)$place['lon']]]);
} catch (Throwable $e) { Response::success('Place search unavailable', ['place' => null, 'place_error' => $e->getMessage()]); }
