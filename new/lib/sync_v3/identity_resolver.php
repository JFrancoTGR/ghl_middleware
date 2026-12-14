<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__ . '/ghl_client.php';
require_once __DIR__ . '/diagnostics.php';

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

    // A missing inventory is unknown, never equivalent to an empty list.
    private function inventory(array $contact): ?array
    {
        if (!array_key_exists('opportunities',$contact)) return null;
        $list=$contact['opportunities'];
        if (!is_array($list)||!isList($list)) throw new ApiFailure('invalid_opportunities_envelope');
        $seen=[];
        foreach ($list as $opp) {
            if (!is_array($opp)||!is_string($opp['id']??null)||!preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$opp['id'])||
                !is_string($opp['pipelineId']??null)||!preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$opp['pipelineId'])) throw new ApiFailure('invalid_opportunity_row');
            if (isset($seen[$opp['id']])) throw new ApiFailure('invalid_opportunity_row');
            $seen[$opp['id']]=true;
            if (array_key_exists('contactId',$opp)&&$opp['contactId']!==$contact['id']) throw new ApiFailure('unexpected_opportunity_contact');
            if (array_key_exists('locationId',$opp)&&$opp['locationId']!==$this->locationId) throw new ApiFailure('unexpected_location');
        }
        return $list;
    }
    private function assertSameInventory(array $a,array $b): void
    {
        $keys=static function(array $list): array {
            $out=[];foreach ($list as $o) $out[$o['id']]=$o['pipelineId'];ksort($out,SORT_STRING);return $out;
        };
        if ($keys($a)!==$keys($b)) throw new ApiFailure('unexpected_opportunity_inventory');
    }
    // Direct GET supplies current contact fields. Search supplies opportunities
    // if GET omits them. Never replace a malformed inventory or merge conflicts.
    private function combine(array $direct,array $search): array
    {
        if ($direct['id']!==$search['id']) throw new ApiFailure('unexpected_contact');
        $a=$this->inventory($direct);$b=$this->inventory($search);
        if ($a!==null&&$b!==null) $this->assertSameInventory($a,$b);
        if ($a===null&&$b===null) throw new ApiFailure('invalid_opportunities_envelope');
        $direct['opportunities']=$a??$b;
        return $direct;
    }
    // Refresh the inventory after a mutation if direct GET omits it. Use a
    // previously successful source identifier; require the same unique contact.
    public function refreshContact(array $lookup, ?callable $mayContinue=null): array
    {
        $id=$lookup['contact']['id'];
        $direct=$this->ghl->getContact($id);
        if ($this->inventory($direct)!==null) return $direct;
        if ($mayContinue!==null&&!$mayContinue()) throw new ApiFailure('priority_yield');
        $match=$this->search($lookup['matched_by'],[$lookup['matched_value']]);
        if ($match['ambiguous']||count($match['contacts'])!==1||$match['contacts'][0]['id']!==$id) throw new ApiFailure('unexpected_contact');
        return $this->combine($direct,$match['contacts'][0]);
    }

    private function search(string $field, array $values): array
    {
        $found = []; $matchedValue=null;
        foreach ($values as $value) {
            $j = $this->ghl->searchContacts($field, $value);
            $contacts = $j['contacts'];
            $count = count($contacts);
            // Do not choose first result. Fail closed on evidence of additional pages.
            foreach ([$j['total'] ?? null, $j['totalCount'] ?? null, $j['meta']['total'] ?? null, $j['meta']['totalCount'] ?? null] as $total) {
                if ($total === null) continue;
                if ((!is_int($total) && !(is_string($total) && ctype_digit($total))) || (int)$total < $count) throw new ApiFailure('invalid_contacts_total');
                if ((int)$total > $count) return ['ambiguous'=>true, 'contacts'=>[], 'detail'=>'additional_contact_pages'];
            }
            if ($count > 1) return ['ambiguous'=>true, 'contacts'=>[], 'detail'=>'multiple_contact_matches'];
            if (!empty($j['hasMore']) || !empty($j['meta']['hasMore']) || !empty($j['nextPage']) || !empty($j['meta']['nextPage'])) return ['ambiguous'=>true, 'contacts'=>[], 'detail'=>'additional_contact_pages'];
            foreach ($contacts as $contact) {
                if (!is_string($contact['id']) || trim($contact['id']) === '') throw new ApiFailure('invalid_contact_row');
                if (isset($contact['locationId']) && $contact['locationId'] !== $this->locationId) throw new ApiFailure('unexpected_location');
                $id=$contact['id'];$list=$this->inventory($contact);
                if (isset($found[$id])) {
                    $previous=$this->inventory($found[$id]);
                    if ($previous!==null&&$list!==null) $this->assertSameInventory($previous,$list);
                    if ($list===null&&$previous!==null) continue;
                }
                $found[$id]=$contact; $matchedValue=$value;
                if (count($found) > 1) return ['ambiguous'=>true, 'contacts'=>[], 'detail'=>'different_contact_matches'];
            }
        }
        return ['ambiguous'=>false, 'contacts'=>array_values($found), 'matched_value'=>$matchedValue];
    }

    public function resolve(array $row): array
    {
        $conflict = $this->index->conflicts($row);
        if ($conflict['reasons']) return $this->result('identity_conflict', ['conflict'=>$conflict]);
        $emails = identityEmails($row['emails'] ?? null);
        $phones = identityPhones($row['telefonos'] ?? null);
        $counts=['email_candidates'=>count($emails),'phone_candidates'=>count($phones)];
        if (!$emails && !$phones) return $this->result('no_identifiers',$counts);
        // Preserve V2 email-first policy, but check every email candidate; phone only if all emails miss.
        // Bound worst-case lookups (plus one contact GET) so an item fits the initial historical budget.
        if (count($emails) + count($phones) > $this->maxSearches) return $this->result('identity_review_required', ['reason'=>'too_many_identifiers']+$counts);
        $operation='search_email';
        try {
            $matchedBy = 'email';
            $match = $this->search('email', $emails);
            if ($match['ambiguous']) return $this->result('ambiguous_contact',['lookup_operation'=>$operation,'lookup_detail'=>$match['detail']??null]+$counts);
            if (!$match['contacts']) {
                $matchedBy = 'phone';$operation='search_phone';
                $match = $this->search('phone', $phones);
            }
            if ($match['ambiguous']) return $this->result('ambiguous_contact',['lookup_operation'=>$operation,'lookup_detail'=>$match['detail']??null]+$counts);
            if (!$match['contacts']) return $this->result('contact_not_found',['lookup_detail'=>'all_identifiers_missed']+$counts);
            $search=$match['contacts'][0];
            $operation='get_contact';
            $contact=$this->combine($this->ghl->getContact($search['id']),$search);
            $opps=[];
            foreach ($contact['opportunities'] as $opp) {
                if ($opp['pipelineId']===$this->pipelineId) $opps[]=$opp;
            }
            if (count($opps) > 1) return $this->result('ambiguous_opportunity',['matching_opportunities'=>count($opps)]+$counts);
            if (!$opps) return $this->result('opportunity_not_found',['matching_opportunities'=>0,'lookup_detail'=>'no_opportunity_in_pipeline']+$counts);
            return $this->result('resolved', ['matched_by'=>$matchedBy, 'matched_value'=>$match['matched_value'], 'contact'=>$contact, 'opportunity'=>$opps[0]]);
        } catch (ApiFailure $e) {
            $decision = 'lookup_error';
            if (in_array($e->reason,['budget_exhausted','shared_budget_exhausted'],true)) $decision = 'budget_exhausted';
            elseif ($e->status===0 && in_array($e->reason,['priority_yield','deadline','coordination_error','day_changed'],true)) $decision = 'pending';
            elseif ($e->status===429 || in_array($e->reason, ['rate_limit','cooldown_required'], true)) $decision = 'rate_limited';
            elseif (strpos($e->reason, 'invalid_') === 0 || strpos($e->reason, 'unexpected_') === 0) $decision = 'invalid_response';
            return $this->result($decision, ['reason'=>$e->reason, 'http'=>$e->status, 'retry_after'=>$e->retryAfter,
                'diagnostic'=>DiagnosticContext::fromException('lookup',$operation,$e),'lookup_operation'=>$operation]+$counts);
        }
    }
}
