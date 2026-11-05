<?php

/*
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

namespace Erikwang2013\IndustrialProtocols\Gateway;

use Erikwang2013\IndustrialProtocols\Connection\ConnectionManager;
use Erikwang2013\IndustrialProtocols\Log\LogDriverInterface;
use Erikwang2013\IndustrialProtocols\Coroutine\CoroutineAdapterInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Erikwang2013\IndustrialProtocols\Event\GatewayRuleStartedEvent;
use Erikwang2013\IndustrialProtocols\Event\GatewayRuleCompletedEvent;
use Erikwang2013\IndustrialProtocols\Event\GatewayRuleFailedEvent;
use Erikwang2013\IndustrialProtocols\Event\GatewayCircuitBreakerEvent;

class GatewayEngine
{
    /** @var array<string, GatewayRule> */
    private array $rules = [];

    /** @var array<string, CircuitBreaker> */
    private array $breakers = [];

    /** @var array<string, array{source: mixed, target: mixed}> */
    private array $lastValues = [];

    /** @var array<string, int> */
    private array $lastRunAt = [];

    /** @var array<string, string> */
    private array $lastCronMinute = [];

    private bool $running = false;

    public function __construct(
        private ConnectionManager $connectionManager,
        private EventDispatcherInterface $eventDispatcher,
        private CoroutineAdapterInterface $coroutine,
        private LogDriverInterface $log,
    ) {}

    public function addRule(GatewayRule $rule): void
    {
        unset($this->lastValues[$rule->id], $this->lastRunAt[$rule->id], $this->lastCronMinute[$rule->id]);
        $this->rules[$rule->id] = $rule;
        $this->breakers[$rule->id] = new CircuitBreaker(
            $rule->id,
            $rule->failureThreshold,
            $rule->cooldownSeconds,
        );
    }

    public function removeRule(string $ruleId): void
    {
        unset(
            $this->rules[$ruleId],
            $this->breakers[$ruleId],
            $this->lastValues[$ruleId],
            $this->lastRunAt[$ruleId],
            $this->lastCronMinute[$ruleId],
        );
    }

    /** @return array<string, GatewayRule> */
    public function getRules(): array
    {
        return $this->rules;
    }

    /**
     * Execute all due rules once.
     * For coroutine environments, rules execute in parallel.
     */
    public function tick(): array
    {
        $results = [];
        $tasks = [];
        $taskIds = [];
        $now = new \DateTimeImmutable();
        $nowMs = (int) floor(microtime(true) * 1000);

        foreach ($this->rules as $ruleId => $rule) {
            if ($rule->trigger === 'cron') {
                if ($rule->cronExpression === null || !$this->cronMatches($rule->cronExpression, $now)) continue;
                $minute = $now->format('Y-m-d H:i');
                if (($this->lastCronMinute[$ruleId] ?? null) === $minute) continue;
                $this->lastCronMinute[$ruleId] = $minute;
            } else {
                if ($nowMs - ($this->lastRunAt[$ruleId] ?? 0) < $rule->interval) continue;
                $this->lastRunAt[$ruleId] = $nowMs;
            }

            $breaker = $this->breakers[$ruleId];
            if ($breaker->isOpen()) continue;

            $taskIds[] = $ruleId;
            $tasks[] = function () use ($rule, $breaker) {
                return $this->executeRule($rule, $breaker);
            };
        }

        if (!empty($tasks)) {
            $taskResults = $this->coroutine->parallel($tasks);
            foreach ($taskIds as $i => $ruleId) {
                $results[$ruleId] = $taskResults[$i] ?? ['status' => 'error', 'rule' => $ruleId, 'error' => 'No result'];
            }
        }

        return $results;
    }

    /**
     * Run the gateway in a loop with the given interval.
     */
    public function run(int $tickIntervalMs = 100): void
    {
        $this->running = true;
        while ($this->running) {
            $this->tick();
            $this->coroutine->sleep($tickIntervalMs / 1000.0);
        }
    }

    public function stop(): void
    {
        $this->running = false;
    }

    private function executeRule(GatewayRule $rule, CircuitBreaker $breaker): array
    {
        $start = microtime(true);

        try {
            $this->eventDispatcher->dispatch(new GatewayRuleStartedEvent(
                $rule->id, $rule->sourceDevice, $rule->targetDevice,
            ));

            // Read from source
            $sourceConn = $this->connectionManager->getConnection($rule->sourceDevice);
            if (!$sourceConn) {
                $sourceConn = $this->connectionManager->connect($rule->sourceDevice);
            }
            $sourceData = $sourceConn->read($rule->sourcePoint);

            // For 'change' trigger: skip if value hasn't changed
            $currentSource = $sourceData[$rule->sourcePoint] ?? null;
            if ($rule->trigger === 'change'
                && array_key_exists($rule->id, $this->lastValues)
                && $this->lastValues[$rule->id]['source'] === $currentSource
            ) {
                return ['status' => 'skipped', 'rule' => $rule->id];
            }

            // Transform
            if (!array_key_exists($rule->sourcePoint, $sourceData)) {
                throw new \RuntimeException("Source point not found in response: {$rule->sourcePoint}");
            }
            $value = $sourceData[$rule->sourcePoint];
            if ($rule->transform !== null) {
                $value = ($rule->transform)($value);
            }

            // Write to target
            $targetConn = $this->connectionManager->getConnection($rule->targetDevice);
            if (!$targetConn) {
                $targetConn = $this->connectionManager->connect($rule->targetDevice);
            }
            $targetConn->write([$rule->targetPoint => $value], []);

            // Record only after a successful write so a failed target retries next tick
            if ($rule->trigger === 'change') {
                $this->lastValues[$rule->id]['source'] = $currentSource;
            }

            $latency = (microtime(true) - $start) * 1000;

            $breaker->recordSuccess();

            $this->eventDispatcher->dispatch(new GatewayRuleCompletedEvent(
                $rule->id, [$rule->sourcePoint => $value], $latency,
            ));

            $this->log->log('DEBUG', "Gateway rule {$rule->id}: {$rule->sourcePoint} → {$rule->targetPoint} = $value ({$latency}ms)");

            return ['status' => 'ok', 'rule' => $rule->id, 'value' => $value, 'latency_ms' => $latency];
        } catch (\Throwable $e) {
            $breaker->recordFailure();

            $this->eventDispatcher->dispatch(new GatewayRuleFailedEvent(
                $rule->id, $e->getMessage(), $breaker->getFailureCount(),
            ));

            if ($breaker->isOpen()) {
                $this->eventDispatcher->dispatch(new GatewayCircuitBreakerEvent($rule->id, 'OPENED'));
                $this->log->log('CRITICAL', "Gateway rule {$rule->id} circuit breaker OPENED after {$breaker->getFailureCount()} failures");
            }

            $this->log->log('ERROR', "Gateway rule {$rule->id} failed: " . $e->getMessage());

            return ['status' => 'error', 'rule' => $rule->id, 'error' => $e->getMessage()];
        }
    }

    /**
     * Execute a single rule immediately (for on-demand use).
     */
    public function executeOnce(string $ruleId): array
    {
        $rule = $this->rules[$ruleId] ?? null;
        if (!$rule) {
            throw new \RuntimeException("Gateway rule not found: $ruleId");
        }
        $breaker = $this->breakers[$ruleId];
        if ($breaker->isOpen()) {
            throw new \RuntimeException("Circuit breaker is open for rule: $ruleId");
        }
        return $this->executeRule($rule, $breaker);
    }

    /**
     * Match a standard 5-field cron expression (minute hour day month weekday).
     */
    private function cronMatches(string $expression, \DateTimeInterface $now): bool
    {
        $fields = preg_split('/\s+/', trim($expression));
        if ($fields === false || count($fields) !== 5) {
            return false;
        }
        [$minute, $hour, $dom, $month, $dow] = $fields;

        if (!$this->cronFieldMatches($minute, (int) $now->format('i'), 0, 59)) {
            return false;
        }
        if (!$this->cronFieldMatches($hour, (int) $now->format('G'), 0, 23)) {
            return false;
        }
        if (!$this->cronFieldMatches($month, (int) $now->format('n'), 1, 12)) {
            return false;
        }

        $domMatch = $this->cronFieldMatches($dom, (int) $now->format('j'), 1, 31);
        $weekday = (int) $now->format('w');
        $dowMatch = $this->cronFieldMatches($dow, $weekday, 0, 7)
            || ($weekday === 0 && $this->cronFieldMatches($dow, 7, 0, 7));

        // Standard cron: day-of-month and day-of-week are OR'ed when both are restricted.
        if (trim($dom) === '*' || trim($dow) === '*') {
            return $domMatch && $dowMatch;
        }
        return $domMatch || $dowMatch;
    }

    private function cronFieldMatches(string $field, int $value, int $min, int $max): bool
    {
        foreach (explode(',', $field) as $part) {
            $step = 1;
            if (str_contains($part, '/')) {
                [$part, $stepValue] = explode('/', $part, 2);
                $step = (int) $stepValue;
                if ($step < 1) {
                    return false;
                }
            }

            if ($part === '*') {
                $start = $min;
                $end = $max;
            } elseif (preg_match('/^(\d+)-(\d+)$/', $part, $matches)) {
                $start = (int) $matches[1];
                $end = (int) $matches[2];
            } elseif (ctype_digit($part)) {
                $start = $end = (int) $part;
            } else {
                return false;
            }

            if ($start < $min || $end > $max || $start > $end) {
                return false;
            }
            if ($value >= $start && $value <= $end && ($value - $start) % $step === 0) {
                return true;
            }
        }
        return false;
    }
}
