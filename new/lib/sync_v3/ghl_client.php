<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__ . '/http_client.php';
require_once __DIR__ . '/request_budget.php';

// Phase 1: read-only API operations (POST /contacts/search is a lookup).
final class GhlClient
{
    private HttpClient $http;
    private RequestBudget $budget;
    private string $token;
    private string $locationId;
    private const BASE = 'https://services.leadconnectorhq.com';
    private const VERSION = '2021-07-28';
    public function __construct(HttpClient $http, RequestBudget $budget, string $token, string $locationId)
    {
        $this->http = $http;
        $this->budget = $budget;
        $this->token = $token;
        $this->locationId = $locationId;
    }
    private function request(string $method, string $path, ?array $payload = null): array
    {
        $this->budget->reserve();
        try {
            $r = $this->http->request($method, self::BASE . $path,
                ['Authorization: Bearer ' . $this->token, 'Version: ' . self::VERSION,
                'Accept: application/json', 'Content-Type: application/json'], $payload);
            if (($r['json']['contacts'] ?? null) === [] && !($r['empty_arrays']['contacts'] ?? false)) {
                throw new ApiFailure('invalid_contacts_envelope', $r['status']);
            }
            if ($method === 'GET' && strpos($path, '/contacts/') === 0) {
                $j = $r['json'];
                $contact = $j['contact'] ?? ($j['data']['contact'] ?? ($j['data'] ?? $j));
                if (is_array($contact) && ($contact['opportunities'] ?? null) === [] && !($r['empty_arrays']['contact.opportunities'] ?? false)) {
                    throw new ApiFailure('invalid_opportunities_envelope', $r['status']);
                }
            }
            return $r['json'];
        } catch (ApiFailure $e) {
            if ($e->reason === 'rate_limit') $this->budget->markRateLimited();
            throw $e;
        }
    }
    public function searchContacts(string $field, string $value): array
    {
        if (!in_array($field, ['email', 'phone'], true) || trim($value) === '') throw new \InvalidArgumentException('filtro invalido');
        $j = $this->request('POST', '/contacts/search', ['locationId' => $this->locationId,
            'page' => 1, 'pageLimit' => 10,
            'filters' => [['field' => $field, 'operator' => 'eq', 'value' => $value]]]);
        if (!isset($j['contacts']) || !is_array($j['contacts']) || !isList($j['contacts'])) throw new ApiFailure('invalid_contacts_envelope');
        foreach ($j['contacts'] as $row) if (!is_array($row) || empty($row['id'])) throw new ApiFailure('invalid_contact_row');
        return $j; // Keep metadata: the resolver must check ambiguity and pagination.
    }
    public function getContact(string $id): array
    {
        if (trim($id) === '') throw new \InvalidArgumentException('contact_id invalido');
        $j = $this->request('GET', '/contacts/' . rawurlencode($id));
        $contact = $j['contact'] ?? ($j['data']['contact'] ?? ($j['data'] ?? $j));
        if (!is_array($contact) || ($contact['id'] ?? null) !== $id) throw new ApiFailure('invalid_contact_envelope');
        if (isset($contact['locationId']) && $contact['locationId'] !== $this->locationId) throw new ApiFailure('unexpected_location');
        return $contact;
    }
}
