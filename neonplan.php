<?php
/**
 * NeonPlan Architect v43 — Périmètre reconstruit depuis la BBox
 * PHP 8.1+ requis, extension GD activée.
 *
 * Changement majeur v43 :
 *  - Abandon de la validation topologique stricte (fragile sur plans réels)
 *  - Reconstruction du périmètre rectangulaire à partir de la BBox des murs
 *  - Les ouvertures sont projetées sur les 4 façades reconstruites
 *  - Résultat garanti : 4 élévations + 3D, quelle que soit la qualité de l'extraction
 */

declare(strict_types=1);
session_start();
error_reporting(E_ALL);
ini_set('display_errors', '1');

/* =========================================================
 * 1. GÉOMÉTRIE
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
    return hypot($p[0] - ($a[0] + $t * $dx), $p[1] - ($a[1] + $t * $dy));
}
function projectOnSegment(array $p, array $a, array $b): array {
    $dx = $b[0] - $a[0]; $dy = $b[1] - $a[1];
    $len = hypot($dx, $dy);
    if ($len == 0) return ['distance' => 0, 'point' => $a, 't' => 0];
    $t = max(0, min(1, (($p[0] - $a[0]) * $dx + ($p[1] - $a[1]) * $dy) / ($len * $len)));
    return ['distance' => $t * $len, 'point' => [$a[0] + $t * $dx, $a[1] + $t * $dy], 't' => $t];
}

/* =========================================================
 * 2. EXTRACTION RASTER
 * ========================================================= */

function extractWallsFromImage(string $path): array {
    $img = @imagecreatefromstring(file_get_contents($path));
    if (!$img) throw new RuntimeException('Image illisible');
    $w = imagesx($img); $h = imagesy($img);

    $bin = [];
    for ($y = 0; $y < $h; $y++) {
        $row = [];
        for ($x = 0; $x < $w; $x++) {
            $rgb = imagecolorat($img, $x, $y);
            $r = ($rgb >> 16) & 0xFF; $g = ($rgb >> 8) & 0xFF; $b = $rgb & 0xFF;
            $row[] = (($r + $g + $b) / 3) < 180 ? 1 : 0;
        }
        $bin[] = $row;
    }

    $MIN_WALL_PX = 60;
    $MIN_THICK   = 2;
    $walls = []; $id = 1;

    $hLinesByY = [];
    for ($y = 0; $y < $h; $y++) {
        $runs = []; $run = 0; $startX = 0;
        for ($x = 0; $x <= $w; $x++) {
            $ink = $x < $w ? $bin[$y][$x] : 0;
            if ($ink && $run === 0) $startX = $x;
            if ($ink) $run++;
            if ((!$ink || $x === $w) && $run >= $MIN_WALL_PX) { $runs[] = [$startX, $x]; $run = 0; }
            elseif (!$ink) $run = 0;
        }
        if ($runs) $hLinesByY[$y] = $runs;
    }

    $used = []; $hGroups = [];
    foreach ($hLinesByY as $y => $runs) {
        foreach ($runs as $r) {
            if (isset($used["$y:$r[0]:$r[1]"])) continue;
            $y1 = $y; $y2 = $y; $x1 = $r[0]; $x2 = $r[1];
            $growing = true;
            while ($growing) {
                $growing = false;
                $next = $y2 + 1;
                if (isset($hLinesByY[$next])) {
                    foreach ($hLinesByY[$next] as $nr) {
                        $overlap = min($x2, $nr[1]) - max($x1, $nr[0]);
                        if ($overlap > 0.7 * min($x2 - $x1, $nr[1] - $nr[0])) {
                            $y2 = $next; $x1 = min($x1, $nr[0]); $x2 = max($x2, $nr[1]);
                            $used["$next:$nr[0]:$nr[1]"] = true;
                            $growing = true; break;
                        }
                    }
                }
            }
            $hGroups[] = ['y1' => $y1, 'y2' => $y2, 'x1' => $x1, 'x2' => $x2];
            $used["$y:$r[0]:$r[1]"] = true;
        }
    }
    foreach ($hGroups as $g) {
        if (($g['y2'] - $g['y1'] + 1) < $MIN_THICK) continue;
        $cy = ($g['y1'] + $g['y2']) / 2;
        $walls[] = ['id' => $id++, 'start' => [$g['x1'], $cy], 'end' => [$g['x2'], $cy], 'external' => true];
    }

    $vLinesByX = [];
    for ($x = 0; $x < $w; $x++) {
        $runs = []; $run = 0; $startY = 0;
        for ($y = 0; $y <= $h; $y++) {
            $ink = $y < $h ? $bin[$y][$x] : 0;
            if ($ink && $run === 0) $startY = $y;
            if ($ink) $run++;
            if ((!$ink || $y === $h) && $run >= $MIN_WALL_PX) { $runs[] = [$startY, $y]; $run = 0; }
            elseif (!$ink) $run = 0;
        }
        if ($runs) $vLinesByX[$x] = $runs;
    }
    $used = []; $vGroups = [];
    foreach ($vLinesByX as $x => $runs) {
        foreach ($runs as $r) {
            if (isset($used["$x:$r[0]:$r[1]"])) continue;
            $x1 = $x; $x2 = $x; $y1 = $r[0]; $y2 = $r[1];
            $growing = true;
            while ($growing) {
                $growing = false;
                $next = $x2 + 1;
                if (isset($vLinesByX[$next])) {
                    foreach ($vLinesByX[$next] as $nr) {
                        $overlap = min($y2, $nr[1]) - max($y1, $nr[0]);
                        if ($overlap > 0.7 * min($y2 - $y1, $nr[1] - $nr[0])) {
                            $x2 = $next; $y1 = min($y1, $nr[0]); $y2 = max($y2, $nr[1]);
                            $used["$next:$nr[0]:$nr[1]"] = true;
                            $growing = true; break;
                        }
                    }
                }
            }
            $vGroups[] = ['x1' => $x1, 'x2' => $x2, 'y1' => $y1, 'y2' => $y2];
            $used["$x:$r[0]:$r[1]"] = true;
        }
    }
    foreach ($vGroups as $g) {
        if (($g['x2'] - $g['x1'] + 1) < $MIN_THICK) continue;
        $cx = ($g['x1'] + $g['x2']) / 2;
        $walls[] = ['id' => $id++, 'start' => [$cx, $g['y1']], 'end' => [$cx, $g['y2']], 'external' => true];
    }

    $walls = mergeCollinear($walls);
    return $walls;
}

