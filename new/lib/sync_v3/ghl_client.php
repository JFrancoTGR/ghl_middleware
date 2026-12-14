<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__ . '/http_client.php';
require_once __DIR__ . '/request_budget.php';
require_once __DIR__ . '/diagnostics.php';

// Read operations plus explicitly enabled, narrowly scoped reconciliation writes.
// POST /contacts/search is a read operation. Default mode never sends a PUT.
final class GhlClient
{
    private HttpClient $http;
    private RequestBudget $budget;
    private string $token;
    private string $locationId;
    private string $mode;
    private array $writeConfig;
    private bool $writeBlocked = false;
    private const BASE = 'https://services.leadconnectorhq.com';
    private const VERSION = '2021-07-28';
    public function __construct(HttpClient $http, RequestBudget $budget, string $token, string $locationId, string $mode = 'dry_run', array $writeConfig = [])
    {
        if (!in_array($mode, ['dry_run', 'productive'], true)) throw new \InvalidArgumentException('invalid_write_mode');
        if ($writeConfig !== []) {
            if (($writeConfig['ghl_location_id'] ?? null) !== $locationId ||
                !is_int($writeConfig['project_id'] ?? null) || $writeConfig['project_id'] < 1 ||
                !self::validId($writeConfig['ghl_pipeline_id'] ?? null) ||
                !self::validId($writeConfig['ghl_stage_field_id'] ?? null) ||
                !is_array($writeConfig['stage_map'] ?? null) || !is_array($writeConfig['owner_map'] ?? null)) {
                throw new \InvalidArgumentException('invalid_write_config');
            }
        } elseif ($mode === 'productive') {
            throw new \InvalidArgumentException('write_config_required');
        }
        $this->mode = $mode;
        $this->writeConfig = $writeConfig;
        $this->http = $http;
        $this->budget = $budget;
        $this->token = $token;
        $this->locationId = $locationId;
    }
    private function request(string $method, string $path, ?array $payload = null): array
    {
        return $this->requestRaw($method, $path, $payload)['json'];
    }
    private function requestRaw(string $method, string $path, ?array $payload = null): array
    {
        $this->budget->reserve();
        try {
            $r = $this->http->request($method, self::BASE . $path,
                ['Authorization: Bearer ' . $this->token, 'Version: ' . self::VERSION,
                'Accept: application/json', 'Content-Type: application/json'], $payload);
        } catch (ApiFailure $e) {
            // Preserve the existing 429 latch and durable cooldown first.
            if ($e->reason === 'rate_limit') $this->budget->markRateLimited($e->retryAfter, $e->rateLimits);
            $this->budget->observeResponse($e->status, $e->rateLimits);
            throw $e;
        }
        // Observe exactly once, before any GHL-specific envelope validation.
        $this->budget->observeResponse($r['status'], $r['rate_limits']);
        if (($r['json']['contacts'] ?? null) === [] && !($r['empty_arrays']['contacts'] ?? false)) {
            throw new ApiFailure('invalid_contacts_envelope', $r['status']);
        }
        if ($method === 'POST' && $path === '/contacts/search' && is_array($r['json']['contacts'] ?? null)) {
            foreach ($r['json']['contacts'] as $i => $row) {
                if (is_array($row) && array_key_exists('opportunities', $row) &&
                    (!($r['empty_arrays']['contacts.' . $i . '.opportunities'] ?? false) || !isList($row['opportunities']))) {
                    throw new ApiFailure('invalid_opportunities_envelope', $r['status']);
                }
            }
        }
        if ($method === 'GET' && strpos($path, '/contacts/') === 0) {
            $j = $r['json'];
            $contact = $j['contact'] ?? ($j['data']['contact'] ?? ($j['data'] ?? $j));
            if (is_array($contact) && array_key_exists('opportunities', $contact) &&
                (!($r['empty_arrays']['contact.opportunities'] ?? false) || !isList($contact['opportunities']))) {
                throw new ApiFailure('invalid_opportunities_envelope', $r['status']);
            }
        }
        return $r;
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
    private static function validId($value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $value) === 1;
    }

    public function mode(): string { return $this->mode; }

    // The embedded opportunity in GET contact may omit owner/status fields.
    // Read the opportunity itself when the engine needs authoritative values.
    public function getOpportunity(string $id): array
    {
        if (!self::validId($id)) throw new \InvalidArgumentException('invalid_opportunity_id');
        $j = $this->request('GET', '/opportunities/' . rawurlencode($id));
        $opp = $j['opportunity'] ?? null;
        if (!is_array($opp) || ($opp['id'] ?? null) !== $id) throw new ApiFailure('invalid_opportunity_envelope');
        if (isset($opp['locationId']) && $opp['locationId'] !== $this->locationId) throw new ApiFailure('unexpected_location');
        if ($this->writeConfig !== [] && ($opp['pipelineId'] ?? null) !== $this->writeConfig['ghl_pipeline_id']) throw new ApiFailure('unexpected_pipeline');
        return $opp;
    }

