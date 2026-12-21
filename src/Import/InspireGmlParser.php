<?php

declare(strict_types=1);

namespace App\Import;

use App\Geo\GeometryProcessor;
use App\Geo\SjtskConverter;
use DOMDocument;
use DOMXPath;
use RuntimeException;
use XMLReader;
use ZipArchive;

final class InspireGmlParser
{
    /**
     * Streamově parsuje ZIP nebo GML soubor ČÚZK INSPIRE CadastralParcels
     * a předává zpracované parcely po dávkách callbacku.
     *
     * @param callable(array<int, array<string, mixed>>): void $onBatch
     */
    public function parseFile(string $filePath, int $fallbackKuCode, string $fallbackKuName, callable $onBatch, int $batchSize = 500): int
    {
        $gmlPath = $filePath;
        $tempDir = null;

        if (strtolower(pathinfo($filePath, PATHINFO_EXTENSION)) === 'zip') {
            $zip = new ZipArchive();
            if ($zip->open($filePath) !== true) {
                throw new RuntimeException("Nelze otevřít ZIP archiv: {$filePath}");
            }

            $tempDir = sys_get_temp_dir() . '/viagem_gml_' . uniqid('', true);
            mkdir($tempDir, 0775, true);

            $foundGml = null;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (str_ends_with(strtolower($name), '.gml') || str_ends_with(strtolower($name), '.xml')) {
                    $zip->extractTo($tempDir, [$name]);
                    $foundGml = $tempDir . '/' . $name;
                    break;
                }
            }
            $zip->close();

            if ($foundGml === null || !is_file($foundGml)) {
                $this->cleanupDir($tempDir);
                throw new RuntimeException("V archivu {$filePath} nebyl nalezen žádný GML soubor.");
            }
            $gmlPath = $foundGml;
        }

