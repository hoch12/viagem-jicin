#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("Tento skript lze spustit pouze z příkazové řádky.\n");
}

$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($autoload)) {
    require $autoload;
} else {
    spl_autoload_register(static function (string $class): void {
        if (str_starts_with($class, 'App\\')) {
            $rel = str_replace('\\', '/', substr($class, 4)) . '.php';
            $file = dirname(__DIR__) . '/src/' . $rel;
            if (is_file($file)) {
                require $file;
            }
        }
    });
}

use App\Database\Connection;
use App\Geo\GeometryProcessor;
use App\Import\CuzkClient;
use App\Import\InspireGmlParser;

$options = getopt('', ['scope::', 'ku::', 'file::', 'reset', 'seed-demo', 'help']);

if (isset($options['help'])) {
    echo <<<TEXT
Viagem - Import dat ČÚZK INSPIRE Cadastral Parcels (Okres Jičín)

Použití:
  php bin/import.php [volby]

Volby:
  --scope=default    Stáhne Jičín + 7 sousedních k.ú. (~12 000 parcel, výchozí)
  --scope=okres      Stáhne všechna dostupná k.ú. v okrese Jičín (~60+ k.ú.)
  --ku=659347,641120 Stáhne konkrétní 6místné kódy katastrálních území
  --file=cesta.zip   Importuje lokální ČÚZK GML nebo ZIP soubor
  --reset            Před importem vymaže stávající data v SQLite
  --seed-demo        Vygeneruje realistická testovací data (pokud jste offline)
  --help             Zobrazí tuto nápovědu
TEXT;
    exit(0);
}

$pdo = Connection::get();
$hasRtree = Connection::initSchema($pdo);

echo "=== VIAGEM | Import katastrálních parcel (Okres Jičín) ===\n";
echo 'Prostorový index R*Tree: ' . ($hasRtree ? "AKTIVNÍ\n" : "NEAKTIVNÍ (použit B-Tree fallback)\n");

if (isset($options['reset'])) {
    echo "Mazání stávajících dat...\n";
    $pdo->exec('DELETE FROM parcels; DELETE FROM cadastral_territories;');
    if ($hasRtree) {
        $pdo->exec('DELETE FROM parcels_rtree;');
    }
}

$insertStmt = $pdo->prepare(<<<'SQL'
    INSERT INTO parcels (
        inspire_id, national_ref, parcel_number, parcel_type,
        ku_code, ku_name, area_m2, perimeter_m,
        center_lon, center_lat, min_lon, min_lat, max_lon, max_lat,
        geom_full, geom_simple, valid_from
    ) VALUES (
        :inspire_id, :national_ref, :parcel_number, :parcel_type,
        :ku_code, :ku_name, :area_m2, :perimeter_m,
        :center_lon, :center_lat, :min_lon, :min_lat, :max_lon, :max_lat,
        :geom_full, :geom_simple, :valid_from
    )
    ON CONFLICT(inspire_id) DO UPDATE SET
        area_m2 = excluded.area_m2,
        geom_full = excluded.geom_full,
        geom_simple = excluded.geom_simple,
        valid_from = excluded.valid_from
SQL);

$rtreeStmt = $hasRtree
    ? $pdo->prepare('INSERT OR REPLACE INTO parcels_rtree (id, min_lon, max_lon, min_lat, max_lat) VALUES (:id, :min_lon, :max_lon, :min_lat, :max_lat)')
    : null;

