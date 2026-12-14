<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__ . '/identity_resolver.php';

/** RC3.2 B1: pure, read-only identity evidence. No API, disk or runner calls. */
final class MembershipIdentity
{
    private string $location;
    private string $secret;
    public function __construct(string $location, string $secret)
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$location) || strlen($secret)<32) throw new \InvalidArgumentException('invalid_membership_scope');
        $this->location=$location; $this->secret=$secret;
    }
    public function location(): string { return $this->location; }
    public function token(string $field,string $normalized): string
    {
        if (!in_array($field,['email','phone'],true)||$normalized==='') throw new \InvalidArgumentException('invalid_membership_identifier');
        return hash_hmac('sha256',json_encode(['membership-v1',$this->location,$field,$normalized],JSON_THROW_ON_ERROR),$this->secret);
    }
    public function source(int $project,array $row): array
    {
        if ((int)($row['proyecto_id']??0)!==$project) throw new \InvalidArgumentException('unexpected_project');
        $key=identityKey($project,$row['id']??null);
        $tokens=['email'=>[],'phone'=>[]];
        foreach (['email'=>identityEmails($row['emails']??null),'phone'=>identityPhones($row['telefonos']??null)] as $kind=>$values) {
            foreach ($values as $v) $tokens[$kind][]=$this->token($kind,$v);
            sort($tokens[$kind],SORT_STRING);
        }
        $fingerprint=hash_hmac('sha256',json_encode(['membership-source-v1',$this->location,$key,$tokens],JSON_THROW_ON_ERROR),$this->secret);
        return ['key'=>$key,'location'=>$this->location,'fingerprint'=>$fingerprint,'tokens'=>$tokens];
    }
}

/** Build a single location snapshot from a cursor traversal. Caller must validate
 * HTTP/envelopes and cursor progression before supplying pages. A failed builder
 * is never reusable. Empty or partial inventory is not negative evidence. */
final class MembershipIndex
{
    private MembershipIdentity $identity;
    private string $generation;
    private int $startedAt;
    private ?int $total=null;
    private array $seen=[];
    private array $index=['email'=>[],'phone'=>[]];
    private bool $sealed=false;
    private bool $failed=false;
    private ?int $finishedAt=null;
    public function __construct(MembershipIdentity $identity,string $generation,int $startedAt)
    {
        if (!preg_match('/^[a-f0-9]{32}$/D',$generation)||$startedAt<1) throw new \InvalidArgumentException('invalid_membership_generation');
        $this->identity=$identity;$this->generation=$generation;$this->startedAt=$startedAt;
    }
    private function fail(string $code): void { $this->failed=true; throw new \DomainException($code); }
    public function abort(): void { $this->failed=true; }
    public function addPage(array $contacts,int $total,int $observedAt): void
    {
        if ($this->failed||$this->sealed) $this->fail('membership_snapshot_closed');
        if (!array_is_list($contacts)||$total<0||$observedAt<$this->startedAt||($this->finishedAt!==null&&$observedAt<$this->finishedAt)) $this->fail('membership_invalid_page');
        if ($this->total!==null&&$total!==$this->total) $this->fail('membership_total_changed');
        $this->total=$total;$this->finishedAt=$observedAt;
        foreach ($contacts as $c) {
            if (!is_array($c)||!is_string($c['id']??null)||!preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$c['id'])|| (array_key_exists('locationId',$c)&&$c['locationId']!==$this->identity->location())) $this->fail('membership_invalid_contact_scope');
            $id=$c['id'];
            if (isset($this->seen[$id])) $this->fail('membership_duplicate_contact');
            $this->seen[$id]=true;
            foreach (['email'=>'additionalEmails','phone'=>'additionalPhones'] as $field=>$extra) {
                // A missing primary may represent no primary; a missing additional
                // collection is not certified coverage. Reject malformed values.
                $raw=$c[$field]??null;
                if ($raw!==null&&!is_string($raw)) $this->fail('membership_invalid_identifier');
                if (!array_key_exists($extra,$c)||!is_array($c[$extra])||!array_is_list($c[$extra])) $this->fail('membership_incomplete_identifiers');
                $values=$raw===null?[]:[$raw];
                foreach ($c[$extra] as $entry) {
                    $v=is_string($entry)?$entry:(is_array($entry)?($entry[$field]??null):null);
                    if (!is_string($v)) $this->fail('membership_invalid_identifier');
                    $values[]=$v;
                }
                foreach ($values as $value) {
                    $normalized=$field==='email'?identityEmails($value):identityPhones($value);
                    foreach ($normalized as $v) $this->index[$field][$this->identity->token($field,$v)][$id]=true;
                }
            }
        }
        if (count($this->seen)>$total) $this->fail('membership_count_exceeded');
        if ($contacts===[]) {
            if ($total===0||count($this->seen)!==$total) $this->fail('membership_incomplete_inventory');
            $this->sealed=true;
        }
    }
    public function complete(): bool { return $this->sealed&&!$this->failed; }
    public function classify(int $project,array $row,IdentityIndex $sourceIndex,int $now,int $maxAge): array
    {
        if ($maxAge<1||$now<1) throw new \InvalidArgumentException('invalid_membership_clock');
        $s=$this->identity->source($project,$row);
        $base=['location'=>$s['location'],'key'=>$s['key'],'fingerprint'=>$s['fingerprint'],'generation'=>$this->generation,'observed_at'=>$this->startedAt,'valid_until'=>$this->startedAt+$maxAge];
        $result=static function(string $status,string $reason)use($base):array {return $base+['status'=>$status,'reason'=>$reason];};
        if ($sourceIndex->conflicts($row)['reasons']) return $result('membership_conflict','source_identity_conflict');
        if (!$s['tokens']['email']&&!$s['tokens']['phone']) return $result('membership_unknown','no_identifiers');
        if (!$this->complete()) return $result('membership_unknown','inventory_incomplete');
        if ($now<$this->finishedAt||$now-$this->startedAt>=$maxAge) return $result('membership_unknown','inventory_expired');
        $matches=['email'=>[],'phone'=>[]];
        foreach ($s['tokens'] as $kind=>$tokens) foreach ($tokens as $t) $matches[$kind]+=$this->index[$kind][$t]??[];
        $ids=$matches['email']+$matches['phone'];
        if (!$ids) return $result('membership_not_found','no_identifier_match');
        if (count($ids)>1) return $result('membership_conflict','multiple_destination_candidates');
        // A candidate is not a verified project opportunity or write authorization.
        return $result('membership_candidate','unique_contact_candidate')+['contact_id'=>(string)array_key_first($ids)];
    }
}

