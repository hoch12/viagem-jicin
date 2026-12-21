<?php

declare(strict_types=1);

namespace App\Repository;

use App\Database\Connection;
use PDO;

final class ParcelRepository
{
    private bool $hasRtree;

    public function __construct(private readonly PDO $pdo)
    {
        $this->hasRtree = Connection::hasRtree($pdo);
    }

    /**
     * Přehled katastrálních území pro oddálený pohled na celý okres Jičín.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getTerritoriesOverview(): array
    {
        $stmt = $this->pdo->query(<<<'SQL'
            SELECT
                ku_code,
                ku_name,
                parcel_count,
                ROUND(total_area_m2, 0) AS total_area_m2,
                center_lon,
                center_lat,
                min_lon,
                min_lat,
                max_lon,
                max_lat
            FROM cadastral_territories
            WHERE parcel_count > 0
            ORDER BY ku_name COLLATE NOCASE ASC
        SQL);

        return $stmt->fetchAll();
    }

    /**
     * Celkové statistiky databáze.
     *
     * @return array<string, mixed>
     */
    public function getStats(): array
    {
        $row = $this->pdo->query(<<<'SQL'
            SELECT
                COUNT(*) AS total_parcels,
                COUNT(DISTINCT ku_code) AS total_territories,
                COALESCE(ROUND(SUM(area_m2), 0), 0) AS total_area_m2,
                MIN(center_lon) AS min_lon,
                MIN(center_lat) AS min_lat,
                MAX(center_lon) AS max_lon,
                MAX(center_lat) AS max_lat
            FROM parcels
        SQL)->fetch();

        return $row ?: [
            'total_parcels' => 0,
            'total_territories' => 0,
            'total_area_m2' => 0,
            'min_lon' => 15.25,
            'min_lat' => 50.38,
            'max_lon' => 15.45,
            'max_lat' => 50.48,
        ];
    }

    /**
     * Vrátí GeoJSON FeatureCollection parcel v zadaném výřezu (bbox) s prostorovým indexem.
     *
     * @return array<string, mixed>
     */
    public function findInBbox(
        float $minLon,
        float $minLat,
        float $maxLon,
        float $maxLat,
        float $zoom,
        float $minArea = 0.0,
        string $type = 'all',
        int $kuCode = 0,
        int $limit = 4500
    ): array {
        $geomColumn = $zoom >= 15.0 ? 'p.geom_full' : 'p.geom_simple';

        $conditions = [];
        $params = [
            ':min_lon' => $minLon,
            ':max_lon' => $maxLon,
            ':min_lat' => $minLat,
            ':max_lat' => $maxLat,
            ':limit' => $limit,
        ];

        if ($minArea > 0) {
            $conditions[] = 'p.area_m2 >= :min_area';
            $params[':min_area'] = $minArea;
        }
        if ($type === 'pozemkova' || $type === 'stavebni') {
            $conditions[] = 'p.parcel_type = :parcel_type';
            $params[':parcel_type'] = $type;
        }
        if ($kuCode > 0) {
            $conditions[] = 'p.ku_code = :ku_code';
            $params[':ku_code'] = $kuCode;
        }

        $extraWhere = $conditions !== [] ? (' AND ' . implode(' AND ', $conditions)) : '';

        if ($this->hasRtree) {
            $sql = <<<SQL
                SELECT
                    p.id,
                    p.parcel_number,
                    p.parcel_type,
                    p.ku_code,
                    p.ku_name,
                    p.area_m2,
                    {$geomColumn} AS geom
                FROM parcels_rtree r
                INNER JOIN parcels p ON p.id = r.id
                WHERE r.max_lon >= :min_lon
                  AND r.min_lon <= :max_lon
                  AND r.max_lat >= :min_lat
                  AND r.min_lat <= :max_lat
                  {$extraWhere}
                LIMIT :limit
            SQL;
        } else {
            $sql = <<<SQL
                SELECT
                    p.id,
                    p.parcel_number,
                    p.parcel_type,
                    p.ku_code,
                    p.ku_name,
                    p.area_m2,
                    {$geomColumn} AS geom
                FROM parcels p
                WHERE p.max_lon >= :min_lon
                  AND p.min_lon <= :max_lon
                  AND p.max_lat >= :min_lat
                  AND p.min_lat <= :max_lat
                  {$extraWhere}
                LIMIT :limit
            SQL;
        }

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->execute();

        $features = [];
        while ($row = $stmt->fetch()) {
            $coords = json_decode((string) $row['geom'], true);
            if (!is_array($coords)) {
                continue;
            }
            $features[] = [
                'type' => 'Feature',
                'id' => (int) $row['id'],
                'properties' => [
                    'id' => (int) $row['id'],
                    'p' => (string) $row['parcel_number'],
                    't' => (string) $row['parcel_type'],
                    'kc' => (int) $row['ku_code'],
                    'k' => (string) $row['ku_name'],
                    'a' => (float) $row['area_m2'],
                ],
                'geometry' => [
                    'type' => 'Polygon',
                    'coordinates' => $coords,
                ],
            ];
        }

        return [
            'type' => 'FeatureCollection',
            'truncated' => count($features) >= $limit,
            'count' => count($features),
            'features' => $features,
        ];
    }

