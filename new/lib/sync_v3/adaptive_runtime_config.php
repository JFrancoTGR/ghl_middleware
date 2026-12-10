<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__.'/bounded_service_policy.php';

// D5a: pure validation and offline location audit. No clocks, IO, locks or
// activation. A valid policy is NOT a runtime authorization.
final class AdaptiveRuntimeConfig
{
    public const DEFAULTS=[
        'adaptive_priority_enabled'=>false,
        'adaptive_priority_thresholds'=>AdaptivePriorityPolicy::DEFAULT_THRESHOLDS,
        'adaptive_max_promoted_grants'=>2,
        'adaptive_max_promoted_requests'=>10,
        'adaptive_requests_per_promotion'=>5,
    ];

    public static function normalize(array $coordination):array
    {
        // Missing keys are legacy-compatible, explicit nulls are not defaults.
        $p=array_replace(self::DEFAULTS,array_intersect_key($coordination,self::DEFAULTS));
        $enabled=$p['adaptive_priority_enabled'];
        if (!is_bool($enabled)) throw new \InvalidArgumentException('invalid_adaptive_priority_flag');
        $thresholds=$p['adaptive_priority_thresholds'];
        if (!is_array($thresholds)) throw new \InvalidArgumentException('invalid_adaptive_thresholds');
        new AdaptivePriorityPolicy($thresholds);
        // Canonical lane order, including when the user reordered the mapping.
        $p['adaptive_priority_thresholds']=array_replace(AdaptivePriorityPolicy::DEFAULT_THRESHOLDS,$thresholds);
        foreach (['adaptive_max_promoted_grants','adaptive_max_promoted_requests','adaptive_requests_per_promotion'] as $key) {
            if (!is_int($p[$key])) throw new \InvalidArgumentException('invalid_service_limits');
        }
        // Reuse D4a's exact bounds; this synthetic scope is never persisted.
        new BoundedServicePolicy('validation', [1], $p['adaptive_max_promoted_grants'],
            $p['adaptive_max_promoted_requests'],$p['adaptive_requests_per_promotion']);
        if ($enabled&&(($coordination['demand_aware_admission']??null)!==true||
            ($coordination['service_memory_enabled']??null)!==true)) {
            throw new \InvalidArgumentException('adaptive_priority_requires_memory_and_demand');
        }
        return $p;
    }

    // Temporary hard guard in BOTH entry paths. Never allow a partially wired
    // adaptive runtime to silently run nominal or publish adaptive metadata.
    public static function assertRuntimeDisabled(array $coordination):void
    {
        if (self::normalize($coordination)['adaptive_priority_enabled']) {
            throw new \LogicException('adaptive_priority_runtime_not_integrated');
        }
    }

    // Offline audit: caller supplies the authoritative complete project roster
    // and effective configurations for ONE location. Includes disabled projects.
    // Not a proof of the config used by other processes or of deployment state.
    public static function auditLocation(string $location,array $expectedProjects,array $configs):array
    {
        $scope=ServiceMemory::initial($location,1,'stage_daily','productive');
        if (!$expectedProjects||count($expectedProjects)>1000||!array_is_list($expectedProjects)) {
            throw new \InvalidArgumentException('invalid_adaptive_project_roster');
        }
        foreach ($expectedProjects as $id) if (!is_int($id)||$id<1) throw new \InvalidArgumentException('invalid_adaptive_project_roster');
        if (count(array_unique($expectedProjects))!==count($expectedProjects)) throw new \InvalidArgumentException('invalid_adaptive_project_roster');
        sort($expectedProjects,SORT_NUMERIC);
        $seen=[];$common=null;
        foreach ($configs as $config) {
            if (!is_array($config)||!is_int($config['project_id']??null)||
                !in_array($config['project_id'],$expectedProjects,true)||isset($seen[$config['project_id']])||
                ($config['ghl_location_id']??null)!==$location||!is_array($config['coordination']??null)) {
                throw new \InvalidArgumentException('invalid_adaptive_location_config');
            }
            $seen[$config['project_id']]=true;
            $p=self::normalize($config['coordination']);
            if ($common!==null&&$p!==$common) throw new \InvalidArgumentException('adaptive_location_policy_mismatch');
            $common=$p;
        }
        $actual=array_keys($seen);sort($actual,SORT_NUMERIC);
        if ($actual!==$expectedProjects) throw new \InvalidArgumentException('incomplete_adaptive_location_roster');
        return ['location_hash'=>$scope['location_hash'],'projects'=>$expectedProjects,'policy'=>$common];
    }
}