        try {
            return $this->streamGml($gmlPath, $fallbackKuCode, $fallbackKuName, $onBatch, $batchSize);
        } finally {
            if ($tempDir !== null) {
                $this->cleanupDir($tempDir);
            }
        }
    }

    /**
     * @param callable(array<int, array<string, mixed>>): void $onBatch
     */
    private function streamGml(string $gmlPath, int $fallbackKuCode, string $fallbackKuName, callable $onBatch, int $batchSize): int
    {
        $reader = new XMLReader();
        if (!$reader->open($gmlPath, 'UTF-8', LIBXML_NONET | LIBXML_COMPACT)) {
            throw new RuntimeException("Nelze otevřít GML soubor: {$gmlPath}");
        }

        $batch = [];
        $count = 0;

        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'CadastralParcel') {
                $xmlFragment = $reader->readOuterXml();
                if ($xmlFragment === '') {
                    continue;
                }

                $parcel = $this->parseParcelElement($xmlFragment, $fallbackKuCode, $fallbackKuName);
                if ($parcel !== null) {
                    $batch[] = $parcel;
                    $count++;
                    if (count($batch) >= $batchSize) {
                        $onBatch($batch);
                        $batch = [];
                    }
                }
            }
        }

        $reader->close();

        if ($batch !== []) {
            $onBatch($batch);
        }

        return $count;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseParcelElement(string $xml, int $fallbackKuCode, string $fallbackKuName): ?array
    {
        $doc = new DOMDocument();
        if (!@$doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT)) {
            return null;
        }

        $xpath = new DOMXPath($doc);
        $label = trim((string) $xpath->evaluate("string(.//*[local-name()='label'])"));
        $nationalRef = trim((string) $xpath->evaluate("string(.//*[local-name()='nationalCadastralReference'])"));
        $localId = trim((string) $xpath->evaluate("string(.//*[local-name()='localId'])"));
        $areaRaw = trim((string) $xpath->evaluate("string(.//*[local-name()='areaValue'])"));
        $validFrom = trim((string) $xpath->evaluate("string(.//*[local-name()='beginLifespanVersion'])"));

        if ($label === '' && $nationalRef !== '') {
            $parts = preg_split('/[\/_]/', $nationalRef);
            $label = $parts ? end($parts) : $nationalRef;
        }
        if ($label === '') {
            return null;
        }

        $kuCode = $fallbackKuCode;
        $kuName = $fallbackKuName;
        if (preg_match('/^(\d{6})/', $nationalRef, $m)) {
            $kuCode = (int) $m[1];
        }

        $zoningTitle = trim((string) $xpath->evaluate("string(.//*[local-name()='zoning']/@*[local-name()='title'])"));
        if ($zoningTitle !== '') {
            $kuName = $zoningTitle;
        }

        $parcelType = (str_contains(strtolower($nationalRef), 'st.') || str_starts_with(strtolower($label), 'st.'))
            ? 'stavebni'
            : 'pozemkova';

        $rings = $this->extractPolygonRings($xpath);
        if ($rings === [] || count($rings[0]) < 4) {
            return null;
        }

        $metrics = GeometryProcessor::analyzePolygon($rings);
        $simpleRings = GeometryProcessor::simplifyRings($rings);
        $inspireId = $localId !== '' ? $localId : ($kuCode . ':' . $label . ':' . uniqid());

        return [
            'inspire_id' => $inspireId,
            'national_ref' => $nationalRef !== '' ? $nationalRef : "{$kuCode}/{$label}",
            'parcel_number' => $label,
            'parcel_type' => $parcelType,
            'ku_code' => $kuCode,
            'ku_name' => $kuName,
            'area_m2' => $areaRaw !== '' ? round((float) $areaRaw, 2) : 0.0,
            'perimeter_m' => $metrics['perimeter_m'],
            'center_lon' => $metrics['center_lon'],
            'center_lat' => $metrics['center_lat'],
            'min_lon' => $metrics['min_lon'],
            'min_lat' => $metrics['min_lat'],
            'max_lon' => $metrics['max_lon'],
            'max_lat' => $metrics['max_lat'],
            'geom_full' => json_encode($rings, JSON_THROW_ON_ERROR),
            'geom_simple' => json_encode($simpleRings, JSON_THROW_ON_ERROR),
            'valid_from' => $validFrom !== '' ? substr($validFrom, 0, 10) : null,
        ];
    }

    /**
     * @return array<int, array<int, array{0: float, 1: float}>>
     */
    private function extractPolygonRings(DOMXPath $xpath): array
    {
        $rings = [];
        $posListNodes = $xpath->query(".//*[local-name()='LinearRing']/*[local-name()='posList']");
        if ($posListNodes === false) {
            return [];
        }

        foreach ($posListNodes as $node) {
            $raw = trim((string) $node->textContent);
            if ($raw === '') {
                continue;
            }
            $nums = preg_split('/\s+/', $raw);
            if ($nums === false || count($nums) < 8) {
                continue;
            }

            $ring = [];
            $len = count($nums);
            for ($i = 0; $i + 1 < $len; $i += 2) {
                $c1 = (float) $nums[$i];
                $c2 = (float) $nums[$i + 1];
                $ring[] = $this->normalizeCoordinate($c1, $c2);
            }

            if (count($ring) >= 4) {
                if ($ring[0] !== $ring[count($ring) - 1]) {
                    $ring[] = $ring[0];
                }
                $rings[] = $ring;
            }
        }

        return $rings;
    }

    /**
     * Automaticky rozpozná S-JTSK (EPSG:5514) vs. ETRS89/WGS84 (EPSG:4258/4326)
     * a vrátí [lon, lat] ve WGS84.
     *
     * @return array{0: float, 1: float}
     */
    private function normalizeCoordinate(float $c1, float $c2): array
    {
        if (abs($c1) > 1000.0 || abs($c2) > 1000.0) {
            return SjtskConverter::toWgs84($c1, $c2);
        }

        // ETRS89 / WGS84 v ČR: lat ~ 48.5..51.1, lon ~ 12.0..18.9
        if ($c1 >= 47.0 && $c1 <= 52.0 && $c2 >= 11.0 && $c2 <= 20.0) {
            return [round($c2, 6), round($c1, 6)];
        }

        return [round($c1, 6), round($c2, 6)];
    }

    private function cleanupDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $files = scandir($dir);
        if ($files === false) {
            return;
        }
        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            $path = $dir . '/' . $file;
            if (is_dir($path)) {
                $this->cleanupDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