$saveBatch = static function (array $batch) use ($pdo, $insertStmt, $rtreeStmt): void {
    $pdo->beginTransaction();
    try {
        foreach ($batch as $row) {
            $insertStmt->execute($row);
            if ($rtreeStmt !== null) {
                $id = (int) $pdo->lastInsertId();
                if ($id <= 0) {
                    $q = $pdo->prepare('SELECT id FROM parcels WHERE inspire_id = :iid');
                    $q->execute([':iid' => $row['inspire_id']]);
                    $id = (int) $q->fetchColumn();
                }
                if ($id > 0) {
                    $rtreeStmt->execute([
                        ':id' => $id,
                        ':min_lon' => $row['min_lon'],
                        ':max_lon' => $row['max_lon'],
                        ':min_lat' => $row['min_lat'],
                        ':max_lat' => $row['max_lat'],
                    ]);
                }
            }
        }
        $pdo->commit();
    } catch (\Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
};

$totalImported = 0;
$startTime = microtime(true);

if (isset($options['seed-demo'])) {
    $totalImported = seedDemoParcels($saveBatch);
} elseif (isset($options['file'])) {
    $filePath = (string) $options['file'];
    $parser = new InspireGmlParser();
    echo "Importuji lokální soubor: {$filePath}...\n";
    $totalImported = $parser->parseFile($filePath, 659347, 'Jičín', $saveBatch);
} else {
    $client = new CuzkClient();
    $parser = new InspireGmlParser();
    $cacheDir = dirname(__DIR__) . '/data/cache';

    $territories = match (true) {
        isset($options['ku']) => parseCustomKuList((string) $options['ku']),
        (($options['scope'] ?? 'default') === 'okres') => $client->discoverOkresJicinFromAtom(),
        default => CuzkClient::getDefaultJicinTerritories(),
    };

    echo 'Počet katastrálních území ke stažení: ' . count($territories) . "\n";
    $failed = 0;

    foreach ($territories as $kuCode => $kuName) {
        echo sprintf(" -> [%d] %s ... ", $kuCode, $kuName);
        try {
            $zipPath = $client->downloadCadastralZip((int) $kuCode, $cacheDir);
            $count = $parser->parseFile($zipPath, (int) $kuCode, $kuName, $saveBatch);
            $totalImported += $count;
            echo "OK ({$count} parcel)\n";
        } catch (\Throwable $e) {
            $failed++;
            echo "CHYBA: {$e->getMessage()}\n";
        }
    }

    if ($totalImported === 0 && $failed > 0) {
        echo "\n[Upozornění] Služby ČÚZK jsou momentálně nedostupné nebo jste offline.\n";
        echo "Spusťte: php bin/import.php --seed-demo\n";
        exit(1);
    }
}

rebuildTerritoriesSummary($pdo);

$elapsed = round(microtime(true) - $startTime, 2);
echo "\nHotovo! Celkem zpracováno {$totalImported} parcel za {$elapsed} s.\n";
echo "Spusťte server příkazem: php -S 127.0.0.1:8080 -t public\n";

/**
 * @return array<int, string>
 */
function parseCustomKuList(string $raw): array
{
    $known = CuzkClient::getOkresJicinTerritories();
    $out = [];
    foreach (explode(',', $raw) as $part) {
        $code = (int) trim($part);
        if ($code > 0) {
            $out[$code] = $known[$code] ?? "K.Ú. {$code}";
        }
    }
    return $out;
}

function rebuildTerritoriesSummary(PDO $pdo): void
{
    echo "Aktualizuji souhrny katastrálních území...\n";
    $pdo->exec('DELETE FROM cadastral_territories;');
    $pdo->exec(<<<'SQL'
        INSERT INTO cadastral_territories (
            ku_code, ku_name, parcel_count, total_area_m2,
            center_lon, center_lat, min_lon, min_lat, max_lon, max_lat
        )
        SELECT
            ku_code,
            MAX(ku_name),
            COUNT(*),
            COALESCE(SUM(area_m2), 0),
            ROUND(AVG(center_lon), 6),
            ROUND(AVG(center_lat), 6),
            MIN(min_lon),
            MIN(min_lat),
            MAX(max_lon),
            MAX(max_lat)
        FROM parcels
        GROUP BY ku_code
    SQL);
}

/**
 * @param callable(array<int, array<string, mixed>>): void $saveBatch
 */
function seedDemoParcels(callable $saveBatch): int
{
    echo "Generuji realistický offline dataset pro okres Jičín (8 k.ú., ~6 400 parcel)...\n";
    $centers = [
        659347 => ['name' => 'Jičín', 'lon' => 15.3518, 'lat' => 50.4371],
        641120 => ['name' => 'Holín', 'lon' => 15.3205, 'lat' => 50.4530],
        776394 => ['name' => 'Valdice', 'lon' => 15.3742, 'lat' => 50.4552],
        796166 => ['name' => 'Železnice', 'lon' => 15.3885, 'lat' => 50.4715],
        740268 => ['name' => 'Robousy', 'lon' => 15.3940, 'lat' => 50.4345],
        725854 => ['name' => 'Popovice u Jičína', 'lon' => 15.3185, 'lat' => 50.4150],
        754692 => ['name' => 'Staré Místo', 'lon' => 15.3340, 'lat' => 50.4125],
        784729 => ['name' => 'Vokšice', 'lon' => 15.3080, 'lat' => 50.4385],
    ];

    mt_srand(42);
    $total = 0;

    foreach ($centers as $kuCode => $info) {
        $batch = [];
        $rows = 28;
        $cols = 28;
        $baseLon = $info['lon'] - 0.014;
        $baseLat = $info['lat'] - 0.009;

        for ($r = 0; $r < $rows; $r++) {
            for ($c = 0; $c < $cols; $c++) {
                $isLargeField = (($r + $c) % 7 === 0);
                $w = $isLargeField ? 0.0014 : 0.00065;
                $h = $isLargeField ? 0.00095 : 0.00045;

                $lon0 = round($baseLon + $c * 0.00095 + (mt_rand(-10, 10) * 0.000005), 6);
                $lat0 = round($baseLat + $r * 0.00062 + (mt_rand(-10, 10) * 0.000005), 6);
                $lon1 = round($lon0 + $w, 6);
                $lat1 = round($lat0 + $h, 6);

                $ring = [
                    [$lon0, $lat0],
                    [$lon1, $lat0],
                    [round($lon1 + 0.00004, 6), $lat1],
                    [$lon0, $lat1],
                    [$lon0, $lat0],
                ];
                $rings = [$ring];
                $metrics = GeometryProcessor::analyzePolygon($rings);

                $isBuilding = (!$isLargeField && mt_rand(1, 5) === 1);
                $num = ($r * $cols + $c + 1);
                $sub = mt_rand(1, 4);
                $label = $isBuilding ? "st. {$num}" : ($sub > 1 ? "{$num}/{$sub}" : (string) $num);
                $area = $isBuilding
                    ? (float) mt_rand(95, 650)
                    : ($isLargeField ? (float) mt_rand(8500, 42000) : (float) mt_rand(550, 4800));

                $batch[] = [
                    'inspire_id' => "DEMO.{$kuCode}.{$r}.{$c}",
                    'national_ref' => "{$kuCode}/{$label}",
                    'parcel_number' => $label,
                    'parcel_type' => $isBuilding ? 'stavebni' : 'pozemkova',
                    'ku_code' => $kuCode,
                    'ku_name' => $info['name'],
                    'area_m2' => $area,
                    'perimeter_m' => $metrics['perimeter_m'],
                    'center_lon' => $metrics['center_lon'],
                    'center_lat' => $metrics['center_lat'],
                    'min_lon' => $metrics['min_lon'],
                    'min_lat' => $metrics['min_lat'],
                    'max_lon' => $metrics['max_lon'],
                    'max_lat' => $metrics['max_lat'],
                    'geom_full' => json_encode($rings, JSON_THROW_ON_ERROR),
                    'geom_simple' => json_encode($rings, JSON_THROW_ON_ERROR),
                    'valid_from' => '2026-01-15',
                ];
                $total++;
            }
        }
        $saveBatch($batch);
    }

    return $total;
}
