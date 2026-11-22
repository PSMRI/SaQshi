# Bihar NH/SH master data

Place the imported OpenStreetMap road extract here as:

`bihar-nh-sh.geojson`

It must be a GeoJSON `FeatureCollection` of NH/SH `LineString` features. Each
feature needs an OSM way ID (`osm_id` or `@id`) plus a `ref` or `name` such as
`NH 27` or `SH 73`.

Then import it into the application database:

```bat
mysql -u YOUR_USER -p YOUR_DATABASE < api\database\migrations\20261118_highway_segments.sql
php tools\import_osm_highways.php
```
