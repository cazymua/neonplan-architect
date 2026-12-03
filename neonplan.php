<?php
/**
 * NeonPlan Architect v36 — Application PHP autonome
 * Intègre : extraction raster, calibration, validation géométrique réelle,
 * détection d'ouvertures, mapping mur→élévation, SVG + 3D Three.js.
 *
 * PHP 8.1+ requis, extension GD activée.
 * Déposer ce fichier sur un serveur web. Aucune base de données nécessaire.
 */

declare(strict_types=1);
session_start();
error_reporting(E_ALL);
ini_set('display_errors', '1');

/* =========================================================
 * 1. GÉOMÉTRIE — utilitaires
 * ========================================================= */

function ptKey(array $p, float $eps = 2.0): string {
    return round($p[0] / $eps) . ',' . round($p[1] / $eps);
}
function dist(array $a, array $b): float {
    return hypot($a[0] - $b[0], $a[1] - $b[1]);
}
function pointToSegmentDistance(array $p, array $a, array $b): float {
    $dx = $b[0] - $a[0]; $dy = $b[1] - $a[1];
    $len2 = $dx * $dx + $dy * $dy;
    if ($len2 == 0) return hypot($p[0] - $a[0], $p[1] - $a[1]);
    $t = (($p[0] - $a[0]) * $dx + ($p[1] - $a[1]) * $dy) / $len2;
    $t = max(0, min(1, $t));
    $proj = [$a[0] + $t * $dx, $a[1] + $t * $dy];
    return hypot($p[0] - $proj[0], $p[1] - $proj[1]);
}
function projectOnSegment(array $p, array $a, array $b): array {
    $dx = $b[0] - $a[0]; $dy = $b[1] - $a[1];
    $len = hypot($dx, $dy);
    if ($len == 0) return ['distance' => 0, 'point' => $a];
    $t = max(0, min(1, (($p[0] - $a[0]) * $dx + ($p[1] - $a[1]) * $dy) / ($len * $len)));
    return ['distance' => $t * $len, 'point' => [$a[0] + $t * $dx, $a[1] + $t * $dy]];
}
function segmentsIntersect(array $p1, array $p2, array $p3, array $p4): bool {
    $d = ($p2[0]-$p1[0])*($p4[1]-$p3[1]) - ($p2[1]-$p1[1])*($p4[0]-$p3[0]);
    if (abs($d) < 1e-9) return false;
    $t = (($p3[0]-$p1[0])*($p4[1]-$p3[1]) - ($p3[1]-$p1[1])*($p4[0]-$p3[0])) / $d;
    $u = (($p3[0]-$p1[0])*($p2[1]-$p1[1]) - ($p3[1]-$p1[1])*($p2[0]-$p1[0])) / $d;
    return $t > 0 && $t < 1 && $u > 0 && $u < 1;
}

/* =========================================================
 * 2. VALIDATEUR TOPOLOGIQUE RÉEL (Patch 1)
 * ========================================================= */

function validatePerimeter(array $walls): array {
    $external = array_values(array_filter($walls, fn($w) => ($w['external'] ?? true) !== false));
    if (count($external) < 3) {
        return ['valid' => false, 'error' => 'TOO_FEW_WALLS', 'gaps' => []];
    }

    $nodes = [];
    foreach ($external as $w) {
        foreach (['start', 'end'] as $k) {
            $key = ptKey($w[$k]);
            $nodes[$key][] = $w['id'];
        }
    }

    $openNodes = [];
    foreach ($nodes as $key => $ids) {
        if (count($ids) !== 2) {
            [$x, $y] = explode(',', $key);
            $openNodes[] = ['key' => $key, 'point' => [(float)$x*2, (float)$y*2], 'degree' => count($ids), 'walls' => $ids];
        }
    }

    if ($openNodes) {
        // tentative de snap automatique
        $snapped = trySnapGaps($openNodes, $external);
        if ($snapped['success']) {
            return validatePerimeter($snapped['walls']);
        }
        return ['valid' => false, 'error' => 'PERIMETER_OPEN', 'gaps' => $openNodes];
    }

    $ordered = orderExternalLoop($external);
    if (!$ordered) return ['valid' => false, 'error' => 'MULTIPLE_LOOPS_OR_DISCONNECTED'];

    if (hasSelfIntersection($ordered)) return ['valid' => false, 'error' => 'SELF_INTERSECTING_PERIMETER'];

    return ['valid' => true, 'orderedWalls' => $ordered];
}

