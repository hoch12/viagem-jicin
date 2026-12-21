<?php

declare(strict_types=1);

namespace App\Geo;

/**
 * Přesný převod souřadnic mezi S-JTSK (EPSG:5514, Křovákovo zobrazení)
 * a WGS84 (EPSG:4326) pomocí 7-prvkové Helmertovy transformace.
 */
final class SjtskConverter
{
    private const BESSEL_A = 6377397.155;
    private const BESSEL_F = 1.0 / 299.1528128;

    private const WGS84_A = 6378137.0;
    private const WGS84_F = 1.0 / 298.257223563;

    // Parametry Křovákova zobrazení
    private const N = 0.97992470462083;
    private const RHO_0 = 1298039.0046;
    private const S_0 = 1.370083462815552;         // 78°30'00" (základní rovnoběžka)
    private const Z_0 = 0.528627763018432;         // 30°17'17.3031" (90° - U_0)
    private const ALPHA = 1.000597498371542;
    private const K = 1.003419163966575;
    private const L0_GREENWICH = 0.433423430911925; // 24°50' E od Greenwiche

    // Helmertova transformace Bessel -> WGS84
    private const DX = 570.8;
    private const DY = 85.7;
    private const DZ = 462.8;
    private const WX = 4.998 / 206264.806247096;
    private const WY = 1.587 / 206264.806247096;
    private const WZ = 5.261 / 206264.806247096;
    private const M = 3.56e-6;

    /**
     * @return array{0: float, 1: float} [lon, lat]
     */
    public static function toWgs84(float $coord1, float $coord2): array
    {
        $a1 = abs($coord1);
        $a2 = abs($coord2);

        if ($a1 < $a2) {
            $y = $a1;
            $x = $a2;
        } else {
            $x = $a1;
            $y = $a2;
        }

        $e2Bessel = 2.0 * self::BESSEL_F - self::BESSEL_F * self::BESSEL_F;
        $eBessel = sqrt($e2Bessel);

        // 1. Rovinné (X, Y) -> šikmé sférické (S, D)
        $rho = hypot($x, $y);
        $eps = atan2($y, $x);
        $d = $eps / self::N;
        $s = 2.0 * atan((self::RHO_0 / $rho) ** (1.0 / self::N) * tan(M_PI_4 + self::S_0 / 2.0)) - M_PI_2;

        // 2. Šikmé sférické (S, D) -> konformní koule (U, dV)
        $sinU = sin($s) * cos(self::Z_0) - cos($s) * sin(self::Z_0) * cos($d);
        $sinU = max(-1.0, min(1.0, $sinU));
        $u = asin($sinU);

        $sinDv = (cos($s) * sin($d)) / cos($u);
        $sinDv = max(-1.0, min(1.0, $sinDv));
        $dv = asin($sinDv);

        // 3. Konformní koule -> Besselův elipsoid (B, L)
        $lonBessel = self::L0_GREENWICH - $dv / self::ALPHA;

        $latBessel = $u;
        $target = (tan($u / 2.0 + M_PI_4) / self::K) ** (1.0 / self::ALPHA);
        for ($i = 0; $i < 6; $i++) {
            $eSinB = $eBessel * sin($latBessel);
            $factor = ((1.0 + $eSinB) / (1.0 - $eSinB)) ** ($eBessel / 2.0);
            $latBessel = 2.0 * atan($target * $factor) - M_PI_2;
        }

        // 4. Bessel -> kartézské (Xb, Yb, Zb)
        $h = 250.0;
        $sinB = sin($latBessel);
        $cosB = cos($latBessel);
        $sinL = sin($lonBessel);
        $cosL = cos($lonBessel);

        $nBessel = self::BESSEL_A / sqrt(1.0 - $e2Bessel * $sinB * $sinB);
        $xb = ($nBessel + $h) * $cosB * $cosL;
        $yb = ($nBessel + $h) * $cosB * $sinL;
        $zb = ($nBessel * (1.0 - $e2Bessel) + $h) * $sinB;

        // 5. Helmertova transformace -> WGS84
        $scale = 1.0 + self::M;
        $xw = self::DX + $scale * ($xb - self::WZ * $yb + self::WY * $zb);
        $yw = self::DY + $scale * (self::WZ * $xb + $yb - self::WX * $zb);
        $zw = self::DZ + $scale * (-self::WY * $xb + self::WX * $yb + $zb);

        // 6. Kartézské WGS84 -> zeměpisné (lon, lat)
        $e2Wgs = 2.0 * self::WGS84_F - self::WGS84_F * self::WGS84_F;
        $p = hypot($xw, $yw);
        $lonWgs = atan2($yw, $xw);

        $latWgs = atan2($zw, $p * (1.0 - $e2Wgs));
        for ($i = 0; $i < 5; $i++) {
            $sinLat = sin($latWgs);
            $nWgs = self::WGS84_A / sqrt(1.0 - $e2Wgs * $sinLat * $sinLat);
            $latWgs = atan2($zw + $e2Wgs * $nWgs * $sinLat, $p);
        }

        return [
            round(rad2deg($lonWgs), 7),
            round(rad2deg($latWgs), 7),
        ];
    }
}

