<?php
header('Content-Type: application/json');
header('Cache-Control: no-store, max-age=0');

$lat = isset($_GET['lat']) ? floatval($_GET['lat']) : 0.0;
$lng = isset($_GET['lng']) ? floatval($_GET['lng']) : 0.0;

if ($lat === 0.0 && $lng === 0.0) {
    echo json_encode(['found' => false]);
    exit;
}

function fetchLinz($lat, $lng, $distanceMeters = 0) {
    $base = "https://services.arcgis.com/xdsHIIxuCWByZiCB/arcgis/rest/services/LINZ_NZ_Building_Outlines/FeatureServer/0/query";
    $params = [
        'geometry' => "{$lng},{$lat}",
        'geometryType' => 'esriGeometryPoint',
        'inSR' => '4326',
        'spatialRel' => 'esriSpatialRelIntersects',
        'outFields' => 'building_id,name,use_,suburb_locality,town_city,Shape__Area,Shape__Length',
        'outSR' => '4326',
        'f' => 'geojson',
    ];
    if ($distanceMeters > 0) {
        $params['distance'] = (string)$distanceMeters;
        $params['units'] = 'esriSRUnit_Meter';
    }
    $url = $base . '?' . http_build_query($params);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_USERAGENT => 'KindTechDrone/2.0 (+https://drone.kindtech.nz)',
    ]);
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($code !== 200 || !$res) {
        return [];
    }
    $json = json_decode($res, true);
    return isset($json['features']) && is_array($json['features']) ? $json['features'] : [];
}

function extractOuterRing($geometry) {
    if (!isset($geometry['type']) || !isset($geometry['coordinates'])) {
        return [];
    }
    if ($geometry['type'] === 'Polygon') {
        return $geometry['coordinates'][0] ?? [];
    }
    if ($geometry['type'] === 'MultiPolygon') {
        $largest = [];
        foreach ($geometry['coordinates'] as $poly) {
            $ring = $poly[0] ?? [];
            if (count($ring) > count($largest)) {
                $largest = $ring;
            }
        }
        return $largest;
    }
    return [];
}

function ringCentroid($ring) {
    $n = count($ring);
    if ($n === 0) return [0.0, 0.0];
    $sLat = 0.0;
    $sLng = 0.0;
    foreach ($ring as $pt) {
        $sLng += $pt[0];
        $sLat += $pt[1];
    }
    return [$sLat / $n, $sLng / $n];
}

function haversineM($lat1, $lon1, $lat2, $lon2) {
    $R = 6371000.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
    return 2.0 * $R * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));
}

function computeMetrics($ring) {
    $n = count($ring);
    if ($n < 3) return [0, 0, 0, 0];

    $sLat = 0.0;
    $sLng = 0.0;
    foreach ($ring as $pt) {
        $sLng += $pt[0];
        $sLat += $pt[1];
    }
    $lat0 = $sLat / $n;
    $lng0 = $sLng / $n;
    $rad = deg2rad($lat0);
    $mLat = 111132.92 - 559.82 * cos(2.0 * $rad);
    $mLng = 111412.84 * cos($rad);

    $pts = [];
    foreach ($ring as $pt) {
        $pts[] = [($pt[0] - $lng0) * $mLng, ($pt[1] - $lat0) * $mLat];
    }

    $area = 0.0;
    $perim = 0.0;
    $count = count($pts);
    for ($i = 0; $i < $count - 1; $i++) {
        $x1 = $pts[$i][0];
        $y1 = $pts[$i][1];
        $x2 = $pts[$i + 1][0];
        $y2 = $pts[$i + 1][1];
        $area += ($x1 * $y2 - $x2 * $y1);
        $perim += hypot($x2 - $x1, $y2 - $y1);
    }
    $area = abs($area) / 2.0;

    // Oriented minimum bounding box for accurate length x width on angled buildings
    $bestArea = 1e18;
    $bestLen = 0.0;
    $bestWid = 0.0;
    for ($i = 0; $i < $count - 1; $i++) {
        $dx = $pts[$i + 1][0] - $pts[$i][0];
        $dy = $pts[$i + 1][1] - $pts[$i][1];
        if (abs($dx) < 1e-6 && abs($dy) < 1e-6) continue;
        $ang = -atan2($dy, $dx);
        $ca = cos($ang);
        $sa = sin($ang);
        $minX = 1e18; $maxX = -1e18;
        $minY = 1e18; $maxY = -1e18;
        foreach ($pts as $p) {
            $rx = $p[0] * $ca - $p[1] * $sa;
            $ry = $p[0] * $sa + $p[1] * $ca;
            if ($rx < $minX) $minX = $rx;
            if ($rx > $maxX) $maxX = $rx;
            if ($ry < $minY) $minY = $ry;
            if ($ry > $maxY) $maxY = $ry;
        }
        $w = $maxX - $minX;
        $h = $maxY - $minY;
        if ($w * $h < $bestArea) {
            $bestArea = $w * $h;
            $bestLen = max($w, $h);
            $bestWid = min($w, $h);
        }
    }

    return [
        (int)round($area),
        (int)round($perim),
        (int)round($bestLen),
        (int)round($bestWid),
    ];
}