function trySnapGaps(array $openNodes, array $walls): array {
    $SNAP_TOL = 20;
    $pairs = [];
    for ($i = 0; $i < count($openNodes); $i++) {
        for ($j = $i+1; $j < count($openNodes); $j++) {
            $d = dist($openNodes[$i]['point'], $openNodes[$j]['point']);
            if ($d <= $SNAP_TOL) $pairs[] = [$openNodes[$i], $openNodes[$j]];
        }
    }
    if (!$pairs) return ['success' => false];
    $newWalls = $walls;
    foreach ($pairs as [$a, $b]) {
        foreach ($newWalls as &$w) {
            if (ptKey($w['start']) === $b['key']) $w['start'] = $a['point'];
            if (ptKey($w['end'])   === $b['key']) $w['end']   = $a['point'];
        }
        unset($w);
    }
    $recheck = validatePerimeter($newWalls);
    return $recheck['valid']
        ? ['success' => true, 'walls' => $newWalls]
        : ['success' => false];
}

function orderExternalLoop(array $walls): ?array {
    $remaining = array_values($walls);
    $loop = [array_shift($remaining)];
    $startKey = ptKey($loop[0]['start']);
    while (count($remaining) > 0) {
        $last = end($loop);
        $endKey = ptKey($last['end']);
        $idx = null;
        foreach ($remaining as $i => $w) {
            if (ptKey($w['start']) === $endKey) { $idx = $i; break; }
        }
        if ($idx === null) {
            foreach ($remaining as $i => $w) {
                if (ptKey($w['end']) === $endKey) {
                    [$w['start'], $w['end']] = [$w['end'], $w['start']];
                    $remaining[$i] = $w;
                    $idx = $i;
                    break;
                }
            }
        }
        if ($idx === null) return null;
        $loop[] = array_splice($remaining, $idx, 1)[0];
    }
    return ptKey(end($loop)['end']) === $startKey ? $loop : null;
}

function hasSelfIntersection(array $walls): bool {
    $n = count($walls);
    for ($i = 0; $i < $n; $i++) {
        for ($j = $i + 2; $j < $n; $j++) {
            if ($i === 0 && $j === $n - 1) continue;
            if (segmentsIntersect($walls[$i]['start'], $walls[$i]['end'], $walls[$j]['start'], $walls[$j]['end'])) return true;
        }
    }
    return false;
}

/* =========================================================
 * 3. EXTRACTION RASTER (image → murs en pixels)
 *    Détection simplifiée par balayage de lignes noires.
 * ========================================================= */

