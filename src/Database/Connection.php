<?php

declare(strict_types=1);

namespace App\Database;

use PDO;

final class Connection
{
    private static ?PDO $instance = null;

    public static function get(?string $dbPath = null): PDO
    {
        if (self::$instance !== null) {
            return self::$instance;
        }

        $path = $dbPath ?? dirname(__DIR__, 2) . '/data/parcels.sqlite';
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        $pdo->exec('PRAGMA journal_mode = WAL;');
        $pdo->exec('PRAGMA synchronous = NORMAL;');
        $pdo->exec('PRAGMA temp_store = MEMORY;');
        $pdo->exec('PRAGMA cache_size = -64000;');

        self::$instance = $pdo;
        return $pdo;
    }

    public static function initSchema(PDO $pdo): bool
    {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS cadastral_territories (
                ku_code INTEGER PRIMARY KEY,
                ku_name TEXT NOT NULL,
                parcel_count INTEGER NOT NULL DEFAULT 0,
                total_area_m2 REAL NOT NULL DEFAULT 0,
                center_lon REAL NOT NULL,
                center_lat REAL NOT NULL,
                min_lon REAL NOT NULL,
                min_lat REAL NOT NULL,
                max_lon REAL NOT NULL,
                max_lat REAL NOT NULL
            );

            CREATE TABLE IF NOT EXISTS parcels (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                inspire_id TEXT UNIQUE,
                national_ref TEXT,
                parcel_number TEXT NOT NULL,
                parcel_type TEXT NOT NULL DEFAULT 'pozemkova',
                ku_code INTEGER NOT NULL,
                ku_name TEXT NOT NULL,
                area_m2 REAL NOT NULL DEFAULT 0,
                perimeter_m REAL NOT NULL DEFAULT 0,
                center_lon REAL NOT NULL,
                center_lat REAL NOT NULL,
                min_lon REAL NOT NULL,
                min_lat REAL NOT NULL,
                max_lon REAL NOT NULL,
                max_lat REAL NOT NULL,
                geom_full TEXT NOT NULL,
                geom_simple TEXT NOT NULL,
                valid_from TEXT
            );

            CREATE INDEX IF NOT EXISTS idx_parcels_bbox ON parcels (min_lon, max_lon, min_lat, max_lat);
            CREATE INDEX IF NOT EXISTS idx_parcels_ku_num ON parcels (ku_code, parcel_number);
            CREATE INDEX IF NOT EXISTS idx_parcels_num ON parcels (parcel_number);
            CREATE INDEX IF NOT EXISTS idx_parcels_area ON parcels (area_m2);
        SQL);

        return self::ensureRtree($pdo);
    }

    public static function ensureRtree(PDO $pdo): bool
    {
        try {
            $pdo->exec(<<<'SQL'
                CREATE VIRTUAL TABLE IF NOT EXISTS parcels_rtree USING rtree(
                    id,
                    min_lon,
                    max_lon,
                    min_lat,
                    max_lat
                );
            SQL);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function hasRtree(PDO $pdo): bool
    {
        $stmt = $pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'parcels_rtree'");
        return (bool) $stmt->fetchColumn();
    }
}
