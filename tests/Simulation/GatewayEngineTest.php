<?php

/*
 * Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
 */

namespace Erikwang2013\IndustrialProtocols\Tests\Simulation;

use Erikwang2013\IndustrialProtocols\Connection\ConnectionManager;
use Erikwang2013\IndustrialProtocols\Connection\Strategy\LazyStrategy;
use Erikwang2013\IndustrialProtocols\Config\ConfigRepositoryInterface;
use Erikwang2013\IndustrialProtocols\Coroutine\SyncCoroutineAdapter;
use Erikwang2013\IndustrialProtocols\Gateway\GatewayEngine;
use Erikwang2013\IndustrialProtocols\Gateway\GatewayRule;
use Erikwang2013\IndustrialProtocols\Log\NullLogDriver;
use Erikwang2013\IndustrialProtocols\Protocol\ConnectorInterface;
use Erikwang2013\IndustrialProtocols\Protocol\ProtocolInterface;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;

class GatewayEngineTest extends TestCase
{
    public function testAddAndExecuteRule(): void
    {
        // Setup mock connectors
        $sourceConnector = $this->createMock(ConnectorInterface::class);
        $sourceConnector->method('read')->willReturn(['40001' => 42]);
        $sourceConnector->method('isConnected')->willReturn(true);

        $targetConnector = $this->createMock(ConnectorInterface::class);
        $targetConnector->method('write')->willReturn(['ns=1;s=Temp' => 42]);
        $targetConnector->method('isConnected')->willReturn(true);

        // Setup protocol registry with device connections
        $mockProtocol = $this->createMock(ProtocolInterface::class);
        $mockProtocol->method('getName')->willReturn('mock');
        $mockProtocol->method('createConnector')->willReturnOnConsecutiveCalls($sourceConnector, $targetConnector);

        $configRepo = $this->createMock(ConfigRepositoryInterface::class);
        $configRepo->method('getDeviceConfig')->willReturnCallback(function ($deviceId) {
            return ['protocol' => 'mock', 'host' => '127.0.0.1', 'port' => 9999, 'timeout' => 1000];
        });

        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->method('dispatch')->willReturnArgument(0);

        $connectionManager = new ConnectionManager(
            ['mock' => $mockProtocol],
            $configRepo,
            $eventDispatcher,
            new SyncCoroutineAdapter(),
            new NullLogDriver(),
            new LazyStrategy(),
        );

        $engine = new GatewayEngine(
            $connectionManager, $eventDispatcher,
            new SyncCoroutineAdapter(), new NullLogDriver(),
        );

        $rule = new GatewayRule(
            id: 'gw-001',
            sourceDevice: 'plc-001',
            sourcePoint: '40001',
            targetDevice: 'opcua-server',
            targetPoint: 'ns=1;s=Temp',
        );

        $engine->addRule($rule);
        $this->assertCount(1, $engine->getRules());

        $result = $engine->executeOnce('gw-001');
        $this->assertSame('ok', $result['status']);
        $this->assertSame(42, $result['value']);
    }

    public function testCircuitBreakerOpensAfterFailures(): void
    {
        $sourceConnector = $this->createMock(ConnectorInterface::class);
        $sourceConnector->method('read')->willThrowException(new \RuntimeException('Device offline'));
        $sourceConnector->method('isConnected')->willReturn(true);

        $targetConnector = $this->createMock(ConnectorInterface::class);
        $targetConnector->method('isConnected')->willReturn(true);

        $mockProtocol = $this->createMock(ProtocolInterface::class);
        $mockProtocol->method('getName')->willReturn('mock');
        $mockProtocol->method('createConnector')->willReturnOnConsecutiveCalls($sourceConnector, $targetConnector);

        $configRepo = $this->createMock(ConfigRepositoryInterface::class);
        $configRepo->method('getDeviceConfig')->willReturn(['protocol' => 'mock', 'host' => '127.0.0.1', 'port' => 9999, 'timeout' => 1000]);

        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->method('dispatch')->willReturnArgument(0);

        $connectionManager = new ConnectionManager(
            ['mock' => $mockProtocol],
            $configRepo,
            $eventDispatcher,
            new SyncCoroutineAdapter(),
            new NullLogDriver(),
            new LazyStrategy(),
        );

        $engine = new GatewayEngine(
            $connectionManager, $eventDispatcher,
            new SyncCoroutineAdapter(), new NullLogDriver(),
        );

        $rule = new GatewayRule(
            id: 'gw-001',
            sourceDevice: 'plc-001',
            sourcePoint: '40001',
            targetDevice: 'opcua-server',
            targetPoint: 'ns=1;s=Temp',
            failureThreshold: 2,
        );

        $engine->addRule($rule);

        // First failure
        $r1 = $engine->executeOnce('gw-001');
        $this->assertSame('error', $r1['status']);

        // Second failure — should trip circuit breaker
        $r2 = $engine->executeOnce('gw-001');
        $this->assertSame('error', $r2['status']);

        // Third attempt — breaker is open
        $this->expectException(\RuntimeException::class);
        $engine->executeOnce('gw-001');
    }