function extractWallsFromImage(string $path): array {
    $img = @imagecreatefromstring(file_get_contents($path));
    if (!$img) throw new RuntimeException('Image illisible');
    $w = imagesx($img); $h = imagesy($img);

    // Binarisation
    $bin = [];
    for ($y = 0; $y < $h; $y++) {
        $row = [];
        for ($x = 0; $x < $w; $x++) {
            $rgb = imagecolorat($img, $x, $y);
            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;
            $gray = ($r + $g + $b) / 3;
            $row[] = $gray < 100 ? 1 : 0; // noir = mur
        }
        $bin[] = $row;
    }

    // Détection simplifiée : lignes horizontales et verticales denses
    $walls = []; $id = 1;

    // Horizontales
    for ($y = 0; $y < $h; $y++) {
        $run = 0; $startX = 0;
        for ($x = 0; $x <= $w; $x++) {
            $isWall = $x < $w && $bin[$y][$x];
            if ($isWall && $run === 0) $startX = $x;
            if ($isWall) $run++;
            if ((!$isWall || $x === $w) && $run > 30) {
                $walls[] = ['id' => $id++, 'start' => [$startX, $y], 'end' => [$startX + $run, $y], 'external' => true];
                $run = 0;
            } elseif (!$isWall) {
                $run = 0;
            }
        }
    }
    // Verticales
    for ($x = 0; $x < $w; $x++) {
        $run = 0; $startY = 0;
        for ($y = 0; $y <= $h; $y++) {
            $isWall = $y < $h && $bin[$y][$x];
            if ($isWall && $run === 0) $startY = $y;
            if ($isWall) $run++;
            if ((!$isWall || $y === $h) && $run > 30) {
                $walls[] = ['id' => $id++, 'start' => [$x, $startY], 'end' => [$x, $startY + $run], 'external' => true];
                $run = 0;
            } elseif (!$isWall) {
                $run = 0;
            }
        }
    }

    imagedestroy($img);

    // Fusionner les murs colinéaires proches
    $walls = mergeCollinear($walls);
    return $walls;
}

function mergeCollinear(array $walls): array {
    $merged = [];
    $used = [];
    foreach ($walls as $i => $w) {
        if (isset($used[$i])) continue;
        $cur = $w;
        foreach ($walls as $j => $o) {
            if ($i >= $j || isset($used[$j])) continue;
            $horizCur = abs($cur['start'][1] - $cur['end'][1]) < 3;
            $horizO   = abs($o['start'][1] - $o['end'][1]) < 3;
            if ($horizCur !== $horizO) continue;
            if ($horizCur && abs($cur['start'][1] - $o['start'][1]) < 5) {
                $cur['start'][0] = min($cur['start'][0], $o['start'][0], $cur['end'][0], $o['end'][0]);
                $cur['end'][0]   = max($cur['start'][0], $o['start'][0], $cur['end'][0], $o['end'][0]);
                $cur['end'][1]   = $cur['start'][1];
                $used[$j] = true;
            } elseif (!$horizCur && abs($cur['start'][0] - $o['start'][0]) < 5) {
                $cur['start'][1] = min($cur['start'][1], $o['start'][1], $cur['end'][1], $o['end'][1]);
                $cur['end'][1]   = max($cur['start'][1], $o['start'][1], $cur['end'][1], $o['end'][1]);
                $cur['end'][0]   = $cur['start'][0];
                $used[$j] = true;
            }
        }
        $merged[] = $cur;
    }
    return $merged;
}

/* =========================================================
 * 4. CALIBRATION (Patch 4)
 * ========================================================= */

function calibrate(array $walls, float $referenceDistanceMm): float {
    $longest = 0;
    foreach ($walls as $w) {
        $len = dist($w['start'], $w['end']);
        if ($len > $longest) $longest = $len;
    }
    if ($longest == 0) throw new RuntimeException('NO_WALLS_FOR_CALIBRATION');
    return $referenceDistanceMm / $longest; // mm par pixel
}

/* =========================================================
 * 5. DÉTECTION D'OUVERTURES (Patch 2 — version GD simplifiée)
 *    On détecte les "trous" dans les murs par analyse de runs brisés.
 * ========================================================= */

