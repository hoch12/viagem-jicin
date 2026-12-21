<?php

declare(strict_types=1);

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

use App\Controller\ApiController;
use App\Database\Connection;
use App\Repository\ParcelRepository;

$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

// Statické soubory při běhu přes vestavěný PHP server
if (PHP_SAPI === 'cli-server') {
    $staticFile = __DIR__ . $uriPath;
    if ($uriPath !== '/' && is_file($staticFile)) {
        return false;
    }
}

// API endpointy (s GZIP kompresí GeoJSON odpovědí)
if (str_starts_with($uriPath, '/api/')) {
    if (extension_loaded('zlib') && !ini_get('zlib.output_compression')) {
        ob_start('ob_gzhandler');
    }
    $pdo = Connection::get();
    Connection::initSchema($pdo);
    $controller = new ApiController(new ParcelRepository($pdo));
    $controller->handle($uriPath);
    exit;
}

header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="cs">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Viagem | Katastrální mapa parcel – Okres Jičín</title>
    <link rel="stylesheet" href="https://unpkg.com/maplibre-gl@4.7.1/dist/maplibre-gl.css">
    <link rel="stylesheet" href="/assets/app.css">
</head>

<body>
    <div id="map"></div>

    <!-- Horní ovládací lišta -->
    <aside class="control-panel">
        <div class="brand-header">
            <span class="brand-badge">VIAGEM</span>
            <div>
                <h1>Katastrální mapa parcel</h1>
                <p class="subtitle">Okres Jičín • Otevřená data ČÚZK</p>
            </div>
        </div>

        <div class="search-box">
            <input type="search" id="search-input" placeholder="Hledat parcelu (např. Jičín 1234/5 nebo 659347)..."
                autocomplete="off">
            <div id="search-results" class="search-results hidden"></div>
        </div>

        <div class="filters-grid">
            <label class="field">
                <span>Katastrální území</span>
                <select id="filter-ku">
                    <option value="0">Všechna načtená k.ú.</option>
                </select>
            </label>

            <label class="field">
                <span>Typ parcely</span>
                <select id="filter-type">
                    <option value="all">Všechny typy</option>
                    <option value="pozemkova">Pozemková</option>
                    <option value="stavebni">Stavební</option>
                </select>
            </label>

            <label class="field">
                <span>Minimální výměra</span>
                <select id="filter-area">
                    <option value="0">Bez omezení</option>
                    <option value="1000">Nad 1 000 m²</option>
                    <option value="5000">Nad 5 000 m² (0,5 ha)</option>
                    <option value="10000">Nad 10 000 m² (1 ha)</option>
                    <option value="50000">Nad 50 000 m² (5 ha)</option>
                </select>
            </label>

            <label class="field">
                <span>Mapový podklad</span>
                <select id="basemap-select">
                    <option value="osm">OpenStreetMap</option>
                    <option value="orto">ČÚZK Ortofoto (letecká)</option>
                </select>
            </label>
        </div>

        <div class="status-bar">
            <span id="status-mode" class="pill pill-info">Načítám...</span>
            <span id="status-metrics" class="metrics-text"></span>
        </div>

        <div id="empty-db-banner" class="alert-banner hidden">
            <strong>Databáze parcel je prázdná.</strong>
            Spusťte v terminálu <code>php bin/import.php</code> (nebo <code>php bin/import.php --seed-demo</code>) a
            obnovte stránku.
        </div>
    </aside>

    <!-- Pravý panel detailu parcely a výkupního výběru -->
    <aside id="detail-drawer" class="detail-drawer hidden">
        <div class="drawer-header">
            <div>
                <span id="detail-type-badge" class="pill">Pozemková</span>
                <h2 id="detail-title">Parcela —</h2>
            </div>
            <button id="detail-close" class="icon-btn" title="Zavřít detail">&times;</button>
        </div>

        <div id="detail-body" class="drawer-body">
            <dl class="specs-list">
                <div>
                    <dt>Katastrální území</dt>
                    <dd id="detail-ku">—</dd>
                </div>
                <div>
                    <dt>Výměra</dt>
                    <dd id="detail-area">—</dd>
                </div>
                <div>
                    <dt>Orientační obvod</dt>
                    <dd id="detail-perimeter">—</dd>
                </div>
                <div>
                    <dt>Kód parcely (ČÚZK)</dt>
                    <dd id="detail-ref">—</dd>
                </div>
                <div>
                    <dt>Souřadnice středu (WGS84)</dt>
                    <dd id="detail-coords">—</dd>
                </div>
                <div>
                    <dt>Poslední změna v ISKN</dt>
                    <dd id="detail-valid">—</dd>
                </div>
            </dl>

            <div class="drawer-actions">
                <button id="btn-toggle-basket" class="btn btn-primary">
                    + Přidat do výběru k výkupu
                </button>
                <a id="btn-cuzk-link" class="btn btn-secondary" href="https://nahlizenidokn.cuzk.gov.cz/"
                    target="_blank" rel="noopener noreferrer">
                    Ověřit vlastníka v Nahlížení do KN ↗
                </a>
                <button id="btn-copy-info" class="btn btn-ghost">
                    Zkopírovat identifikaci parcely
                </button>
            </div>
        </div>

        <!-- Výkupní košík (Shift+klik na mapě nebo tlačítko výše) -->
        <div class="basket-section">
            <div class="basket-header">
                <h3>Výběr k výkupu (<span id="basket-count">0</span>)</h3>
                <button id="btn-clear-basket" class="link-btn">Vymazat</button>
            </div>
            <p class="hint-text">Tip: Držte <kbd>Shift</kbd> a klikejte na parcely pro rychlý hromadný výběr.</p>

            <div id="basket-list" class="basket-list"></div>

            <div id="basket-summary" class="basket-summary hidden">
                <div class="summary-row">
                    <span>Celková výměra:</span>
                    <strong id="basket-total-area">0 m²</strong>
                </div>
                <div class="summary-row price-row">
                    <label for="price-per-m2">Orientační cena (Kč/m²):</label>
                    <input type="number" id="price-per-m2" value="45" min="0" step="5">
                </div>
                <div class="summary-row total-price">
                    <span>Odhad kupní ceny:</span>
                    <strong id="basket-total-price">0 Kč</strong>
                </div>
                <button id="btn-export-csv" class="btn btn-primary btn-sm">
                    Exportovat výběr do CSV (Excel)
                </button>
            </div>
        </div>
    </aside>

    <!-- Legenda -->
    <div class="map-legend">
        <div class="legend-item"><span class="swatch swatch-small"></span> Pozemková (&lt; 5 000 m²)</div>
        <div class="legend-item"><span class="swatch swatch-large"></span> Pozemková (&ge; 5 000 m²)</div>
        <div class="legend-item"><span class="swatch swatch-building"></span> Stavební parcela</div>
        <div class="legend-item"><span class="swatch swatch-selected"></span> Vybraná / ve výběru</div>
    </div>

    <script src="https://unpkg.com/maplibre-gl@4.7.1/dist/maplibre-gl.js"></script>
    <script src="/assets/app.js"></script>
</body>

</html>
