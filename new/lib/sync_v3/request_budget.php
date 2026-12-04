<?php
declare(strict_types=1);
namespace SyncV3;

require_once __DIR__ . '/http_client.php';

final class RequestBudget
{
    private int $limit;
    private int $used = 0;
    private bool $rateLimited = false;
    private $beforeRequest;
    private $onRateLimit;
    public function __construct(int $limit, ?callable $beforeRequest = null, ?callable $onRateLimit = null)
    {
        if ($limit < 0) throw new \InvalidArgumentException('budget invalido');
        $this->limit = $limit;
        $this->beforeRequest = $beforeRequest; $this->onRateLimit = $onRateLimit;
    }
    public function reserve(): void
    {
        if ($this->rateLimited) throw new ApiFailure('cooldown_required');
        if ($this->used >= $this->limit) throw new ApiFailure('budget_exhausted');
        if ($this->beforeRequest !== null) ($this->beforeRequest)();
        ++$this->used;
    }
    public function markRateLimited(?string $retryAfter = null): void
    {
        $this->rateLimited = true;
        if ($this->onRateLimit !== null) ($this->onRateLimit)($retryAfter);
    }
    public function used(): int { return $this->used; }
    public function remaining(): int { return $this->limit - $this->used; }
}