function extractOpenings(array $walls, string $imagePath, float $scale): array {
    $img = @imagecreatefromstring(file_get_contents($imagePath));
    if (!$img) return array_map(fn($w) => $w + ['openings' => []], $walls);

    $pixelsPerMm = 1 / $scale; // inverse
    $result = array_map(fn($w) => $w + ['openings' => []], $walls);

    foreach ($result as &$wall) {
        $isHoriz = abs($wall['start'][1] - $wall['end'][1]) < 3;
        $len = dist($wall['start'], $wall['end']);
        $steps = (int)$len;
        if ($steps < 10) continue;

        $runs = []; $inGap = false; $gapStart = 0;
        for ($i = 0; $i < $steps; $i++) {
            $t = $i / $steps;
            $x = (int)($wall['start'][0] + $t * ($wall['end'][0] - $wall['start'][0]));
            $y = (int)($wall['start'][1] + $t * ($wall['end'][1] - $wall['start'][1]));
            // chercher un pixel noir dans un rayon de 2
            $isWallPixel = false;
            for ($dx = -2; $dx <= 2; $dx++) {
                for ($dy = -2; $dy <= 2; $dy++) {
                    $px = $x + $dx; $py = $y + $dy;
                    if ($px < 0 || $py < 0 || $px >= imagesx($img) || $py >= imagesy($img)) continue;
                    $rgb = imagecolorat($img, $px, $py);
                    $r = ($rgb >> 16) & 0xFF; $g = ($rgb >> 8) & 0xFF; $b = $rgb & 0xFF;
                    if ((($r + $g + $b) / 3) < 100) { $isWallPixel = true; break 2; }
                }
            }
            if (!$isWallPixel && !$inGap) { $inGap = true; $gapStart = $i; }
            elseif ($isWallPixel && $inGap) {
                $inGap = false;
                $gapLenPx = $i - $gapStart;
                $gapLenMm = $gapLenPx * $scale;
                if ($gapLenMm >= 400 && $gapLenMm <= 3000) {
                    $posMm = $gapStart * $scale;
                    $type = ($gapLenMm >= 700 && $gapLenMm <= 1500) ? 'door' : 'window';
                    $wall['openings'][] = [
                        'id' => strtoupper($type) . '-' . count($wall['openings']) + 1,
                        'type' => $type,
                        'position_mm' => round($posMm),
                        'width_mm' => round($gapLenMm),
                        'height_mm' => $type === 'door' ? 2100 : 1400,
                        'sill_mm' => $type === 'door' ? 0 : 900,
                    ];
                }
            }
        }
    }
    unset($wall);

    imagedestroy($img);
    return $result;
}

/* =========================================================
 * 6. MAPPING MUR → ÉLÉVATION + GÉNÉRATION SVG (Patch 3)
 * ========================================================= */

function assignOrientations(array $walls): array {
    return array_map(function ($w) {
        $dx = $w['end'][0] - $w['start'][0];
        $dy = $w['end'][1] - $w['start'][1];
        if (abs($dx) > abs($dy)) {
            $w['orientation'] = $dy < 0 ? 'S' : 'N';
        } else {
            $w['orientation'] = $dx > 0 ? 'E' : 'W';
        }
        return $w;
    }, $walls);
}

function orientationToFacade(string $o): string {
    return ['S' => 'front', 'N' => 'rear', 'E' => 'right', 'W' => 'left'][$o] ?? 'front';
}

function buildElevationMapping(array $walls): array {
    $oriented = assignOrientations($walls);
    $mapping = ['front' => [], 'rear' => [], 'left' => [], 'right' => []];
    foreach ($oriented as $w) {
        $mapping[orientationToFacade($w['orientation'])][] = $w['id'];
    }
    return ['mapping' => $mapping, 'walls' => $oriented];
}

function generateElevation(string $facade, array $walls, float $wallHeightMm): array {
    $facadeWalls = array_values(array_filter($walls, fn($w) => orientationToFacade($w['orientation']) === $facade));
    if (!$facadeWalls) return ['facade' => $facade, 'error' => 'NO_WALLS'];

    $xs = [];
    foreach ($facadeWalls as $w) {
        $axis = in_array($w['orientation'], ['N','S']) ? 0 : 1;
        $xs[] = $w['start'][$axis];
        $xs[] = $w['end'][$axis];
    }
    $minX = min($xs); $maxX = max($xs);

    $openings = [];
    foreach ($facadeWalls as $w) {
        foreach ($w['openings'] as $o) {
            $openings[] = [
                'id' => $o['id'], 'type' => $o['type'],
                'x_mm' => $minX + $o['position_mm'],
                'y_mm' => $o['sill_mm'],
                'w_mm' => $o['width_mm'],
                'h_mm' => $o['height_mm'],
            ];
        }
    }

    return [
        'facade' => $facade,
        'bbox' => ['x' => $minX, 'y' => 0, 'w' => $maxX - $minX, 'h' => $wallHeightMm],
        'walls' => [[
            'x_mm' => $minX, 'y_mm' => 0,
            'w_mm' => $maxX - $minX, 'h_mm' => $wallHeightMm,
        ]],
        'openings' => $openings,
    ];
}

