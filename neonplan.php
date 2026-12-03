<?php
/**
 * NeonPlan Architect v40 — Application PHP autonome
 * PHP 8.1+ requis, extension GD activée.
 *
 * Corrige :
 *  - trySnapGaps() projette les nœuds ouverts sur le SEGMENT le plus proche
 *    (plus seulement sur un autre nœud ouvert) → ferme les gaps de coins
 *  - checkClosure() rétrograde en interne les murs orphelins (extrémités
 *    qui ne touchent aucun autre mur) → Wall#6 ne casse plus le périmètre
 *  - Aucune récursion (checkClosure ↔ trySnapGaps strictement séparés)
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
    return hypot($p[0] - ($a[0] + $t * $dx), $p[1] - ($a[1] + $t * $dy));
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
 * 2. FERMETURE DE BOUCLE — SANS récursion
 * ========================================================= */

function checkClosure(array $walls): array {
    // --- ÉTAPE A : rétrograder en interne les murs orphelins ---
    // Un mur orphelin = au moins une extrémité ne touche aucun autre mur.
    $filtered = [];
    foreach ($walls as $w) {
        if (($w['external'] ?? true) === false) { $filtered[] = $w; continue; }
        $startTouches = false; $endTouches = false;
        foreach ($walls as $o) {
            if ($o['id'] === $w['id']) continue;
            if (pointToSegmentDistance($w['start'], $o['start'], $o['end']) < 10) $startTouches = true;
            if (pointToSegmentDistance($w['end'],   $o['start'], $o['end']) < 10) $endTouches = true;
            if ($startTouches && $endTouches) break;
        }
        if ($startTouches && $endTouches) {
            $filtered[] = $w;
        } else {
            $w['external'] = false;
            $filtered[] = $w;
        }
    }
    $walls = $filtered;

    $external = array_values(array_filter($walls, fn($w) => ($w['external'] ?? true) !== false));
    if (count($external) < 3) {
        return ['closed' => false, 'ordered' => null, 'gaps' => [], 'openNodes' => [],
                'reason' => 'TOO_FEW_EXTERNAL_WALLS'];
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
            $openNodes[] = ['key' => $key, 'point' => [(float)$x*2, (float)$y*2],
                            'degree' => count($ids), 'walls' => $ids];
        }
    }

    // T-junctions : un nœud deg=1 qui tombe sur un autre segment est fermé
    $realOpen = [];
    foreach ($openNodes as $n) {
        $onWall = false;
        foreach ($external as $w) {
            if (in_array($w['id'], $n['walls'])) continue;
            if (pointToSegmentDistance($n['point'], $w['start'], $w['end']) < 10) {
                $onWall = true; break;
            }
        }
        if (!$onWall) $realOpen[] = $n;
    }

    if ($realOpen) {
        return ['closed' => false, 'ordered' => null,
                'gaps' => $realOpen, 'openNodes' => $realOpen,
                'reason' => 'PERIMETER_OPEN'];
    }

    $ordered = orderExternalLoop($external);
    if (!$ordered) {
        return ['closed' => false, 'ordered' => null, 'gaps' => [], 'openNodes' => [],
                'reason' => 'MULTIPLE_LOOPS_OR_DISCONNECTED'];
    }
    if (hasSelfIntersection($ordered)) {
        return ['closed' => false, 'ordered' => null, 'gaps' => [], 'openNodes' => [],
                'reason' => 'SELF_INTERSECTING_PERIMETER'];
    }

    return ['closed' => true, 'ordered' => $ordered, 'gaps' => [], 'openNodes' => []];
}

/**
 * Snap en deux temps :
 *  1) fusionner les nœuds ouverts proches entre eux (moyenne)
 *  2) projeter les nœuds non fusionnés sur le SEGMENT le plus proche
 *     (permet de fermer un coin où le mur déborde d'un autre mur de quelques px)
 * Ne rappelle JAMAIS checkClosure ni validatePerimeter.
 */
