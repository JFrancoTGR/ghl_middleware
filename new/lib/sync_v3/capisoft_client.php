<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__ . '/http_client.php';
require_once __DIR__ . '/partition.php';

final class CapisoftClient
{
    public const PAGE_SIZE = 400;
    private const MAX_PAGES = 100;
    private const FETCH_TIMEOUT_SECONDS = 60;
    private const URL = 'https://api-3.capisoftware.com.mx/eu/capi-b/public/api/v2/ventas/oportunidades';
    private HttpClient $http;
    private string $token;
    private int $requestsAttempted = 0;

    public function __construct(HttpClient $http, string $token)
    {
        $this->http = $http;
        $this->token = $token;
    }

    public function requestsAttempted(): int { return $this->requestsAttempted; }

    private static function nonnegativeInt($value): ?int
    {
        if ($value === 0 || $value === '0') return 0;
        return sourcePositiveId($value);
    }

    // A fetch is one logical snapshot, never a partial page. No state or GHL
    // access takes place here. Metadata and source IDs must be consistent.
    public function fetch(int $projectId): array
    {
        $this->requestsAttempted = 0;
        if ($projectId <= 0) throw new \InvalidArgumentException('project_id invalido');
        $started = hrtime(true);
        $deadline = $started + self::FETCH_TIMEOUT_SECONDS * 1000000000;
        $headers = ['Accept: application/json', 'Authorization: Bearer ' . $this->token];
        $rows = []; $seen = []; $previousId = 0; $bytes = 0;
        $total = null; $pages = null; $status = 0;
        for ($page = 1; $pages === null || $page <= max(1, $pages); ++$page) {
            $remaining = $deadline - hrtime(true);
            if ($remaining <= 0) throw new ApiFailure('capisoft_snapshot_timeout');
            ++$this->requestsAttempted;
            $r = $this->http->request('GET', self::URL . '?proyecto_id=' . $projectId . '&pagina=' . $page . '&por_pagina=' . self::PAGE_SIZE,
                $headers, null, max(1, (int)ceil($remaining / 1000000000)));
            $status = $r['status']; $bytes += $r['bytes'];
            $j = $r['json'];
            if (($j['error'] ?? null) !== false || !isset($j['data']) || !is_array($j['data']) || !isList($j['data']) || ($j['data'] === [] && !($r['empty_arrays']['data'] ?? false))) {
                throw new ApiFailure('invalid_capisoft_envelope', $status);
            }
            $meta = $j['paginacion'] ?? null;
            if (!is_array($meta)) throw new ApiFailure('invalid_capisoft_pagination', $status);
            $reportedPage = self::nonnegativeInt($meta['pagina'] ?? null);
            $size = self::nonnegativeInt($meta['por_pagina'] ?? null);
            $reportedTotal = self::nonnegativeInt($meta['total'] ?? null);
            $reportedPages = self::nonnegativeInt($meta['total_paginas'] ?? null);
            if ($reportedPage !== $page || $size !== self::PAGE_SIZE || $reportedTotal === null || $reportedPages === null) {
                throw new ApiFailure('invalid_capisoft_pagination', $status);
            }
            if ($reportedTotal > self::PAGE_SIZE * self::MAX_PAGES || $reportedPages > self::MAX_PAGES) {
                throw new ApiFailure('capisoft_snapshot_limit', $status);
            }
            $expectedPages = (int)ceil($reportedTotal / self::PAGE_SIZE);
            if ($reportedPages !== $expectedPages && !($reportedTotal === 0 && $reportedPages === 1)) {
                throw new ApiFailure('invalid_capisoft_pagination', $status);
            }
            if ($page === 1) { $total = $reportedTotal; $pages = $reportedPages; }
            if ($reportedTotal !== $total || $reportedPages !== $pages) throw new ApiFailure('capisoft_pagination_changed', $status);
            $expectedCount = min(self::PAGE_SIZE, $total - (($page - 1) * self::PAGE_SIZE));
            if (count($j['data']) !== $expectedCount) throw new ApiFailure('capisoft_page_count_mismatch', $status);
            foreach ($j['data'] as $row) {
                if (!is_array($row)) throw new ApiFailure('invalid_capisoft_row', $status);
                $id = sourcePositiveId($row['id'] ?? null);
                if ($id === null || sourcePositiveId($row['proyecto_id'] ?? null) !== $projectId) throw new ApiFailure('invalid_capisoft_row_scope', $status);
                if (isset($seen[$id])) throw new ApiFailure('capisoft_duplicate_id', $status);
                if ($id <= $previousId) throw new ApiFailure('capisoft_id_order_changed', $status);
                $seen[$id] = true; $previousId = $id; $rows[] = $row;
            }
            if (hrtime(true) >= $deadline) throw new ApiFailure('capisoft_snapshot_timeout', $status);
        }
        if (count($rows) !== $total) throw new ApiFailure('capisoft_snapshot_incomplete', $status);
        return ['rows' => $rows, 'status' => $status, 'bytes' => $bytes,
            'elapsed_ms' => (int)round((hrtime(true) - $started) / 1000000),
            'requests' => $this->requestsAttempted, 'pages' => $this->requestsAttempted,
            'page_size' => self::PAGE_SIZE, 'total' => $total];
    }
}
