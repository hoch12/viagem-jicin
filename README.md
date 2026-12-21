# Viagem – Katastrální mapa parcel (Okres Jičín)

Webová aplikace pro rychlé prohlížení, filtrování a výběr katastrálních parcel k výkupu v okrese Jičín nad otevřenými daty ČÚZK.

## 1. Požadavky na prostředí
- **PHP 8.2+** (ověřeno na PHP 8.5) s rozšířeními `pdo_sqlite`, `curl`, `zip`, `xmlreader`, `simplexml`, `dom`.
- **Composer** není vyžadován – projekt obsahuje vlastní PSR-4 autoloader a běží bez externích PHP knihoven.
- Moderní webový prohlížeč (Chrome, Safari, Firefox, Edge) s podporou WebGL.

## 2. Instalace a spuštění

1. **Stažení a import katastrálních dat ČÚZK (INSPIRE Cadastral Parcels):**
   - Základní rozsah (Jičín a bezprostřední okolí, automaticky z ČÚZK ATOM katalogu):
     ```bash
     php bin/import.php
     ```
   - Kompletní rozsah okresu Jičín:
     ```bash
     php bin/import.php --scope=okres
     ```
   - Opětovné sestavení databáze z lokální cache (`data/cache/`):
     ```bash
     php bin/import.php --reset
     ```
   - Offline režim (pokud jsou služby ČÚZK dočasně nedostupné):
     ```bash
     php bin/import.php --seed-demo
     ```

2. **Spuštění lokálního vývojového serveru:**
   ```bash
   php -S 127.0.0.1:8080 -t public
   ```

3. Otevřete v prohlížeči adresu **`[http://127.0.0.1:8080](http://127.0.0.1:8080)`**.

## 3. Hlavní funkce aplikace
- **Interaktivní mapa (MapLibre GL JS):**
  - Přepínání podkladové vrstvy **OpenStreetMap** a leteckých snímků **ČÚZK Ortofoto (WMS)**.
  - Adaptivní vykreslování podle úrovně přiblížení: přehledové shluky katastrálních území při oddálení (`zoom < 13.5`), vektorové polygony parcel při přiblížení (`zoom >= 13.5`) a parcelní čísla v detailu (`zoom >= 15.6`).
  - Barevné odlišení pozemkových parcel (`< 5 000 m²` a `>= 5 000 m²`) a stavebních parcel.
- **Vyhledávání a filtry:**
  - Okamžité vyhledávání podle parcelního čísla (včetně stavebních parcel `st.`), názvu katastrálního území nebo jeho číselného kódu.
  - Kombinované filtrování podle katastrálního území, typu parcely a minimální výměry.
- **Detail parcely a ověření vlastníka:**
  - Zobrazení názvu a kódu k.ú., výměry v `m²` i `ha`, orientačního obvodu, kódu parcely ČÚZK, souřadnic WGS84 a data poslední změny v ISKN.
  - Kopírování identifikace parcely do schránky jedním kliknutím.
  - Přímý proklik **Ověřit vlastníka v Nahlížení do KN**, který přepočítá střed parcely do S-JTSK a otevře konkrétní kartu pozemku na portálu ČÚZK.
- **Pracovní výběr k výkupu (`Shift + klik`):**
  - Hromadné přidávání a odebírání parcel přímo v mapě podržením klávesy `Shift` a kliknutím.
  - Průběžný součet celkové výměry (`m²` i `ha`), výpočet odhadované kupní ceny podle zadané jednotkové ceny (`Kč/m²`) a export výběru do **CSV** (UTF-8 BOM, oddělovač `;` pro přímé otevření v Excelu).

## 4. Architektura a technické poznámky
- **Streamovaný ETL import (`bin/import.php`, `src/Import/CuzkClient.php`):**
  - Katalog katastrálních území se stahuje z oficiálního feedu `[https://atom.cuzk.cz/CP/CP.xml](https://atom.cuzk.cz/CP/CP.xml)` a jednotlivé GML balíčky jsou ukládány do lokální cache (`data/cache/`).
  - GML soubory jsou zpracovávány proudově pomocí `XMLReader` s nízkou paměťovou náročností bez nutnosti načítat celé XML do paměti.
- **Přesná transformace souřadnic (`src/Geo/SjtskConverter.php`):**
  - Vlastní implementace převodu mezi **S-JTSK / Křovák (EPSG:5514)** a **WGS84 (EPSG:4326)** pomocí 7-prvkové Helmertovy transformace (*Position Vector*, EPSG:1623) nad Besselovým elipsoidem s centimetrovou přesností vůči ortofotu i zástavbě v OSM.
- **Prostorové indexování (SQLite R\*Tree):**
  - Geometrie parcel jsou uloženy v SQLite databázi (`data/parcels.sqlite`) s prostorovým indexem `parcels_rtree` (`min_lon`, `max_lon`, `min_lat`, `max_lat`), díky čemuž dotazy na aktuální výřez mapy (`/api/parcels`) odpovídají v řádu jednotek milisekund (`~2–7 ms`).

## 5. Struktura projektu
```text
├── bin/
│   └── import.php                  # CLI nástroj pro stažení a import dat ČÚZK do SQLite
├── data/
│   ├── cache/                      # Lokální mezipaměť stažených ATOM/ZIP souborů z ČÚZK
│   └── parcels.sqlite              # SQLite databáze s R*Tree prostorovým indexem
├── public/
│   ├── index.php                   # Vstupní bod aplikace (HTML rozhraní a směrování /api/)
│   └── assets/
│       ├── app.css                 # Styly rozhraní a postranních panelů
│       └── app.js                  # MapLibre GL JS vrstvy, filtry, výběr k výkupu a CSV export
├── src/
│   ├── Controller/
│   │   └── ApiController.php       # Obsluha REST/GeoJSON endpointů (/api/overview, /parcels, /parcel, /search)
│   ├── Database/
│   │   └── Connection.php          # Připojení k SQLite, inicializace schématu a kontrola R*Tree
│   ├── Geo/
│   │   ├── GeometryProcessor.php   # Výpočet výměry, obvodu, bboxu a zjednodušení polygonů
│   │   └── SjtskConverter.php      # Převod S-JTSK (EPSG:5514) <-> WGS84 (EPSG:4326)
│   ├── Import/
│   │   ├── CuzkClient.php          # Komunikace s ČÚZK ATOM službou a správa cache
│   │   └── InspireGmlParser.php    # Streamovaný XMLReader parser dat ČÚZK INSPIRE GML/ZIP
│   └── Repository/
│       └── ParcelRepository.php    # Prostorové dotazy nad R*Tree indexem, vyhledávání a detail parcely
└── README.md
```