    public function testTransformFunction(): void
    {
        $sourceConnector = $this->createMock(ConnectorInterface::class);
        $sourceConnector->method('read')->willReturn(['40001' => 100]);
        $sourceConnector->method('isConnected')->willReturn(true);

        $targetConnector = $this->createMock(ConnectorInterface::class);
        $targetConnector->expects($this->once())
            ->method('write')
            ->with('ns=1;s=Scaled', [50]);
        $targetConnector->method('isConnected')->willReturn(true);

        $mockProtocol = $this->createMock(ProtocolInterface::class);
        $mockProtocol->method('getName')->willReturn('mock');
        $mockProtocol->method('createConnector')->willReturnOnConsecutiveCalls($sourceConnector, $targetConnector);

        $configRepo = $this->createMock(ConfigRepositoryInterface::class);
        $configRepo->method('getDeviceConfig')->willReturn(['protocol' => 'mock', 'host' => '127.0.0.1', 'port' => 9999, 'timeout' => 1000]);

        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->method('dispatch')->willReturnArgument(0);

        $connectionManager = new ConnectionManager(
            ['mock' => $mockProtocol],
            $configRepo,
            $eventDispatcher,
            new SyncCoroutineAdapter(),
            new NullLogDriver(),
            new LazyStrategy(),
        );

        $engine = new GatewayEngine(
            $connectionManager, $eventDispatcher,
            new SyncCoroutineAdapter(), new NullLogDriver(),
        );

        $rule = new GatewayRule(
            id: 'gw-scaled',
            sourceDevice: 'plc-001',
            sourcePoint: '40001',
            targetDevice: 'opcua-server',
            targetPoint: 'ns=1;s=Scaled',
            transform: fn($v) => $v / 2,
        );

        $engine->addRule($rule);
        $result = $engine->executeOnce('gw-scaled');
        $this->assertSame('ok', $result['status']);
        $this->assertSame(50, $result['value']);
    }

    public function testWriteUsesPointAndValuesContract(): void
    {
        $source = $this->createMock(ConnectorInterface::class);
        $source->method('read')->willReturn(['40001' => 100]);

        $writes = [];
        $target = $this->createMock(ConnectorInterface::class);
        $target->method('write')->willReturnCallback(function ($points, $values) use (&$writes) {
            $points = is_array($points) ? $points : [$points];
            foreach ($points as $i => $point) {
                $writes[$point] = $values[$point] ?? $values[$i] ?? null;
            }
            return $writes;
        });

        $engine = $this->engineWith($source, $target);
        $engine->addRule(new GatewayRule('contract', 'plc-001', '40001', 'opcua-server', 'ns=1;s=Temp'));

        $result = $engine->executeOnce('contract');
        $this->assertSame('ok', $result['status']);
        $this->assertSame(['ns=1;s=Temp' => 100], $writes);
    }

    public function testPollRuleRespectsInterval(): void
    {
        $source = $this->createMock(ConnectorInterface::class);
        $source->method('read')->willReturn(['40001' => 1]);
        $target = $this->createMock(ConnectorInterface::class);
        $target->expects($this->once())->method('write');

        $engine = $this->engineWith($source, $target);
        $engine->addRule(new GatewayRule('interval', 'plc-001', '40001', 'opcua-server', 'ns=1;s=Temp', interval: 60000));

        $engine->tick();
        $engine->tick();
    }