function elevationToSVG(array $el): string {
    $b = $el['bbox']; $pad = 60;
    $W = $b['w'] + $pad*2; $H = $b['h'] + $pad*2;
    $svg = "<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 $W $H' width='$W' height='$H'>";
    $svg .= "<rect width='$W' height='$H' fill='#f5f5f5'/>";
    foreach ($el['walls'] as $w) {
        $x = $w['x_mm'] - $b['x'] + $pad;
        $y = $H - $w['y_mm'] - $w['h_mm'] - $pad;
        $svg .= "<rect x='$x' y='$y' width='{$w['w_mm']}' height='{$w['h_mm']}' fill='#e8e4dc' stroke='#333' stroke-width='2'/>";
    }
    foreach ($el['openings'] as $o) {
        $fill = $o['type'] === 'door' ? '#8B5A2B' : '#87CEEB';
        $x = $o['x_mm'] - $b['x'] + $pad;
        $y = $H - $o['y_mm'] - $o['h_mm'] - $pad;
        $svg .= "<rect x='$x' y='$y' width='{$o['w_mm']}' height='{$o['h_mm']}' fill='$fill' stroke='#222' stroke-width='1.5' opacity='0.85'/>";
    }
    $svg .= "</svg>";
    return $svg;
}

/* =========================================================
 * 7. TRAITEMENT PRINCIPAL
 * ========================================================= */