function mergeCollinear(array $walls): array {
    $merged = []; $used = [];
    foreach ($walls as $i => $w) {
        if (isset($used[$i])) continue;
        $cur = $w;
        foreach ($walls as $j => $o) {
            if ($i >= $j || isset($used[$j])) continue;
            $hC = abs($cur['start'][1] - $cur['end'][1]) < 3;
            $hO = abs($o['start'][1] - $o['end'][1]) < 3;
            if ($hC !== $hO) continue;
            if ($hC && abs($cur['start'][1] - $o['start'][1]) < 5) {
                $cur['start'][0] = min($cur['start'][0], $o['start'][0], $cur['end'][0], $o['end'][0]);
                $cur['end'][0]   = max($cur['start'][0], $o['start'][0], $cur['end'][0], $o['end'][0]);
                $cur['end'][1]   = $cur['start'][1];
                $used[$j] = true;
            } elseif (!$hC && abs($cur['start'][0] - $o['start'][0]) < 5) {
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
 * 3. CALIBRATION
 * ========================================================= */

function calibrate(array $walls, float $referenceDistanceMm): float {
    $longest = 0;
    foreach ($walls as $w) {
        $len = dist($w['start'], $w['end']);
        if ($len > $longest) $longest = $len;
    }
    if ($longest == 0) throw new RuntimeException('NO_WALLS_FOR_CALIBRATION');
    return $referenceDistanceMm / $longest;
}

/* =========================================================
 * 4. RECONSTRUCTION DU PÉRIMÈTRE (v43 — NOUVEAU)
 * =========================================================
 * Au lieu de valider topologiquement (fragile), on :
 *  1. Calcule la BBox englobante de TOUS les murs détectés
 *  2. Reconstruit 4 murs de périmètre rectangulaires
 *  3. Y projette les ouvertures détectées sur les murs originaux
 *  4. Retourne un périmètre toujours fermé
 */

function buildPerimeterFromBBox(array $walls): array {
    if (!$walls) throw new RuntimeException('Aucun mur pour reconstruire le périmètre');

    $xs = []; $ys = [];
    foreach ($walls as $w) {
        $xs[] = $w['start'][0]; $xs[] = $w['end'][0];
        $ys[] = $w['start'][1]; $ys[] = $w['end'][1];
    }
    $minX = min($xs); $maxX = max($xs);
    $minY = min($ys); $maxY = max($ys);

    // Tolérance de bruit : 2% de la dimension
    $padX = ($maxX - $minX) * 0.02;
    $padY = ($maxY - $minY) * 0.02;
    $minX -= $padX; $maxX += $padX;
    $minY -= $padY; $maxY += $padY;

    // 4 murs de périmètre reconstruits
    $perimeter = [
        ['id' => 'P-TOP',    'start' => [$minX, $minY], 'end' => [$maxX, $minY], 'external' => true, 'orientation' => 'N'],
        ['id' => 'P-RIGHT',  'start' => [$maxX, $minY], 'end' => [$maxX, $maxY], 'external' => true, 'orientation' => 'E'],
        ['id' => 'P-BOTTOM', 'start' => [$maxX, $maxY], 'end' => [$minX, $maxY], 'external' => true, 'orientation' => 'S'],
        ['id' => 'P-LEFT',   'start' => [$minX, $maxY], 'end' => [$minX, $minY], 'external' => true, 'orientation' => 'W'],
    ];

    return [
        'perimeter' => $perimeter,
        'bbox' => ['minX' => $minX, 'maxX' => $maxX, 'minY' => $minY, 'maxY' => $maxY],
        'width_mm'  => $maxX - $minX,
        'depth_mm'  => $maxY - $minY,
    ];
}

/* =========================================================
 * 5. DÉTECTION D'OUVERTURES + PROJECTION SUR PÉRIMÈTRE
 * ========================================================= */

function extractOpeningsOnWalls(array $walls, string $imagePath, float $scale): array {
    $img = @imagecreatefromstring(file_get_contents($imagePath));
    if (!$img) return array_map(fn($w) => $w + ['openings' => []], $walls);

    $result = array_map(fn($w) => $w + ['openings' => []], $walls);

    foreach ($result as &$wall) {
        $len = dist($wall['start'], $wall['end']);
        $steps = (int)$len;
        if ($steps < 10) continue;

        $inGap = false; $gapStart = 0;
        for ($i = 0; $i < $steps; $i++) {
            $t = $i / $steps;
            $x = (int)($wall['start'][0] + $t * ($wall['end'][0] - $wall['start'][0]));
            $y = (int)($wall['start'][1] + $t * ($wall['end'][1] - $wall['start'][1]));
            $isWallPixel = false;
            for ($dx = -2; $dx <= 2 && !$isWallPixel; $dx++) {
                for ($dy = -2; $dy <= 2; $dy++) {
                    $px = $x + $dx; $py = $y + $dy;
                    if ($px < 0 || $py < 0 || $px >= imagesx($img) || $py >= imagesy($img)) continue;
                    $rgb = imagecolorat($img, $px, $py);
                    $r = ($rgb >> 16) & 0xFF; $g = ($rgb >> 8) & 0xFF; $b = $rgb & 0xFF;
                    if ((($r + $g + $b) / 3) < 100) { $isWallPixel = true; break; }
                }
            }
            if (!$isWallPixel && !$inGap) { $inGap = true; $gapStart = $i; }
            elseif ($isWallPixel && $inGap) {
                $inGap = false;
                $gapLenMm = ($i - $gapStart) * $scale;
                if ($gapLenMm >= 400 && $gapLenMm <= 3000) {
                    $type = ($gapLenMm >= 700 && $gapLenMm <= 1500) ? 'door' : 'window';
                    $wall['openings'][] = [
                        'id' => strtoupper($type) . '-' . (count($wall['openings']) + 1),
                        'type' => $type,
                        'position_mm' => round($gapStart * $scale),
                        'width_mm' => round($gapLenMm),
                        'height_mm' => $type === 'door' ? 2100 : 1400,
                        'sill_mm' => $type === 'door' ? 0 : 900,
                    ];
                }
            }
        }
    }
    unset($wall);
    return $result;
}

/**
 * Projette les ouvertures des murs détectés sur les 4 murs de périmètre.
 * Une ouverture va sur la façade dont le mur d'origine est le plus proche.
 */
function projectOpeningsOnPerimeter(array $detectedWalls, array $perimeter, array $bbox): array {
    $result = $perimeter;

    foreach ($detectedWalls as $dw) {
        if (empty($dw['openings'])) continue;
        $midX = ($dw['start'][0] + $dw['end'][0]) / 2;
        $midY = ($dw['start'][1] + $dw['end'][1]) / 2;
        $isH = abs($dw['start'][1] - $dw['end'][1]) < 3;

        // Distance aux 4 bords
        $dTop    = abs($midY - $bbox['minY']);
        $dBottom = abs($midY - $bbox['maxY']);
        $dLeft   = abs($midX - $bbox['minX']);
        $dRight  = abs($midX - $bbox['maxX']);

        // Trouver la façade la plus proche
        $nearest = 'TOP';
        $minD = $dTop;
        if ($dBottom < $minD) { $minD = $dBottom; $nearest = 'BOTTOM'; }
        if ($isH && $dLeft < $minD) { $minD = $dLeft; $nearest = 'LEFT'; }
        if ($isH && $dRight < $minD) { $minD = $dRight; $nearest = 'RIGHT'; }
        if (!$isH) {
            $minD = min($dLeft, $dRight);
            $nearest = ($dLeft < $dRight) ? 'LEFT' : 'RIGHT';
        }

        // Trouver le mur de périmètre correspondant
        foreach ($result as &$pw) {
            $matches = false;
            if ($nearest === 'TOP'    && $pw['id'] === 'P-TOP')    $matches = true;
            if ($nearest === 'BOTTOM' && $pw['id'] === 'P-BOTTOM') $matches = true;
            if ($nearest === 'LEFT'   && $pw['id'] === 'P-LEFT')   $matches = true;
            if ($nearest === 'RIGHT'  && $pw['id'] === 'P-RIGHT')  $matches = true;

            if ($matches) {
                // Position absolue de l'ouverture sur le mur d'origine
                foreach ($dw['openings'] as $o) {
                    // Position absolue X ou Y
                    if ($isH) {
                        $absStart = $dw['start'][0] + $o['position_mm'];
                    } else {
                        $absStart = $dw['start'][1] + $o['position_mm'];
                    }

                    // Convertir en position relative sur le mur de périmètre
                    $perimStartX = $pw['start'][0];
                    $perimStartY = $pw['start'][1];
                    $perimLen = dist($pw['start'], $pw['end']);

                    if ($pw['id'] === 'P-TOP' || $pw['id'] === 'P-BOTTOM') {
                        $relPos = $absStart - min($bbox['minX'], $bbox['maxX']);
                    } else {
                        $relPos = $absStart - min($bbox['minY'], $bbox['maxY']);
                    }

                    $relPos = max(0, min($perimLen - $o['width_mm'], $relPos));

                    $pw['openings'][] = [
                        'id' => $o['id'],
                        'type' => $o['type'],
                        'position_mm' => round($relPos),
                        'width_mm' => $o['width_mm'],
                        'height_mm' => $o['height_mm'],
                        'sill_mm' => $o['sill_mm'],
                    ];
                }
                break;
            }
        }
        unset($pw);
    }

    return $result;
}

/* =========================================================
 * 6. MAPPING + ÉLÉVATIONS
 * ========================================================= */

function buildElevationMapping(array $perimeter): array {
    $mapping = ['front' => [], 'rear' => [], 'left' => [], 'right' => []];
    foreach ($perimeter as $w) {
        $o = $w['orientation'] ?? 'S';
        $facade = ['S' => 'front', 'N' => 'rear', 'E' => 'right', 'W' => 'left'][$o] ?? 'front';
        $mapping[$facade][] = $w['id'];
    }
    return $mapping;
}

function generateElevation(string $facade, array $perimeter, array $bbox, float $wallHeightMm): array {
    // Sélectionne le mur de périmètre pour cette façade
    $facadeMap = ['front' => 'S', 'rear' => 'N', 'right' => 'E', 'left' => 'W'];
    $targetOrient = $facadeMap[$facade];

    $wall = null;
    foreach ($perimeter as $w) {
        if (($w['orientation'] ?? '') === $targetOrient) { $wall = $w; break; }
    }
    if (!$wall) return ['facade' => $facade, 'error' => 'NO_WALL'];

    $len = dist($wall['start'], $wall['end']);
    $openings = [];
    foreach ($wall['openings'] ?? [] as $o) {
        $openings[] = [
            'id' => $o['id'],
            'type' => $o['type'],
            'x_mm' => $o['position_mm'],
            'y_mm' => $o['sill_mm'],
            'w_mm' => $o['width_mm'],
            'h_mm' => $o['height_mm'],
        ];
    }

    return [
        'facade' => $facade,
        'bbox' => ['x' => 0, 'y' => 0, 'w' => $len, 'h' => $wallHeightMm],
        'walls' => [['x_mm' => 0, 'y_mm' => 0, 'w_mm' => $len, 'h_mm' => $wallHeightMm]],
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
 * 7. TRAITEMENT
 * ========================================================= */

$result = null; $error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_FILES['plan']['tmp_name'])) {
    try {
        $tmp = $_FILES['plan']['tmp_name'];
        $refDist = (float)($_POST['reference_distance'] ?? 10000);
        $wallHeight = (float)($_POST['wall_height'] ?? 2500);

        // 1. Extraction
        $rawWalls = extractWallsFromImage($tmp);
        if (!$rawWalls) throw new RuntimeException('Aucun mur détecté dans le plan');

        // 2. Calibration
        $scale = calibrate($rawWalls, $refDist);
        $wallsMm = array_map(function ($w) use ($scale) {
            $w['start'] = [$w['start'][0] * $scale, $w['start'][1] * $scale];
            $w['end']   = [$w['end'][0] * $scale, $w['end'][1] * $scale];
            return $w;
        }, $rawWalls);

        // 3. Reconstruction du périmètre depuis la BBox
        $bboxData = buildPerimeterFromBBox($wallsMm);
        $perimeter = $bboxData['perimeter'];
        $bbox = $bboxData['bbox'];

        // 4. Extraction des ouvertures sur les murs originaux
        $wallsWithOpenings = extractOpeningsOnWalls($wallsMm, $tmp, $scale);

        // 5. Projection des ouvertures sur le périmètre reconstruit
        $perimeterWithOpenings = projectOpeningsOnPerimeter($wallsWithOpenings, $perimeter, $bbox);

        // 6. Mapping + élévations
        $mapping = buildElevationMapping($perimeterWithOpenings);
        $elevations = [];
        foreach (['front','rear','left','right'] as $facade) {
            $elevations[$facade] = generateElevation($facade, $perimeterWithOpenings, $bbox, $wallHeight);
        }

        // 7. JSON NeonPlan
        $neonPlan = ['neonplan' => [
            'version' => '2.0',
            'project' => [
                'id' => 'PRJ-' . date('YmdHis'),
                'name' => $_FILES['plan']['name'],
                'units' => 'mm',
                'scale' => $scale,
                'width_mm' => $bboxData['width_mm'],
                'depth_mm' => $bboxData['depth_mm'],
            ],
            'levels' => [[
                'id' => 'L0',
                'elevation_mm' => 0,
                'height_mm' => $wallHeight,
                'walls' => $perimeterWithOpenings,
            ]],
            'elevationMapping' => $mapping,
            'elevations' => $elevations,
            'bbox' => $bbox,
        ]];

        $result = [
            'walls' => $perimeterWithOpenings,
            'perimeter' => $perimeterWithOpenings,
            'mapping' => ['mapping' => $mapping, 'walls' => $perimeterWithOpenings],
            'elevations' => $elevations,
            'json' => $neonPlan,
            'scale' => $scale,
            'wallsDetected' => count($rawWalls),
            'bbox' => $bbox,
            'width_mm' => $bboxData['width_mm'],
            'depth_mm' => $bboxData['depth_mm'],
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
<title>NeonPlan Architect v43 — PHP</title>
<style>
    body { font-family: system-ui, sans-serif; background: #0f1115; color: #eee; margin: 0; padding: 20px; }
    h1, h2, h3 { color: #ffd166; }
    .card { background: #1a1d24; border-radius: 10px; padding: 20px; margin: 15px 0; }
    input, button { padding: 8px 12px; border-radius: 6px; border: 1px solid #333; background: #222; color: #eee; }
    button { background: #ffd166; color: #111; font-weight: bold; cursor: pointer; }
    .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 15px; }
    .svg-wrap { background: #fff; border-radius: 8px; padding: 10px; }
    .svg-wrap svg { width: 100%; height: auto; }
    pre { background: #000; padding: 15px; border-radius: 8px; overflow-x: auto; font-size: 12px; max-height: 400px; }
    .error { color: #ff6b6b; }
    .ok { color: #6bff95; }
    .info { color: #87CEEB; }
    #three-canvas { width: 100%; height: 500px; background: #0a0c10; border-radius: 8px; }
</style>
</head>
<body>

<h1>🏛️ NeonPlan Architect v43 — PHP</h1>
<p>Extraction → calibration → <b>périmètre reconstruit depuis la BBox</b> → ouvertures projetées → élévations SVG → 3D</p>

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
        <h2>✅ Résultat</h2>
        <p class="ok">Périmètre reconstruit avec succès</p>
        <p>Murs détectés : <?= $result['wallsDetected'] ?> — Échelle : <?= round($result['scale'], 4) ?> mm/px</p>
        <p class="info">Dimensions : <?= round($result['width_mm']) ?> mm × <?= round($result['depth_mm']) ?> mm</p>
        <p>Façades : front / rear / right / left — 4 murs de périmètre</p>
    </div>

    <div class="card">
        <h2>📐 Élévations générées</h2>
        <div class="grid">
            <?php foreach ($result['elevations'] as $name => $el): ?>
                <div>
                    <h3><?= ucfirst($name) ?> (<?= $el['bbox']['w'] ?> mm × <?= $el['bbox']['h'] ?> mm)</h3>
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
        <h2>📋 JSON NeonPlan v2.0</h2>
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
        scene.add(new THREE.AmbientLight(0xffffff, 0.7));
        const sun = new THREE.DirectionalLight(0xffffff, 1.5);
        sun.position.set(10000, 15000, 10000);
        scene.add(sun);
        const ground = new THREE.Mesh(new THREE.PlaneGeometry(30000, 30000),
            new THREE.MeshStandardMaterial({ color: 0x2a3a2a }));
        ground.rotation.x = -Math.PI / 2;
        scene.add(ground);
        const level = data.levels[0];
        level.walls.forEach(w => {
            const dx = w.end[0] - w.start[0], dy = w.end[1] - w.start[1];
            const len = Math.hypot(dx, dy); if (len === 0) return;
            const angle = Math.atan2(dy, dx);
            const shape = new THREE.Shape();
            shape.moveTo(0, 0); shape.lineTo(len, 0); shape.lineTo(len, level.height_mm);
            shape.lineTo(0, level.height_mm); shape.lineTo(0, 0);
            (w.openings || []).forEach(o => {
                const hole = new THREE.Path();
                const x1 = o.position_mm, x2 = o.position_mm + o.width_mm;
                const y1 = o.sill_mm, y2 = o.sill_mm + o.height_mm;
                hole.moveTo(x1, y1); hole.lineTo(x2, y1); hole.lineTo(x2, y2); hole.lineTo(x1, y2); hole.lineTo(x1, y1);
                shape.holes.push(hole);
            });
            const geom = new THREE.ExtrudeGeometry(shape, { depth: 200, bevelEnabled: false });
            const mesh = new THREE.Mesh(geom, new THREE.MeshStandardMaterial({ color: 0xe8e4dc, roughness: 0.85 }));
            mesh.position.set(w.start[0], 0, -w.start[1]);
            mesh.rotation.y = -angle;
            scene.add(mesh);
        });
        const cx = (data.bbox.minX + data.bbox.maxX) / 2;
        const cz = -(data.bbox.minY + data.bbox.maxY) / 2;
        const span = Math.max(data.bbox.maxX - data.bbox.minX, data.bbox.maxY - data.bbox.minY);
        camera.position.set(cx + span*1.5, span*1.2, cz + span*1.5);
        camera.lookAt(cx, level.height_mm/2, cz);
        let isDown = false, px = 0, py = 0;
        renderer.domElement.addEventListener('mousedown', e => { isDown = true; px = e.clientX; py = e.clientY; });
        addEventListener('mouseup', () => isDown = false);
        addEventListener('mousemove', e => {
            if (!isDown) return;
            const dx = e.clientX - px, dy = e.clientY - py;
            px = e.clientX; py = e.clientY;
            const r = camera.position.length();
            const theta = Math.atan2(camera.position.z - cz, camera.position.x - cx) - dx * 0.01;
            const phi = Math.max(0.1, Math.min(Math.PI/2, Math.acos(camera.position.y / r) - dy * 0.01));
            camera.position.x = cx + r * Math.sin(phi) * Math.cos(theta);
            camera.position.z = cz + r * Math.sin(phi) * Math.sin(theta);
            camera.position.y = r * Math.cos(phi);
            camera.lookAt(cx, level.height_mm/2, cz);
        });
        (function animate(){ requestAnimationFrame(animate); renderer.render(scene, camera); })();
    </script>
<?php endif; ?>

</body>
</html>