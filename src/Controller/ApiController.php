<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\ParcelRepository;

final class ApiController
{
    public function __construct(private readonly ParcelRepository $repository)
    {
    }

    public function handle(string $path): void
    {
        $start = hrtime(true);

        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: public, max-age=60');

        try {
            $payload = match ($path) {
                '/api/overview' => [
                    'stats' => $this->repository->getStats(),
                    'territories' => $this->repository->getTerritoriesOverview(),
                ],
                '/api/parcels' => $this->getParcels(),
                '/api/parcel' => $this->getParcelDetail(),
                '/api/search' => [
                    'results' => $this->repository->search((string) ($_GET['q'] ?? '')),
                ],
                default => $this->notFound(),
            };

            $elapsedMs = round((hrtime(true) - $start) / 1_000_000, 2);
            header('X-Query-Time-Ms: ' . $elapsedMs);

            if (is_array($payload)) {
                $payload['meta_ms'] = $elapsedMs;
            }

            echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (\InvalidArgumentException $e) {
            http_response_code(400);
            echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['error' => 'Interní chyba serveru: ' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function getParcels(): array
    {
        $bboxRaw = (string) ($_GET['bbox'] ?? '');
        $parts = array_map('floatval', explode(',', $bboxRaw));
        if (count($parts) !== 4) {
            throw new \InvalidArgumentException('Parametr bbox musí mít formát minLon,minLat,maxLon,maxLat.');
        }

        [$minLon, $minLat, $maxLon, $maxLat] = $parts;
        if ($minLon >= $maxLon || $minLat >= $maxLat) {
            throw new \InvalidArgumentException('Neplatné souřadnice výřezu bbox.');
        }

        $zoom = (float) ($_GET['zoom'] ?? 14.0);
        $minArea = max(0.0, (float) ($_GET['minArea'] ?? 0.0));
        $type = (string) ($_GET['type'] ?? 'all');
        $kuCode = max(0, (int) ($_GET['ku'] ?? 0));

        return $this->repository->findInBbox(
            $minLon,
            $minLat,
            $maxLon,
            $maxLat,
            $zoom,
            $minArea,
            $type,
            $kuCode
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function getParcelDetail(): array
    {
        $id = (int) ($_GET['id'] ?? 0);
        if ($id <= 0) {
            throw new \InvalidArgumentException('Chybí platné ID parcely.');
        }

        $parcel = $this->repository->findById($id);
        if ($parcel === null) {
            http_response_code(404);
            return ['error' => 'Parcela nebyla nalezena.'];
        }

        return ['parcel' => $parcel];
    }

    /**
     * @return array<string, mixed>
     */
    private function notFound(): array
    {
        http_response_code(404);
        return ['error' => 'Neznámý API endpoint.'];
    }
}