    public function testChangeRuleRunsOnTickAndSkipsUnchanged(): void
    {
        $source = $this->createMock(ConnectorInterface::class);
        $source->method('read')->willReturnOnConsecutiveCalls(
            ['40001' => 1],
            ['40001' => 1],
            ['40001' => 2],
        );
        $target = $this->createMock(ConnectorInterface::class);
        $target->expects($this->exactly(2))->method('write');

        $engine = $this->engineWith($source, $target);
        $engine->addRule(new GatewayRule('change', 'plc-001', '40001', 'opcua-server', 'ns=1;s=Temp', trigger: 'change', interval: 0));

        $engine->tick();
        $engine->tick();
        $engine->tick();
    }

    public function testChangeRuleRetriesAfterFailedWrite(): void
    {
        $source = $this->createMock(ConnectorInterface::class);
        $source->method('read')->willReturn(['40001' => 2]);
        $target = $this->createMock(ConnectorInterface::class);
        $attempt = 0;
        $target->expects($this->exactly(2))->method('write')->willReturnCallback(function () use (&$attempt) {
            if (++$attempt === 1) {
                throw new \RuntimeException('offline');
            }
            return ['ns=1;s=Temp' => 2];
        });

        $engine = $this->engineWith($source, $target);
        $engine->addRule(new GatewayRule('retry', 'plc-001', '40001', 'opcua-server', 'ns=1;s=Temp', trigger: 'change', interval: 0));

        $first = $engine->tick();
        $second = $engine->tick();

        $this->assertSame('error', $first['retry']['status']);
        $this->assertSame('ok', $second['retry']['status']);
    }

    public function testCronRuleRunsOnTick(): void
    {
        $source = $this->createMock(ConnectorInterface::class);
        $source->method('read')->willReturn(['40001' => 1]);
        $target = $this->createMock(ConnectorInterface::class);
        $target->expects($this->once())->method('write');

        $engine = $this->engineWith($source, $target);
        $engine->addRule(new GatewayRule('cron', 'plc-001', '40001', 'opcua-server', 'ns=1;s=Temp', trigger: 'cron', interval: 0, cronExpression: '* * * * *'));

        $engine->tick();
    }

    public function testCronExpressionMatching(): void
    {
        $engine = $this->engineWith(
            $this->createMock(ConnectorInterface::class),
            $this->createMock(ConnectorInterface::class),
        );
        $match = new \ReflectionMethod($engine, 'cronMatches');
        $at = new \DateTimeImmutable('2026-11-05 12:30:00'); // Thursday

        $this->assertTrue($match->invoke($engine, '30 12 * * *', $at));
        $this->assertTrue($match->invoke($engine, '*/15 * * * *', $at));
        $this->assertFalse($match->invoke($engine, '0 12 * * *', $at));
        $this->assertFalse($match->invoke($engine, '0 0 31 2 *', $at));
        $this->assertTrue($match->invoke($engine, '30 12 6 11 4', $at)); // day-of-week OR
        $this->assertFalse($match->invoke($engine, '30 12 6 11 3', $at));
    }

    private function engineWith(ConnectorInterface $source, ConnectorInterface $target): GatewayEngine
    {
        $protocol = $this->createMock(ProtocolInterface::class);
        $protocol->method('createConnector')->willReturnOnConsecutiveCalls($source, $target);

        $configRepo = $this->createMock(ConfigRepositoryInterface::class);
        $configRepo->method('getDeviceConfig')->willReturn(['protocol' => 'mock', 'host' => '127.0.0.1', 'port' => 0]);

        $events = new class implements EventDispatcherInterface {
            public function dispatch(object $event): object { return $event; }
        };

        $connections = new ConnectionManager(
            ['mock' => $protocol],
            $configRepo,
            $events,
            new SyncCoroutineAdapter(),
            new NullLogDriver(),
            new LazyStrategy(),
        );

        return new GatewayEngine($connections, $events, new SyncCoroutineAdapter(), new NullLogDriver());
    }
}