function trySnapGaps(array $openNodes, array $walls): array {
    if (count($openNodes) < 1) return ['success' => false, 'walls' => $walls];

    $maxCoord = 1;
    foreach ($walls as $w) {
        $maxCoord = max($maxCoord, $w['start'][0], $w['start'][1], $w['end'][0], $w['end'][1]);
    }
    $SNAP_TOL = max(150, $maxCoord * 0.05);

    $newWalls = json_decode(json_encode($walls), true);

    // Étape 1 : regroupement de nœuds ouverts proches
    $merged = [];
    foreach ($openNodes as $n) {
        $found = false;
        foreach ($merged as &$m) {
            if (dist($m['point'], $n['point']) <= $SNAP_TOL) {
                $m['point'] = [
                    ($m['point'][0] + $n['point'][0]) / 2,
                    ($m['point'][1] + $n['point'][1]) / 2,
                ];
                $m['keys'][] = $n['key'];
                $m['wallIds'] = array_merge($m['wallIds'], $n['walls'] ?? []);
                $found = true; break;
            }
        }
        unset($m);
        if (!$found) {
            $merged[] = ['point' => $n['point'], 'keys' => [$n['key']],
                         'wallIds' => $n['walls'] ?? []];
        }
    }

    // Étape 2 : projection sur segment le plus proche si pas déjà fusionné
    foreach ($merged as &$m) {
        if (count($m['keys']) > 1) continue;
        $pt = $m['point'];
        $bestDist = PHP_INT_MAX;
        $bestProj = null;
        foreach ($walls as $w) {
            if (in_array($w['id'], $m['wallIds'] ?? [], true)) continue;
            $proj = projectOnSegment($pt, $w['start'], $w['end']);
            if ($proj['distance'] < $bestDist && $proj['distance'] <= $SNAP_TOL) {
                $bestDist = $proj['distance'];
                $bestProj = $proj['point'];
            }
        }
        if ($bestProj !== null) $m['point'] = $bestProj;
    }
    unset($m);

    // Appliquer les nouveaux points
    foreach ($newWalls as &$w) {
        foreach (['start', 'end'] as $k) {
            $key = ptKey($w[$k]);
            foreach ($merged as $m) {
                if (in_array($key, $m['keys'], true)) {
                    $w[$k] = $m['point'];
                    break;
                }
            }
        }
    }
    unset($w);

    return ['success' => true, 'walls' => $newWalls];
}

function validatePerimeter(array $walls): array {
    $first = checkClosure($walls);
    if ($first['closed']) {
        return ['valid' => true, 'orderedWalls' => $first['ordered']];
    }

    if (($first['reason'] ?? '') !== 'PERIMETER_OPEN' || empty($first['openNodes'])) {
        return ['valid' => false, 'error' => $first['reason'] ?? 'INVALID',
                'gaps' => $first['gaps'] ?? [], 'gapCount' => count($first['gaps'] ?? []),
                'hint' => 'Structure non fermable.'];
    }

    $external = array_values(array_filter($walls, fn($w) => ($w['external'] ?? true) !== false));
    $snapped = trySnapGaps($first['openNodes'], $external);
    if (!$snapped['success']) {
        return ['valid' => false, 'error' => 'PERIMETER_OPEN',
                'gaps' => $first['gaps'], 'gapCount' => count($first['gaps']),
                'hint' => 'Snap impossible.'];
    }

    $merged = array_merge($snapped['walls'],
        array_filter($walls, fn($w) => ($w['external'] ?? true) === false));
    $second = checkClosure($merged);
    if ($second['closed']) {
        return ['valid' => true, 'orderedWalls' => $second['ordered']];
    }

    return ['valid' => false, 'error' => 'PERIMETER_STILL_OPEN_AFTER_SNAP',
            'gaps' => $second['gaps'], 'gapCount' => count($second['gaps']),
            'hint' => 'Snap insuffisant — recadre le plan.'];
}

/* =========================================================
 * 3. UTILITAIRES DE BOUCLE
 * ========================================================= */