    /**
     * Detail konkrétní parcely po kliknutí.
     *
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT
                id,
                inspire_id,
                national_ref,
                parcel_number,
                parcel_type,
                ku_code,
                ku_name,
                area_m2,
                perimeter_m,
                center_lon,
                center_lat,
                min_lon,
                min_lat,
                max_lon,
                max_lat,
                geom_full,
                valid_from
            FROM parcels
            WHERE id = :id
            LIMIT 1
        SQL);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();

        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }

        $row['id'] = (int) $row['id'];
        $row['ku_code'] = (int) $row['ku_code'];
        $row['area_m2'] = (float) $row['area_m2'];
        $row['perimeter_m'] = (float) $row['perimeter_m'];
        $row['center_lon'] = (float) $row['center_lon'];
        $row['center_lat'] = (float) $row['center_lat'];
        $row['geometry'] = [
            'type' => 'Polygon',
            'coordinates' => json_decode((string) $row['geom_full'], true),
        ];
        unset($row['geom_full']);

        return $row;
    }

    /**
     * Fulltextové / prefixové vyhledávání parcely podle čísla nebo názvu k.ú.
     *
     * @return array<int, array<string, mixed>>
     */
    public function search(string $query, int $limit = 15): array
    {
        $q = trim($query);
        if ($q === '') {
            return [];
        }

        // Rozdělení dotazu typu "Jičín 1234/5" nebo "1234/5 Jičín"
        $tokens = preg_split('/\s+/', $q) ?: [$q];
        $parcelPart = null;
        $kuParts = [];

        foreach ($tokens as $tok) {
            if (preg_match('/^(st\.)?\d+/i', $tok)) {
                $parcelPart = $tok;
            } else {
                $kuParts[] = $tok;
            }
        }

        if ($parcelPart !== null && $kuParts !== []) {
            $kuLike = '%' . implode('%', $kuParts) . '%';
            $stmt = $this->pdo->prepare(<<<'SQL'
                SELECT id, parcel_number, parcel_type, ku_code, ku_name, area_m2, center_lon, center_lat
                FROM parcels
                WHERE parcel_number LIKE :pnum
                  AND ku_name LIKE :kuname
                ORDER BY CASE WHEN parcel_number = :exact THEN 0 ELSE 1 END, LENGTH(parcel_number) ASC
                LIMIT :limit
            SQL);
            $stmt->bindValue(':pnum', $parcelPart . '%');
            $stmt->bindValue(':kuname', $kuLike);
            $stmt->bindValue(':exact', $parcelPart);
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll();
        }

        if ($parcelPart !== null) {
            $stmt = $this->pdo->prepare(<<<'SQL'
                SELECT id, parcel_number, parcel_type, ku_code, ku_name, area_m2, center_lon, center_lat
                FROM parcels
                WHERE parcel_number LIKE :pnum
                ORDER BY CASE WHEN parcel_number = :exact THEN 0 ELSE 1 END, LENGTH(parcel_number) ASC
                LIMIT :limit
            SQL);
            $stmt->bindValue(':pnum', $parcelPart . '%');
            $stmt->bindValue(':exact', $parcelPart);
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll();
        }

        $stmt = $this->pdo->prepare(<<<'SQL'
            SELECT id, parcel_number, parcel_type, ku_code, ku_name, area_m2, center_lon, center_lat
            FROM parcels
            WHERE ku_name LIKE :kuname
            ORDER BY area_m2 DESC
            LIMIT :limit
        SQL);
        $stmt->bindValue(':kuname', '%' . $q . '%');
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }
}
