<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__ . '/ghl_client.php';

// Shared executor for both engines. Plans are ephemeral, never persisted or replayed.
final class ChangeExecutor
{
    private GhlClient $ghl;
    public function __construct(GhlClient $ghl) { $this->ghl = $ghl; }
    public function mode(): string { return $this->ghl->mode(); }

    // $mayContinue is a future coordination hook: false yields BEFORE the next PUT.
    public function execute(array $operations, ?callable $mayContinue = null): array
    {
        $r = ['operations_planned'=>count($operations),'operations_not_attempted'=>count($operations),
            'writes_succeeded'=>0,'writes_failed'=>0,'operations_simulated'=>0,'results'=>[],
            'stop_reason'=>null,'http'=>null,'retry_after'=>null];
        foreach ($operations as $op) {
            if (!in_array($op['kind'] ?? null,['contact','opportunity'],true) || !is_string($op['id'] ?? null) ||
                !is_array($op['payload'] ?? null) || !is_string($op['action'] ?? null)) throw new \InvalidArgumentException('invalid_change_operation');
        }
        foreach ($operations as $op) {
            if ($mayContinue !== null && !$mayContinue()) { $r['stop_reason']='priority_yield'; break; }
            $result = $op['kind']==='contact' ? $this->ghl->updateContact($op['id'],$op['payload']) : $this->ghl->updateOpportunity($op['id'],$op['payload']);
            $r['results'][] = ['action'=>$op['action']] + $result;
            if ($result['attempted'] || $result['decision']==='simulated') --$r['operations_not_attempted'];
            if ($result['decision']==='acknowledged') { ++$r['writes_succeeded']; continue; }
            if ($result['decision']==='simulated') { ++$r['operations_simulated']; continue; }
            if ($result['attempted']) ++$r['writes_failed'];
            $r['stop_reason']=$result['reason']; $r['http']=$result['http']; $r['retry_after']=$result['retry_after'];
            break;
        }
        return $r;
    }
}
