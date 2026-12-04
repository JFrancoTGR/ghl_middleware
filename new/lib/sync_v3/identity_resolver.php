<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__ . '/ghl_client.php';

function identityKey(int $projectId, $id): string
{
    $raw = is_int($id) || is_string($id) ? (string)$id : '';
    if ($projectId <= 0 || !preg_match('/^[1-9][0-9]*$/D', $raw) || (string)(int)$raw !== $raw) {
        throw new \InvalidArgumentException('invalid_capisoft_identity');
    }
    return $projectId . ':' . $raw;
}

function identityEmails($raw): array
{
    if (!is_string($raw)) return [];
    $out = [];
    foreach (preg_split('/[;,]+/', $raw) as $part) {
        $email = strtolower(trim($part));
        if (filter_var($email, FILTER_VALIDATE_EMAIL)) $out[$email] = $email;
    }
    return array_values($out);
}

function identityPhones($raw): array
{
    if (!is_string($raw)) return [];
    $out = [];
    foreach (preg_split('/[;,]+/', $raw) as $part) {
        // Reject extension/letters rather than silently concatenating digits.
        if (!preg_match('/^[\d\s()+.\-]+$/D', trim($part))) continue;
        $digits = preg_replace('/\D/', '', $part);
        if (strlen($digits) === 13 && substr($digits, 0, 3) === '521') $digits = '52' . substr($digits, 3);
        elseif (strlen($digits) === 10 && strpos(trim($part), '+') !== 0) $digits = '52' . $digits;
        if (!preg_match('/^[1-9][0-9]{7,14}$/D', $digits)) continue;
        $out[$digits] = '+' . $digits;
    }
    return array_values($out);
}

// Built from the complete current response, BEFORE partitioning. In-memory only.
// Shared identifiers are warnings requiring review, not proof of duplicate persons.
final class IdentityIndex
{
    private int $projectId;
    private array $rows = [];
    private array $signals = [];
    private array $duplicates = [];
    private array $invalidSignals = [];

    public function __construct(int $projectId, array $allRows)
    {
        $this->projectId = $projectId;
        foreach ($allRows as $row) {
            if (!is_array($row) || (int)($row['proyecto_id'] ?? 0) !== $projectId) continue;
            try { $key = identityKey($projectId, $row['id'] ?? null); }
            catch (\InvalidArgumentException $e) {
                foreach (self::signals($row) as $signal) $this->invalidSignals[$signal] = true;
                continue;
            }
            if (isset($this->rows[$key])) $this->duplicates[$key] = true;
            $this->rows[$key] = true;
            foreach (self::signals($row) as $signal) $this->signals[$signal][$key] = true;
        }
    }

    private static function signals(array $row): array
    {
        $out = [];
        foreach (['prospecto_id' => 'prospect', 'clave' => 'clave'] as $field => $prefix) {
            $v = $row[$field] ?? null;
            if ((is_int($v) || is_string($v)) && trim((string)$v) !== '' && (string)$v !== '0') $out[] = $prefix . ':' . trim((string)$v);
        }
        foreach (identityEmails($row['emails'] ?? null) as $v) $out[] = 'email:' . $v;
        foreach (identityPhones($row['telefonos'] ?? null) as $v) $out[] = 'phone:' . $v;
        return $out;
    }

    public function conflicts(array $row): array
    {
        if ((int)($row['proyecto_id'] ?? 0) !== $this->projectId) throw new \InvalidArgumentException('unexpected_project');
        $key = identityKey($this->projectId, $row['id'] ?? null);
        if (!isset($this->rows[$key])) throw new \InvalidArgumentException('identity_not_indexed');
        $others = []; $reasons = [];
        if (isset($this->duplicates[$key])) $reasons['duplicate_id'] = true;
        foreach (self::signals($row) as $signal) {
            $kind = strstr($signal, ':', true);
            if (isset($this->invalidSignals[$signal])) $reasons['invalid_peer_id'] = true;
            foreach ($this->signals[$signal] ?? [] as $other => $_) {
                if ($other !== $key) { $others[$other] = true; $reasons[$kind] = true; }
            }
        }
        $keys = array_keys($others); sort($keys, SORT_STRING);
        $why = array_keys($reasons); sort($why, SORT_STRING);
        return ['keys'=>$keys, 'reasons'=>$why];
    }
}

final class IdentityResolver
{
    private GhlClient $ghl;
    private IdentityIndex $index;
    private string $pipelineId;
    private string $locationId;
    private int $maxSearches;

    public function __construct(GhlClient $ghl, IdentityIndex $index, string $pipelineId, string $locationId, int $maxSearches = 8)
    {
        if ($pipelineId === '' || $locationId === '' || $maxSearches < 1) throw new \InvalidArgumentException('invalid_resolver_config');
        $this->ghl = $ghl; $this->index = $index; $this->pipelineId = $pipelineId; $this->locationId = $locationId; $this->maxSearches = $maxSearches;
    }

