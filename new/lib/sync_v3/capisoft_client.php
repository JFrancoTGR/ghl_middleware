<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__ . '/http_client.php';

final class CapisoftClient
{
    private HttpClient $http;
    private string $token;
    private const URL = 'https://api-3.capisoftware.com.mx/eu/capi-b/public/api/v2/ventas/oportunidades';
    public function __construct(HttpClient $http, string $token)
    {
        $this->http = $http;
        $this->token = $token;
    }
    public function fetch(int $projectId): array
    {
        if ($projectId <= 0) throw new \InvalidArgumentException('project_id invalido');
        $r = $this->http->request('GET', self::URL . '?proyecto_id=' . $projectId,
            ['Accept: application/json', 'Authorization: Bearer ' . $this->token], null, 60);
        $j = $r['json'];
        if (($j['error'] ?? null) !== false || !isset($j['data']) || !is_array($j['data']) || !isList($j['data']) || ($j['data'] === [] && !($r['empty_arrays']['data'] ?? false))) {
            throw new ApiFailure('invalid_capisoft_envelope', $r['status']);
        }
        foreach ($j['data'] as $row) {
            if (!is_array($row)) throw new ApiFailure('invalid_capisoft_row', $r['status']);
        }
        return ['rows' => $j['data'], 'status' => $r['status'], 'bytes' => $r['bytes'], 'elapsed_ms' => $r['elapsed_ms']];
    }
}