/** Policy is a proposal only. Integration must preserve source eligibility,
 * enforce the feature flag and never resolve a reconciliation checkpoint on a miss. */
final class MembershipPolicy
{
    public static function reviewDelay(int $misses): int
    {
        if ($misses<1) throw new \InvalidArgumentException('invalid_membership_misses');
        return $misses===1?3600:($misses===2?21600:86400);
    }
    public static function plan(array $evidence,?array $prior,int $now,string $mode='shadow'): array
    {
        if (!in_array($mode,['off','shadow'],true)||$now<1) throw new \InvalidArgumentException('invalid_membership_policy');
        $base=['action'=>'reconcile_normally','would_defer'=>false,'misses'=>0,'next_review_at'=>null];
        if ($mode==='off'||($evidence['status']??null)!=='membership_not_found') return $base;
        foreach (['location','key','fingerprint','generation'] as $field) if (!is_string($evidence[$field]??null)||$evidence[$field]==='') throw new \InvalidArgumentException('invalid_membership_evidence');
        if (!is_int($evidence['observed_at']??null)||$evidence['observed_at']<1||$evidence['observed_at']>$now||!is_int($evidence['valid_until']??null)||$evidence['valid_until']<=$evidence['observed_at']) throw new \InvalidArgumentException('invalid_membership_evidence');
        if ($now>=$evidence['valid_until']) return $base;
        $same=$prior!==null&&($prior['status']??null)==='membership_not_found';
        foreach (['location','key','fingerprint'] as $field) $same=$same&&($prior[$field]??null)===$evidence[$field];
        if ($same) {
            if (!is_int($prior['misses']??null)||$prior['misses']<1||!is_int($prior['next_review_at']??null)||!is_int($prior['observed_at']??null)||!is_string($prior['generation']??null)) throw new \InvalidArgumentException('invalid_membership_prior');
            if ($prior['observed_at']>$now||$prior['next_review_at']<=$prior['observed_at']||$prior['next_review_at']-$prior['observed_at']>86400) throw new \InvalidArgumentException('invalid_membership_prior');
            if ($prior['generation']===$evidence['generation']) {
                // Reading one generation again must not extend its deadline.
                if ($prior['observed_at']!==$evidence['observed_at']) throw new \InvalidArgumentException('invalid_membership_generation');
                return ['action'=>'reconcile_normally','would_defer'=>$now<$prior['next_review_at'],'misses'=>$prior['misses'],'next_review_at'=>$prior['next_review_at']];
            }
            if ($evidence['observed_at']<=$prior['observed_at']) return $base;
            if ($now<$prior['next_review_at']) return ['action'=>'reconcile_normally','would_defer'=>true,'misses'=>$prior['misses'],'next_review_at'=>$prior['next_review_at']];
            if ($evidence['observed_at']<$prior['next_review_at']) return $base;
        }
        $misses=$same?min(3,$prior['misses']+1):1;
        // Anchor to snapshot start, not evaluation time. No perpetual extension
        // from a cached snapshot. A new snapshot is new evidence, not a retry.
        $next=$evidence['observed_at']+self::reviewDelay($misses);
        return ['action'=>'reconcile_normally','would_defer'=>$now<$next,'misses'=>$misses,'next_review_at'=>$next];
    }
}