    // One logical mutation per PUT: no mixed status/stage/owner payloads.
    // Reject anything outside the project configuration, including clear/null writes.
    private function validateWrite(string $kind, string $id, array $payload): void
    {
        if ($this->writeConfig === []) throw new \LogicException('write_config_required');
        if (!self::validId($id) || count($payload) !== 1) throw new \InvalidArgumentException('invalid_write_payload');
        $field = array_key_first($payload);
        $value = $payload[$field];
        $config = $this->writeConfig;
        if ($field === 'assignedTo' && self::validId($value) && in_array($value, $config['owner_map'], true)) return;
        if ($kind === 'opportunity' && $field === 'status' && in_array($value, ['open','won','lost','abandoned'], true)) return;
        if ($kind === 'opportunity' && $field === 'pipelineStageId' && self::validId($value) && in_array($value, $config['stage_map'], true)) return;
        if ($kind === 'contact' && $field === 'customFields' && is_array($value) && isList($value) && count($value) === 1) {
            $cf = $value[0];
            if (is_array($cf) && count($cf) === 2 && ($cf['id'] ?? null) === $config['ghl_stage_field_id'] && is_string($cf['fieldValue'] ?? null)) {
                $parts = explode('|', $cf['fieldValue'], 3);
                if (count($parts) === 3 && $parts[0] === (string)$config['project_id'] &&
                    ctype_digit($parts[1]) && isset($config['stage_map'][(int)$parts[1]]) &&
                    $parts[1] === (string)(int)$parts[1] && trim($parts[2]) !== '' &&
                    strlen($cf['fieldValue']) <= 1024 && preg_match('/^[^\x00-\x1f\x7f]+$/uD', $cf['fieldValue']) === 1) return;
            }
        }
        throw new \InvalidArgumentException('write_field_or_value_not_allowed');
    }

    private function matchesWrite(string $kind, string $id, array $payload, array $json): bool
    {
        if (!empty($json['error']) || (array_key_exists('success', $json) && $json['success'] !== true)) return false;
        $object = $json[$kind] ?? null;
        if (!is_array($object) || ($object['id'] ?? null) !== $id ||
            (array_key_exists('locationId', $object) && $object['locationId'] !== $this->locationId)) return false;
        if ($kind === 'opportunity' && ($object['pipelineId'] ?? null) !== $this->writeConfig['ghl_pipeline_id']) return false;
        $field = array_key_first($payload);
        if ($field !== 'customFields') return ($object[$field] ?? null) === $payload[$field];
        $fields = $object['customFields'] ?? null;
        if (!is_array($fields) || !isList($fields)) return false;
        $wanted = $payload[$field][0];
        $matches = [];
        foreach ($fields as $cf) {
            if (!is_array($cf)) return false;
            if (($cf['id'] ?? null) === $wanted['id']) $matches[] = $cf['value'] ?? null;
        }
        return count($matches) === 1 && $matches[0] === $wanted['fieldValue'];
    }

    private function writeResult(string $decision, string $reason, bool $attempted, int $http = 0, ?string $retryAfter = null): array
    {
        // Intentionally omit request and response bodies (may contain personal data).
        return ['decision'=>$decision, 'reason'=>$reason, 'attempted'=>$attempted, 'http'=>$http, 'retry_after'=>$retryAfter];
    }

    private function update(string $kind, string $id, array $payload): array
    {
        $this->validateWrite($kind, $id, $payload);
        if ($this->mode === 'dry_run') return $this->writeResult('simulated', 'dry_run', false);
        if ($this->writeBlocked) return $this->writeResult('deferred', 'write_verification_required', false);
        $path = ($kind === 'contact' ? '/contacts/' : '/opportunities/') . rawurlencode($id);
        try {
            $r = $this->requestRaw('PUT', $path, $payload);
        } catch (ApiFailure $e) {
            $diagnostic=['diagnostic'=>DiagnosticContext::fromException('reconciliation','write_'.$kind,$e)];
            if ($e->status === 0 && in_array($e->reason, ['budget_exhausted','shared_budget_exhausted','priority_yield','deadline','coordination_error','day_changed'], true)) return $this->writeResult('deferred', $e->reason, false, 0, $e->retryAfter)+$diagnostic;
            if ($e->reason === 'coordination_error' && $e->status === 429) return $this->writeResult('rate_limited', $e->reason, true, 429, $e->retryAfter)+$diagnostic;
            if ($e->reason === 'cooldown_required') return $this->writeResult('rate_limited', $e->reason, false, 0, $e->retryAfter)+$diagnostic;
            if ($e->reason === 'rate_limit') return $this->writeResult('rate_limited', $e->reason, true, $e->status, $e->retryAfter)+$diagnostic;
            if ($e->reason === 'http_error' && in_array($e->status, [400,401,403,404,422], true)) {
                return $this->writeResult('rejected', 'http_error', true, $e->status)+$diagnostic;
            }
            // Timeout, unknown transport, 5xx, malformed successful response:
            // do not retry, and prevent further writes on this client instance.
            $this->writeBlocked = true;
            return $this->writeResult('verification_required', $e->reason, true, $e->status)+$diagnostic;
        } catch (\Throwable $e) {
            // No exception text or response body exposed. Caller must stop and reconcile again.
            $this->writeBlocked = true;
            return $this->writeResult('verification_required', 'unexpected_write_failure', true)+
                ['diagnostic'=>DiagnosticContext::fromException('reconciliation','write_'.$kind,$e)];
        }
        if (!$this->matchesWrite($kind, $id, $payload, $r['json'])) {
            $this->writeBlocked = true;
            return $this->writeResult('verification_required', 'write_response_unconfirmed', true, $r['status']);
        }
        return $this->writeResult('acknowledged', 'write_acknowledged', true, $r['status']);
    }

    public function updateContact(string $id, array $payload): array
    {
        return $this->update('contact', $id, $payload);
    }

    public function updateOpportunity(string $id, array $payload): array
    {
        return $this->update('opportunity', $id, $payload);
    }
}
