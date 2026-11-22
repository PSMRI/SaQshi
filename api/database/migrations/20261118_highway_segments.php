<?php
/*! SaQshi Open Source | Local OSM highway geometry | 2026-11-18 */
require_once __DIR__ . '/../../assets/conn/db.php';

$sql = "CREATE TABLE IF NOT EXISTS highway_segments (
    highway_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    osm_way_id BIGINT UNSIGNED NOT NULL,
    road_name VARCHAR(255) NOT NULL DEFAULT '',
    road_ref VARCHAR(100) NOT NULL DEFAULT '',
    road_type ENUM('NH','SH') NOT NULL,
    geometry_json LONGTEXT NOT NULL,
    min_lat DECIMAL(10,7) NOT NULL,
    max_lat DECIMAL(10,7) NOT NULL,
    min_lng DECIMAL(10,7) NOT NULL,
    max_lng DECIMAL(10,7) NOT NULL,
    source VARCHAR(100) NOT NULL DEFAULT 'OpenStreetMap',
    imported_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (highway_id),
    UNIQUE KEY uq_highway_osm_way (osm_way_id),
    KEY idx_highway_bounds (min_lat, max_lat, min_lng, max_lng),
    KEY idx_highway_type (road_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

if (!$con->query($sql)) throw new RuntimeException('Unable to create highway_segments: ' . $con->error);
echo "highway_segments is ready\n";
