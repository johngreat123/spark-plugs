<?php

declare(strict_types=1);

require_once __DIR__ . '/../models/Vehicle.php';
require_once __DIR__ . '/../models/AppGuard.php';
require_once __DIR__ . '/../core/Debug.php';

/**
 * REST API for vehicles (2026-12-09), read only:
 *
 *   GET /api/vehicles                 list: ?page=&limit=&sort=&order=&q=
 *                                     and filters vin, vfam (starting with),
 *                                     vfamref, make, model, year, engine,
 *                                     category, module, wmi (exact)
 *   GET /api/vehicles/{id}            one vehicle, every column
 *   GET /api/vehicles/{id}/plugs      its Plug Master records
 *   GET /api/vehicles/{id}/mayt       its MAYT lines
 *
 * Signed-in session only (AppGuard), and the same sections as the screens:
 * Supplementary for vehicles, Plug Master for plugs, MAYT for MAYT.
 * Every answer: {success, data[, meta, links]} or {success: false, message}.
 */
final class VehicleController
{
    private Vehicle $vehicles;

    public function __construct()
    {
        AppGuard::requireAuth();
        $this->vehicles = new Vehicle();
    }

    /** Routes /api/vehicles... ($rest: what follows it, e.g. "12/plugs"). */
    public function dispatch(string $rest): void
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method !== 'GET' && $method !== 'HEAD') {
            header('Allow: GET, HEAD');
            $this->json(['success' => false, 'message' => 'Method not allowed: this API is read only.'], 405);
        }
        $parts = $rest === '' ? [] : explode('/', $rest);

        try {
            if ($parts === []) {
                $this->index();
            }
            if (!ctype_digit($parts[0]) || (int) $parts[0] <= 0 || count($parts) > 2) {
                $this->json(['success' => false, 'message' => 'Not found.'], 404);
            }
            $id = (int) $parts[0];
            match ($parts[1] ?? '') {
                ''      => $this->show($id),
                'plugs' => $this->plugs($id),
                'mayt'  => $this->mayt($id),
                default => $this->json(['success' => false, 'message' => 'Not found.'], 404),
            };
        } catch (\Throwable $e) {
            Debug::record(__METHOD__, $e);
            $this->json(['success' => false, 'message' => 'The vehicles could not be read.'], 500);
        }
    }

    /** GET /api/vehicles */
    private function index(): void
    {
        AppGuard::requireSection('app_section:supplementary');
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $limit = (int) ($_GET['limit'] ?? Vehicle::DEFAULT_LIMIT);
        $limit = max(1, min(Vehicle::MAX_LIMIT, $limit ?: Vehicle::DEFAULT_LIMIT));
        $filters = [];
        foreach (array_keys(Vehicle::FILTERS) as $key) {
            $filters[$key] = mb_substr(trim((string) ($_GET[$key] ?? '')), 0, 100);
        }
        $q = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 100);
        $sort = (string) ($_GET['sort'] ?? 'id');
        $order = (string) ($_GET['order'] ?? 'asc');

        $result = $this->vehicles->paginate($filters, $q, $page, $limit, $sort, $order);
        $pages = (int) ceil($result['total'] / $limit);

        $this->json([
            'success' => true,
            'data' => $result['rows'],
            'meta' => [
                'page' => $page, 'limit' => $limit, 'total' => $result['total'], 'pages' => $pages,
                'sort' => in_array($sort, Vehicle::SORTS, true) ? $sort : 'id',
                'order' => strtolower($order) === 'desc' ? 'desc' : 'asc',
            ],
            'links' => [
                'self' => $this->pageUrl($page, $limit),
                'next' => $page < $pages ? $this->pageUrl($page + 1, $limit) : null,
                'prev' => $page > 1 ? $this->pageUrl(min($page - 1, max(1, $pages)), $limit) : null,
            ],
        ]);
    }

    /** GET /api/vehicles/{id} */
    private function show(int $id): void
    {
        AppGuard::requireSection('app_section:supplementary');
        $this->json(['success' => true, 'data' => $this->found($id)]);
    }

    /** GET /api/vehicles/{id}/plugs */
    private function plugs(int $id): void
    {
        AppGuard::requireSection('app_section:plugmaster');
        $rows = $this->vehicles->plugs($this->found($id));
        $this->json(['success' => true, 'data' => $rows, 'meta' => ['vehicle_id' => $id, 'total' => count($rows)]]);
    }

    /** GET /api/vehicles/{id}/mayt */
    private function mayt(int $id): void
    {
        AppGuard::requireSection('app_section:mayt');
        $rows = $this->vehicles->mayt($this->found($id));
        $this->json(['success' => true, 'data' => $rows, 'meta' => ['vehicle_id' => $id, 'total' => count($rows)]]);
    }

    /** @return array<string, mixed> the vehicle, or a 404 answer */
    private function found(int $id): array
    {
        $row = $this->vehicles->find($id);
        if ($row === null) {
            $this->json(['success' => false, 'message' => 'Vehicle ' . $id . ' not found.'], 404);
        }
        return $row;
    }

    private function pageUrl(int $page, int $limit): string
    {
        $query = array_merge($_GET, ['page' => $page, 'limit' => $limit]);
        $base = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
        return $base . '/api/vehicles?' . http_build_query($query);
    }

    private function json(array $data, int $status = 200): never
    {
        $data = Debug::attach($data);
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        // Indented, one field per line, so it reads well in a browser or
        // Postman (user, 2026-12-09); ?pretty=0 gives the compact form.
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
        if ((string) ($_GET['pretty'] ?? '1') !== '0') {
            $flags |= JSON_PRETTY_PRINT;
        }
        echo json_encode($data, $flags);
        exit;
    }
}
