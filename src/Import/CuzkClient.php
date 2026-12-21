<?php

declare(strict_types=1);

namespace App\Import;

use RuntimeException;

final class CuzkClient
{
    private const ATOM_MASTER_FEED = 'https://atom.cuzk.cz/CP/CP.xml';
    private const DIRECT_ZIP_5514 = 'https://services.cuzk.cz/gml/inspire/cp/epsg-5514/%d.zip';
    private const DIRECT_ZIP_4258 = 'https://services.cuzk.cz/gml/inspire/cp/epsg-4258/%d.zip';

    /**
     * Výchozí sada katastrálních území (Jičín + 7 sousedních k.ú. v okrese Jičín).
     *
     * @return array<int, string> [ku_code => ku_name]
     */
    public static function getDefaultJicinTerritories(): array
    {
        $cacheDir = dirname(__DIR__, 2) . '/data/cache';
        if (!is_dir($cacheDir)) {
            mkdir($cacheDir, 0775, true);
        }
        $atomFile = $cacheDir . '/cp-atom.xml';

        if (!is_file($atomFile) || filesize($atomFile) < 10000) {
            $ch = curl_init('https://atom.cuzk.cz/CP/CP.xml');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 25,
                CURLOPT_USERAGENT => 'ViagemParcely/1.0',
            ]);
            $xmlRaw = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($httpCode === 200 && is_string($xmlRaw) && strlen($xmlRaw) > 10000) {
                file_put_contents($atomFile, $xmlRaw);
            }
        }

        $territories = [];
        if (is_file($atomFile)) {
            $xml = @simplexml_load_file($atomFile);
            if ($xml !== false) {
                $isOkres = ($scope === 'okres');
                [$minLat, $maxLat, $minLon, $maxLon] = $isOkres
                    ? [50.25, 50.56, 15.10, 15.72]
                    : [50.39, 50.48, 15.28, 15.44];

                foreach ($xml->entry as $entry) {
                    $georss = $entry->children('http://www.georss.org/georss');
                    $polyStr = trim((string) ($georss->polygon ?? $georss->box ?? ''));
                    if ($polyStr === '') {
                        continue;
                    }
                    $nums = preg_split('/\s+/', $polyStr);
                    $lats = [];
                    $lons = [];
                    for ($i = 0, $n = count($nums) - 1; $i < $n; $i += 2) {
                        $lats[] = (float) $nums[$i];
                        $lons[] = (float) $nums[$i + 1];
                    }
                    if (!$lats || !$lons) {
                        continue;
                    }
                    $cLat = array_sum($lats) / count($lats);
                    $cLon = array_sum($lons) / count($lons);

                    if ($cLat < $minLat || $cLat > $maxLat || $cLon < $minLon || $cLon > $maxLon) {
                        continue;
                    }

                    $idAndTitle = (string) $entry->id . ' ' . (string) $entry->title;
                    if (preg_match('/\b(\d{6})\b/', $idAndTitle, $m)) {
                        $kuCode = (int) $m[1];
                        $title = trim((string) $entry->title);
                        $title = preg_replace('/^.*?(?:Katastrální území|CP)\s*[-–:]?\s*/iu', '', $title);
                        $title = trim((string) preg_replace('/[\(\[\-]?\s*\b' . $kuCode . '\b\s*[\)\]]?/', '', $title));
                        $territories[$kuCode] = $title !== '' ? $title : ('k.ú. ' . $kuCode);
                    }
                }
            }
        }

        if (!empty($territories)) {
            asort($territories, SORT_LOCALE_STRING);
            return $territories;
        }

        return [
            641120 => 'Holín',
            740268 => 'Robousy',
            725854 => 'Popovice u Jičína',
            754692 => 'Staré Místo',
        ];
    }

    /**
     * Rozšířený seznam k.ú. v okrese Jičín (pokrývá hlavní sídla a okolí v okrese).
     *
     * @return array<int, string>
     */
    public static function getOkresJicinTerritories(): array
    {
        return self::getDefaultJicinTerritories() + [
            608831 => 'Brada',
            626341 => 'Dílce',
            660418 => 'Jinolice',
            664448 => 'Kbelnice u Jičína',
            698661 => 'Moravčice',
            716251 => 'Ostružno u Jičína',
            723487 => 'Podhradí u Jičína',
            732559 => 'Prachov',
            746797 => 'Sedličky',
            752452 => 'Soudná',
            782831 => 'Vitiněves',
            703338 => 'Nemyčeves',
            749699 => 'Slatiny',
            694711 => 'Milíčeves',
            623369 => 'Češov',
            669393 => 'Kopidlno',
            681679 => 'Libáň',
            751791 => 'Sobotka',
            679267 => 'Lázně Bělohrad',
            705560 => 'Nová Paka',
            644706 => 'Hořice v Podkrkonoší',
            629120 => 'Dobrá Voda u Hořic',
            641430 => 'Holovousy v Podkrkonoší',
            715891 => 'Ostroměř',
            694924 => 'Miletín',
            719463 => 'Pecka',
            755672 => 'Stará Paka',
            774511 => 'Úbislavice',
            795861 => 'Železnice - Těšín',
            688291 => 'Lužany nad Cidlinou',
            661538 => 'Kacákova Lhota',
            769401 => 'Tuř',
            787485 => 'Vrbice u Jičína',
            791997 => 'Vysoké Veselí',
            749869 => 'Slavhostice',
            658723 => 'Jičíněves',
            612570 => 'Březina u Jičína',
            671720 => 'Kostelec u Jičína',
            614238 => 'Bukvice u Jičína',
            785164 => 'Veliš u Jičína',
            756547 => 'Staré Hrady',
            681903 => 'Libošovice',
            695939 => 'Mladějov v Čechách',
            741604 => 'Rovensko pod Troskami - Újezd pod Troskami',
            744221 => 'Samšina',
            691852 => 'Markvartice u Sobotky',
            702374 => 'Nadslav',
            625191 => 'Dětenice',
            715654 => 'Osenice',
            740829 => 'Rokytňany',
            613061 => 'Bříšťany',
            651877 => 'Chomutice',
            667277 => 'Konecchlumí',
            672891 => 'Kovač',
            768782 => 'Třtěnice',
            615579 => 'Butoves',
            773786 => 'Údrnice',
            606880 => 'Bystřice u Libáně',
            755630 => 'Staré Smrkovice',
            712701 => 'Ohnišťany',
            750778 => 'Smilovice u Chotělic',
            745537 => 'Sběř',
            796956 => 'Žlunice',
            746428 => 'Sekerkovy Loučky',
        ];
    }

    /**
     * Pokusí se dynamicky načíst seznam všech k.ú. z hlavního Atom feedu ČÚZK
     * a spárovat je se seznamem obcí/k.ú. okresu Jičín.
     *
     * @return array<int, string>
     */
    public function discoverOkresJicinFromAtom(): array
    {
        $known = self::getOkresJicinTerritories();
        try {
            $xml = $this->fetchUrl(self::ATOM_MASTER_FEED, 20);
            $discovered = [];
            if (preg_match_all('/Katastrální území\s+([^(<]+)\s*\((\d{6})\)/u', $xml, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $m) {
                    $code = (int) $m[2];
                    if (isset($known[$code])) {
                        $discovered[$code] = trim($m[1]);
                    }
                }
            }
            return $discovered !== [] ? ($discovered + $known) : $known;
        } catch (\Throwable) {
            return $known;
        }
    }

    /**
     * Stáhne ZIP archiv s INSPIRE GML pro dané katastrální území do cache složky.
     */
    public function downloadCadastralZip(int $kuCode, string $cacheDir): string
    {
        if (!is_dir($cacheDir)) {
            mkdir($cacheDir, 0775, true);
        }

        $targetZip = $cacheDir . "/cp_{$kuCode}.zip";
        if (is_file($targetZip) && filesize($targetZip) > 512) {
            return $targetZip;
        }

        $urls = [
            sprintf(self::DIRECT_ZIP_5514, $kuCode),
            sprintf(self::DIRECT_ZIP_4258, $kuCode),
        ];

        $lastError = 'Neznámá chyba';
        foreach ($urls as $url) {
            try {
                $binary = $this->fetchUrl($url, 45);
                if (strlen($binary) > 256 && str_starts_with($binary, 'PK')) {
                    file_put_contents($targetZip, $binary);
                    return $targetZip;
                }
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
            }
        }

        throw new RuntimeException("Nepodařilo se stáhnout ZIP pro k.ú. {$kuCode}: {$lastError}");
    }

    private function fetchUrl(string $url, int $timeout): string
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Nelze inicializovat cURL.');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => 'Viagem-Parcely-Interview/1.0 (+PHP)',
            CURLOPT_ENCODING => '',
        ]);

        $body = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        

        if ($body === false || $httpCode >= 400) {
            throw new RuntimeException("HTTP {$httpCode} ({$err}) pro {$url}");
        }

        return (string) $body;
    }
}