    private function result(string $decision, array $extra = []): array
    {
        return ['decision'=>$decision] + $extra;
    }

    private function search(string $field, array $values): array
    {
        $found = [];
        foreach ($values as $value) {
            $j = $this->ghl->searchContacts($field, $value);
            $contacts = $j['contacts'];
            $count = count($contacts);
            // Do not choose first result. Fail closed on evidence of additional pages.
            foreach ([$j['total'] ?? null, $j['totalCount'] ?? null, $j['meta']['total'] ?? null, $j['meta']['totalCount'] ?? null] as $total) {
                if ($total === null) continue;
                if ((!is_int($total) && !(is_string($total) && ctype_digit($total))) || (int)$total < $count) throw new ApiFailure('invalid_contacts_total');
                if ((int)$total > $count) return ['ambiguous'=>true, 'contacts'=>[]];
            }
            if ($count > 1 || !empty($j['hasMore']) || !empty($j['meta']['hasMore']) || !empty($j['nextPage']) || !empty($j['meta']['nextPage'])) return ['ambiguous'=>true, 'contacts'=>[]];
            foreach ($contacts as $contact) {
                if (!is_string($contact['id']) || trim($contact['id']) === '') throw new ApiFailure('invalid_contact_row');
                if (isset($contact['locationId']) && $contact['locationId'] !== $this->locationId) throw new ApiFailure('unexpected_location');
                $found[$contact['id']] = true;
                if (count($found) > 1) return ['ambiguous'=>true, 'contacts'=>[]];
            }
        }
        return ['ambiguous'=>false, 'contacts'=>array_keys($found)];
    }

    public function resolve(array $row): array
    {
        $conflict = $this->index->conflicts($row);
        if ($conflict['reasons']) return $this->result('identity_conflict', ['conflict'=>$conflict]);
        $emails = identityEmails($row['emails'] ?? null);
        $phones = identityPhones($row['telefonos'] ?? null);
        if (!$emails && !$phones) return $this->result('no_identifiers');
        // Preserve V2 email-first policy, but check every email candidate; phone only if all emails miss.
        // Bound worst-case lookups (plus one contact GET) so an item fits the initial historical budget.
        if (count($emails) + count($phones) > $this->maxSearches) return $this->result('identity_review_required', ['reason'=>'too_many_identifiers']);
        try {
            $matchedBy = 'email';
            $match = $this->search('email', $emails);
            if ($match['ambiguous']) return $this->result('ambiguous_contact');
            if (!$match['contacts']) {
                $matchedBy = 'phone';
                $match = $this->search('phone', $phones);
            }
            if ($match['ambiguous']) return $this->result('ambiguous_contact');
            if (!$match['contacts']) return $this->result('contact_not_found');
            $contact = $this->ghl->getContact((string)$match['contacts'][0]);
            if (!isset($contact['opportunities']) || !is_array($contact['opportunities']) || !isList($contact['opportunities'])) throw new ApiFailure('invalid_opportunities_envelope');
            $opps = [];
            foreach ($contact['opportunities'] as $opp) {
                if (!is_array($opp) || !isset($opp['pipelineId'], $opp['id']) || !is_string($opp['pipelineId']) || !is_string($opp['id']) || $opp['id'] === '') throw new ApiFailure('invalid_opportunity_row');
                if ($opp['pipelineId'] !== $this->pipelineId) continue;
                if (isset($opp['contactId']) && $opp['contactId'] !== $contact['id']) throw new ApiFailure('unexpected_opportunity_contact');
                $opps[] = $opp;
            }
            if (count($opps) > 1) return $this->result('ambiguous_opportunity');
            if (!$opps) return $this->result('opportunity_not_found');
            return $this->result('resolved', ['matched_by'=>$matchedBy, 'contact'=>$contact, 'opportunity'=>$opps[0]]);
        } catch (ApiFailure $e) {
            $decision = 'lookup_error';
            if (in_array($e->reason,['budget_exhausted','shared_budget_exhausted'],true)) $decision = 'budget_exhausted';
            elseif ($e->status===0 && in_array($e->reason,['priority_yield','deadline','coordination_error','day_changed'],true)) $decision = 'pending';
            elseif ($e->status===429 || in_array($e->reason, ['rate_limit','cooldown_required'], true)) $decision = 'rate_limited';
            elseif (strpos($e->reason, 'invalid_') === 0 || strpos($e->reason, 'unexpected_') === 0) $decision = 'invalid_response';
            return $this->result($decision, ['reason'=>$e->reason, 'http'=>$e->status, 'retry_after'=>$e->retryAfter]);
        }
    }
}
