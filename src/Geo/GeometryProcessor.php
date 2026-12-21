<?php

declare(strict_types=1);

namespace App\Geo;

final class GeometryProcessor
{
    /**
     * Vypočítá bbox, centroid a orientační obvod v metrech z WGS84 polygonu.
     *
     * @param array<int, array<int, array{0: float, 1: float}>> $rings
     * @return array{
     *     min_lon: float,
     *     min_lat: float,
     *     max_lon: float,
     *     max_lat: float,
     *     center_lon: float,
     *     center_lat: float,
     *     perimeter_m: float
     * }
     */
    public static function analyzePolygon(array $rings): array
    {
        $exterior = $rings[0] ?? [];
        $minLon = 180.0;
        $maxLon = -180.0;
        $minLat = 90.0;
        $maxLat = -90.0;
        $sumLon = 0.0;
        $sumLat = 0.0;
        $count = 0;
        $perimeter = 0.0;

        $totalPts = count($exterior);
        for ($i = 0; $i < $totalPts; $i++) {
            [$lon, $lat] = $exterior[$i];
            if ($lon < $minLon) {
                $minLon = $lon;
            }
            if ($lon > $maxLon) {
                $maxLon = $lon;
            }
            if ($lat < $minLat) {
                $minLat = $lat;
            }
            if ($lat > $maxLat) {
                $maxLat = $lat;
            }

            if ($i < $totalPts - 1) {
                $sumLon += $lon;
                $sumLat += $lat;
                $count++;
                [$nextLon, $nextLat] = $exterior[$i + 1];
                $perimeter += self::haversineMeters($lat, $lon, $nextLat, $nextLon);
            }
        }

        $centerLon = $count > 0 ? round($sumLon / $count, 6) : round(($minLon + $maxLon) / 2.0, 6);
        $centerLat = $count > 0 ? round($sumLat / $count, 6) : round(($minLat + $maxLat) / 2.0, 6);

        return [
            'min_lon' => $minLon,
            'min_lat' => $minLat,
            'max_lon' => $maxLon,
            'max_lat' => $maxLat,
            'center_lon' => $centerLon,
            'center_lat' => $centerLat,
            'perimeter_m' => round($perimeter, 1),
        ];
    }

    /**
     * Zjednoduší kruhy polygonu algoritmem Ramer-Douglas-Peucker.
     *
     * @param array<int, array<int, array{0: float, 1: float}>> $rings
     * @return array<int, array<int, array{0: float, 1: float}>>
     */
    public static function simplifyRings(array $rings, float $epsilon = 0.000018): array
    {
        $result = [];
        foreach ($rings as $ring) {
            if (count($ring) <= 6) {
                $result[] = $ring;
                continue;
            }
            $simplified = self::douglasPeucker($ring, $epsilon);
            if (count($simplified) >= 4) {
                if ($simplified[0] !== $simplified[count($simplified) - 1]) {
                    $simplified[] = $simplified[0];
                }
                $result[] = $simplified;
            } else {
                $result[] = $ring;
            }
        }
        return $result;
    }

    /**
     * @param array<int, array{0: float, 1: float}> $points
     * @return array<int, array{0: float, 1: float}>
     */
    private static function douglasPeucker(array $points, float $epsilon): array
    {
        $end = count($points) - 1;
        if ($end < 2) {
            return $points;
        }

        $maxDist = 0.0;
        $index = 0;

        for ($i = 1; $i < $end; $i++) {
            $dist = self::perpendicularDistance($points[$i], $points[0], $points[$end]);
            if ($dist > $maxDist) {
                $maxDist = $dist;
                $index = $i;
            }
        }

        if ($maxDist > $epsilon) {
            $left = self::douglasPeucker(array_slice($points, 0, $index + 1), $epsilon);
            $right = self::douglasPeucker(array_slice($points, $index), $epsilon);
            array_pop($left);
            return array_merge($left, $right);
        }

        return [$points[0], $points[$end]];
    }

    /**
     * @param array{0: float, 1: float} $pt
     * @param array{0: float, 1: float} $lineStart
     * @param array{0: float, 1: float} $lineEnd
     */
    private static function perpendicularDistance(array $pt, array $lineStart, array $lineEnd): float
    {
        $dx = $lineEnd[0] - $lineStart[0];
        $dy = $lineEnd[1] - $lineStart[1];
        $mag = hypot($dx, $dy);
        if ($mag < 1e-12) {
            return hypot($pt[0] - $lineStart[0], $pt[1] - $lineStart[1]);
        }
        return abs($dy * $pt[0] - $dx * $pt[1] + $lineEnd[0] * $lineStart[1] - $lineEnd[1] * $lineStart[0]) / $mag;
    }

    private static function haversineMeters(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $r = 6371000.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2.0) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2.0) ** 2;
        return 2.0 * $r * asin(min(1.0, sqrt($a)));
    }
}
