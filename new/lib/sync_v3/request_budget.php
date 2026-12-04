<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__ . '/http_client.php';

final class RequestBudget
{
    private int $limit;
    private int $used = 0;
    private bool $rateLimited = false;
    public function __construct(int $limit)
    {
        if ($limit < 0) throw new \InvalidArgumentException('budget invalido');
        $this->limit = $limit;
    }
    public function reserve(): void
    {
        if ($this->rateLimited) throw new ApiFailure('cooldown_required');
        if ($this->used >= $this->limit) throw new ApiFailure('budget_exhausted');
        ++$this->used;
    }
    public function markRateLimited(): void { $this->rateLimited = true; }
    public function used(): int { return $this->used; }
    public function remaining(): int { return $this->limit - $this->used; }
}