// Pass 1: exact point-in-building hit
$features = fetchLinz($lat, $lng, 0);
// Pass 2: small 18m search radius if user tapped just off the roof edge
if (count($features) === 0) {
    $features = fetchLinz($lat, $lng, 18);
}

if (count($features) === 0) {
    echo json_encode(['found' => false]);
    exit;
}

// Pick the best feature (closest centroid to tap point)
$bestFeature = $features[0];
$bestDist = 1e18;
foreach ($features as $f) {
    $ring = extractOuterRing($f['geometry'] ?? []);
    if (count($ring) < 3) continue;
    [$cLat, $cLng] = ringCentroid($ring);
    $d = haversineM($lat, $lng, $cLat, $cLng);
    if ($d < $bestDist) {
        $bestDist = $d;
        $bestFeature = $f;
    }
}

$geom = $bestFeature['geometry'] ?? [];
$props = $bestFeature['properties'] ?? [];
$outerRing = extractOuterRing($geom);

if (count($outerRing) < 3) {
    echo json_encode(['found' => false]);
    exit;
}

[$areaM2, $perimeterM, $lengthM, $widthM] = computeMetrics($outerRing);

// Convert GeoJSON [lng, lat] rings into Leaflet [lat, lng] rings
$leafletRings = [];
if (($geom['type'] ?? '') === 'Polygon') {
    foreach ($geom['coordinates'] as $ring) {
        $leafletRings[] = array_map(fn($pt) => [$pt[1], $pt[0]], $ring);
    }
} elseif (($geom['type'] ?? '') === 'MultiPolygon') {
    foreach ($geom['coordinates'] as $poly) {
        foreach ($poly as $ring) {
            $leafletRings[] = array_map(fn($pt) => [$pt[1], $pt[0]], $ring);
        }
    }
}

$use = trim((string)($props['use_'] ?? ''));
$name = trim((string)($props['name'] ?? ''));
$suburb = trim((string)($props['suburb_locality'] ?? ''));
$town = trim((string)($props['town_city'] ?? ''));

$combinedText = strtolower($use . ' ' . $name . ' ' . $suburb);
$autoType = 'residential';
$suggestedStoreys = 1;

if (preg_match('/warehouse|industrial|factory|shed|barn|farm|dairy|hangar|depot|te rapa|frankton|horotiu/', $combinedText) && $areaM2 >= 350) {
    $autoType = 'industrial';
    $suggestedStoreys = 2;
} elseif ($areaM2 >= 1100) {
    $autoType = 'industrial';
    $suggestedStoreys = 2;
} elseif (preg_match('/commercial|office|retail|school|college|hospital|church|hall|hotel|motel|shopping|centre|mall|clinic|central/', $combinedText) || $areaM2 >= 360) {
    $autoType = 'commercial';
    $suggestedStoreys = $areaM2 >= 650 ? 2 : 1;
} else {
    $autoType = 'residential';
    $suggestedStoreys = 1;
}

echo json_encode([
    'found' => true,
    'source' => 'LINZ NZ Building Outlines',
    'rings' => $leafletRings,
    'areaM2' => $areaM2,
    'perimeterM' => $perimeterM,
    'lengthM' => $lengthM,
    'widthM' => $widthM,
    'suburb' => $suburb,
    'town' => $town,
    'name' => $name,
    'use' => $use,
    'autoType' => $autoType,
    'suggestedStoreys' => $suggestedStoreys,
]);