function orderExternalLoop(array $walls): ?array {
    $remaining = array_values($walls);
    if (!$remaining) return null;
    $loop = [array_shift($remaining)];
    $startKey = ptKey($loop[0]['start']);
    while (count($remaining) > 0) {
        $last = end($loop);
        $endKey = ptKey($last['end']);
        $idx = null;
        foreach ($remaining as $i => $w) if (ptKey($w['start']) === $endKey) { $idx = $i; break; }
        if ($idx === null) {
            foreach ($remaining as $i => $w) {
                if (ptKey($w['end']) === $endKey) {
                    [$w['start'], $w['end']] = [$w['end'], $w['start']];
                    $remaining[$i] = $w; $idx = $i; break;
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
            if (segmentsIntersect($walls[$i]['start'], $walls[$i]['end'],
                                  $walls[$j]['start'], $walls[$j]['end'])) return true;
        }
    }
    return false;
}

/* =========================================================
 * 4. EXTRACTION RASTER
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
    $walls = markExternal($walls);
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

function markExternal(array $walls): array {
    if (!$walls) return $walls;
    $xs = []; $ys = [];
    foreach ($walls as $w) {
        $xs[] = $w['start'][0]; $xs[] = $w['end'][0];
        $ys[] = $w['start'][1]; $ys[] = $w['end'][1];
    }
    $minX = min($xs); $maxX = max($xs); $minY = min($ys); $maxY = max($ys);
    $margin = 40;
    foreach ($walls as &$w) {
        $isH = abs($w['start'][1] - $w['end'][1]) < 3;
        $near = $isH
            ? (abs($w['start'][1] - $minY) < $margin || abs($w['start'][1] - $maxY) < $margin)
            : (abs($w['start'][0] - $minX) < $margin || abs($w['start'][0] - $maxX) < $margin);
        $w['external'] = $near;
    }
    unset($w);
    return $walls;
}

/* =========================================================
 * 5. CALIBRATION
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
 * 6. DÉTECTION D'OUVERTURES
 * ========================================================= */

function extractOpenings(array $walls, string $imagePath, float $scale): array {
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

/* =========================================================
 * 7. MAPPING MUR → ÉLÉVATION
 * ========================================================= */

function assignOrientations(array $walls): array {
    return array_map(function ($w) {
        $dx = $w['end'][0] - $w['start'][0];
        $dy = $w['end'][1] - $w['start'][1];
        $w['orientation'] = abs($dx) > abs($dy) ? ($dy < 0 ? 'S' : 'N') : ($dx > 0 ? 'E' : 'W');
        return $w;
    }, $walls);
}
function orientationToFacade(string $o): string {
    return ['S' => 'front', 'N' => 'rear', 'E' => 'right', 'W' => 'left'][$o] ?? 'front';
}
function buildElevationMapping(array $walls): array {
    $oriented = assignOrientations($walls);
    $mapping = ['front' => [], 'rear' => [], 'left' => [], 'right' => []];
    foreach ($oriented as $w) $mapping[orientationToFacade($w['orientation'])][] = $w['id'];
    return ['mapping' => $mapping, 'walls' => $oriented];
}
function generateElevation(string $facade, array $walls, float $wallHeightMm): array {
    $facadeWalls = array_values(array_filter($walls, fn($w) => orientationToFacade($w['orientation']) === $facade));
    if (!$facadeWalls) return ['facade' => $facade, 'error' => 'NO_WALLS'];
    $xs = [];
    foreach ($facadeWalls as $w) {
        $axis = in_array($w['orientation'], ['N','S']) ? 0 : 1;
        $xs[] = $w['start'][$axis]; $xs[] = $w['end'][$axis];
    }
    $minX = min($xs); $maxX = max($xs);
    $openings = [];
    foreach ($facadeWalls as $w) {
        foreach ($w['openings'] as $o) {
            $openings[] = ['id' => $o['id'], 'type' => $o['type'],
                'x_mm' => $minX + $o['position_mm'], 'y_mm' => $o['sill_mm'],
                'w_mm' => $o['width_mm'], 'h_mm' => $o['height_mm']];
        }
    }
    return ['facade' => $facade,
        'bbox' => ['x' => $minX, 'y' => 0, 'w' => $maxX - $minX, 'h' => $wallHeightMm],
        'walls' => [['x_mm' => $minX, 'y_mm' => 0, 'w_mm' => $maxX - $minX, 'h_mm' => $wallHeightMm]],
        'openings' => $openings];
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
 * 8. TRAITEMENT
 * ========================================================= */

$result = null; $error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_FILES['plan']['tmp_name'])) {
    try {
        $tmp = $_FILES['plan']['tmp_name'];
        $refDist = (float)($_POST['reference_distance'] ?? 10000);
        $wallHeight = (float)($_POST['wall_height'] ?? 2500);

        $rawWalls = extractWallsFromImage($tmp);
        if (!$rawWalls) throw new RuntimeException('Aucun mur détecté');

        $scale = calibrate($rawWalls, $refDist);
        $wallsMm = array_map(function ($w) use ($scale) {
            $w['start'] = [$w['start'][0] * $scale, $w['start'][1] * $scale];
            $w['end']   = [$w['end'][0] * $scale, $w['end'][1] * $scale];
            return $w;
        }, $rawWalls);

        $validation = validatePerimeter($wallsMm);
        if (!$validation['valid']) {
            $gapList = '';
            if (isset($validation['gaps'])) {
                foreach ($validation['gaps'] as $g) {
                    $gapList .= sprintf("Wall#%d @ (%.0f,%.0f) deg=%d | ",
                        $g['walls'][0] ?? 0, $g['point'][0] ?? 0, $g['point'][1] ?? 0, $g['degree'] ?? 0);
                }
            }
            throw new RuntimeException('Validation échouée : ' . $validation['error']
                . ' — ' . ($validation['gapCount'] ?? '?') . ' nœuds ouverts'
                . ' — GAPS: ' . $gapList
                . ' — ' . ($validation['hint'] ?? ''));
        }

        $wallsWithOpenings = extractOpenings($wallsMm, $tmp, $scale);
        $mapping = buildElevationMapping($wallsWithOpenings);

        $elevations = [];
        foreach (['front','rear','left','right'] as $facade) {
            $elevations[$facade] = generateElevation($facade, $mapping['walls'], $wallHeight);
        }

        $neonPlan = ['neonplan' => [
            'version' => '1.4',
            'project' => ['id' => 'PRJ-' . date('YmdHis'),
                'name' => $_FILES['plan']['name'], 'units' => 'mm', 'scale' => $scale],
            'levels' => [['id' => 'L0', 'elevation_mm' => 0, 'height_mm' => $wallHeight,
                'walls' => $wallsWithOpenings]],
            'elevationMapping' => $mapping['mapping'],
            'elevations' => $elevations,
        ]];

        $result = ['walls' => $wallsWithOpenings, 'validation' => $validation,
                   'mapping' => $mapping, 'elevations' => $elevations,
                   'json' => $neonPlan, 'scale' => $scale,
                   'wallsDetected' => count($rawWalls)];
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>NeonPlan Architect v40 — PHP</title>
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
    #three-canvas { width: 100%; height: 500px; background: #0a0c10; border-radius: 8px; }
</style>
</head>
<body>

<h1>🏛️ NeonPlan Architect v40 — PHP</h1>
<p>Extraction par bandes → calibration → validation non-récursive → ouvertures → élévations SVG → 3D</p>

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
        <p>Murs détectés : <?= $result['wallsDetected'] ?> — Échelle : <?= round($result['scale'], 4) ?> mm/px</p>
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
            if (w.external === false) return;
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
        camera.position.set(15000, 10000, 15000);
        camera.lookAt(5000, 1250, 5000);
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
        (function animate(){ requestAnimationFrame(animate); renderer.render(scene, camera); })();
    </script>
<?php endif; ?>

</body>
</html>