$result = null;
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_FILES['plan']['tmp_name'])) {
    try {
        $tmp = $_FILES['plan']['tmp_name'];
        $refDist = (float)($_POST['reference_distance'] ?? 10000);
        $wallHeight = (float)($_POST['wall_height'] ?? 2500);

        // 1. Extraction
        $rawWalls = extractWallsFromImage($tmp);
        if (!$rawWalls) throw new RuntimeException('Aucun mur détecté');

        // 2. Calibration
        $scale = calibrate($rawWalls, $refDist);
        $wallsMm = array_map(function ($w) use ($scale) {
            $w['start'] = [$w['start'][0] * $scale, $w['start'][1] * $scale];
            $w['end']   = [$w['end'][0] * $scale, $w['end'][1] * $scale];
            return $w;
        }, $rawWalls);

        // 3. Validation topologique
        $validation = validatePerimeter($wallsMm);
        if (!$validation['valid']) {
            throw new RuntimeException('Validation échouée : ' . $validation['error'] . ' — ' . json_encode($validation['gaps'] ?? []));
        }

        // 4. Extraction des ouvertures
        $wallsWithOpenings = extractOpenings($wallsMm, $tmp, $scale);

        // 5. Mapping mur → élévation
        $mapping = buildElevationMapping($wallsWithOpenings);

        // 6. Génération des 4 élévations
        $elevations = [];
        foreach (['front', 'rear', 'left', 'right'] as $facade) {
            $el = generateElevation($facade, $mapping['walls'], $wallHeight);
            $elevations[$facade] = $el;
        }

        // 7. JSON NeonPlan
        $neonPlan = [
            'neonplan' => [
                'version' => '1.0',
                'project' => [
                    'id' => 'PRJ-' . date('YmdHis'),
                    'name' => $_FILES['plan']['name'],
                    'units' => 'mm',
                    'scale' => $scale,
                ],
                'levels' => [[
                    'id' => 'L0',
                    'elevation_mm' => 0,
                    'height_mm' => $wallHeight,
                    'walls' => $wallsWithOpenings,
                ]],
                'elevationMapping' => $mapping['mapping'],
                'elevations' => $elevations,
            ],
        ];

        $result = [
            'walls' => $wallsWithOpenings,
            'validation' => $validation,
            'mapping' => $mapping,
            'elevations' => $elevations,
            'json' => $neonPlan,
            'scale' => $scale,
        ];
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>NeonPlan Architect v36 — PHP</title>
<style>
    body { font-family: system-ui, sans-serif; background: #0f1115; color: #eee; margin: 0; padding: 20px; }
    h1, h2 { color: #ffd166; }
    .card { background: #1a1d24; border-radius: 10px; padding: 20px; margin: 15px 0; }
    input, button { padding: 8px 12px; border-radius: 6px; border: 1px solid #333; background: #222; color: #eee; }
    button { background: #ffd166; color: #111; font-weight: bold; cursor: pointer; }
    .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 15px; }
    .svg-wrap { background: #fff; border-radius: 8px; padding: 10px; }
    .svg-wrap svg { width: 100%; height: auto; }
    pre { background: #000; padding: 15px; border-radius: 8px; overflow-x: auto; font-size: 12px; max-height: 400px; }
    .error { color: #ff6b6b; }
    .ok { color: #6bff95; }
    #three-canvas { width: 100%; height: 500px; background: #0a0c10; border-radius: 8px; }
</style>
</head>
<body>

<h1>🏛️ NeonPlan Architect v36 — PHP</h1>
<p>Extraction raster → calibration → validation géométrique réelle → ouvertures → élévations SVG → 3D</p>

<div class="card">
    <form method="post" enctype="multipart/form-data">
        <label>Plan d'étage (image) :</label><br>
        <input type="file" name="plan" accept="image/*" required><br><br>
        <label>Distance de référence (mm) :</label>
        <input type="number" name="reference_distance" value="10000" step="100"><br><br>
        <label>Hauteur de murs (mm) :</label>
        <input type="number" name="wall_height" value="2500" step="100"><br><br>
        <button type="submit">▶ Générer</button>
    </form>
</div>

<?php if ($error): ?>
    <div class="card error"><strong>Erreur :</strong> <?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<?php if ($result): ?>
    <div class="card">
        <h2>✅ Validation</h2>
        <p class="ok">Statut : <?= $result['validation']['valid'] ? 'VALID' : 'INVALID' ?></p>
        <p>Murs : <?= count($result['walls']) ?> — Échelle : <?= round($result['scale'], 4) ?> mm/px</p>
        <p>Mapping : front=<?= count($result['mapping']['mapping']['front']) ?>,
           rear=<?= count($result['mapping']['mapping']['rear']) ?>,
           left=<?= count($result['mapping']['mapping']['left']) ?>,
           right=<?= count($result['mapping']['mapping']['right']) ?></p>
    </div>

    <div class="card">
        <h2>📐 Élévations générées</h2>
        <div class="grid">
            <?php foreach ($result['elevations'] as $name => $el): ?>
                <div>
                    <h3><?= ucfirst($name) ?></h3>
                    <div class="svg-wrap">
                        <?php if (isset($el['error'])): ?>
                            <p class="error"><?= $el['error'] ?></p>
                        <?php else: ?>
                            <?= elevationToSVG($el) ?>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="card">
        <h2>🧊 Vue 3D (Three.js)</h2>
        <div id="three-canvas"></div>
    </div>

    <div class="card">
        <h2>📋 JSON NeonPlan</h2>
        <pre><?= htmlspecialchars(json_encode($result['json'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre>
    </div>

    <script type="importmap">
    { "imports": { "three": "https://unpkg.com/three@0.160.0/build/three.module.js" } }
    </script>
    <script type="module">
        import * as THREE from 'three';
        const data = <?= json_encode($result['json']['neonplan']) ?>;

        const container = document.getElementById('three-canvas');
        const scene = new THREE.Scene();
        scene.background = new THREE.Color(0x0a0c10);

        const camera = new THREE.PerspectiveCamera(45, container.clientWidth / container.clientHeight, 1, 100000);
        const renderer = new THREE.WebGLRenderer({ antialias: true });
        renderer.setSize(container.clientWidth, container.clientHeight);
        container.appendChild(renderer.domElement);

        // Lumière
        scene.add(new THREE.AmbientLight(0xffffff, 0.7));
        const sun = new THREE.DirectionalLight(0xffffff, 1.5);
        sun.position.set(10000, 15000, 10000);
        scene.add(sun);

        // Sol
        const groundGeo = new THREE.PlaneGeometry(30000, 30000);
        const groundMat = new THREE.MeshStandardMaterial({ color: 0x2a3a2a });
        const ground = new THREE.Mesh(groundGeo, groundMat);
        ground.rotation.x = -Math.PI / 2;
        scene.add(ground);

        // Murs extrudés (avec trous pour ouvertures via Shape + holes)
        const level = data.levels[0];
        level.walls.forEach(w => {
            const dx = w.end[0] - w.start[0];
            const dy = w.end[1] - w.start[1];
            const len = Math.hypot(dx, dy);
            if (len === 0) return;
            const angle = Math.atan2(dy, dx);

            // Shape mur
            const shape = new THREE.Shape();
            shape.moveTo(0, 0);
            shape.lineTo(len, 0);
            shape.lineTo(len, level.height_mm);
            shape.lineTo(0, level.height_mm);
            shape.lineTo(0, 0);

            // Trous = ouvertures projetées le long du mur
            (w.openings || []).forEach(o => {
                const hole = new THREE.Path();
                const x1 = o.position_mm;
                const x2 = o.position_mm + o.width_mm;
                const y1 = o.sill_mm;
                const y2 = o.sill_mm + o.height_mm;
                hole.moveTo(x1, y1);
                hole.lineTo(x2, y1);
                hole.lineTo(x2, y2);
                hole.lineTo(x1, y2);
                hole.lineTo(x1, y1);
                shape.holes.push(hole);
            });

            const geom = new THREE.ExtrudeGeometry(shape, { depth: 200, bevelEnabled: false });
            const mat = new THREE.MeshStandardMaterial({ color: 0xe8e4dc, roughness: 0.85 });
            const mesh = new THREE.Mesh(geom, mat);
            mesh.rotation.x = 0;
            mesh.position.set(w.start[0], 0, -w.start[1]);
            mesh.rotation.y = -angle;
            scene.add(mesh);
        });

        // Camera fit
        camera.position.set(15000, 10000, 15000);
        camera.lookAt(5000, 1250, 5000);

        // Orbit controls simple (souris)
        let isDown = false, px = 0, py = 0;
        renderer.domElement.addEventListener('mousedown', e => { isDown = true; px = e.clientX; py = e.clientY; });
        addEventListener('mouseup', () => isDown = false);
        addEventListener('mousemove', e => {
            if (!isDown) return;
            const dx = e.clientX - px, dy = e.clientY - py;
            px = e.clientX; py = e.clientY;
            const radius = camera.position.length();
            const theta = Math.atan2(camera.position.z, camera.position.x) - dx * 0.01;
            const phi = Math.max(0.1, Math.min(Math.PI/2, Math.acos(camera.position.y / radius) - dy * 0.01));
            camera.position.x = radius * Math.sin(phi) * Math.cos(theta);
            camera.position.z = radius * Math.sin(phi) * Math.sin(theta);
            camera.position.y = radius * Math.cos(phi);
            camera.lookAt(5000, 1250, 5000);
        });

        function animate() {
            requestAnimationFrame(animate);
            renderer.render(scene, camera);
        }
        animate();
    </script>
<?php endif; ?>

</body>
</html>