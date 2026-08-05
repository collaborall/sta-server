<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Services\Conformance\AssertionResult;
use Collaborall\TestbedSensordataServer\Services\Conformance\ConformanceRunner;
use Collaborall\TestbedSensordataServer\Services\Conformance\ConformanceScenarioContract;
use Collaborall\TestbedSensordataServer\Services\Conformance\ScenarioResult;
use Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios\RequestEncodingScenario;
use Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios\ResponseEncodingScenario;
use Collaborall\TestbedSensordataServer\Services\Conformance\StaClient;
use Collaborall\TestbedSensordataServer\Services\Conformance\Status;
use Illuminate\Http\Client\Factory as HttpFactory;

/*
 * STA-013 — the runner is a pure orchestrator. We feed it a list of
 * stub scenarios and assert the rollup + per-result wiring is intact.
 */

/**
 * @param list<string> $entities
 */
function makeStub(string $name, string $class, Status $status, array $entities = []): ConformanceScenarioContract
{
    return new readonly class($name, $class, $status, $entities) implements ConformanceScenarioContract
    {
        public function __construct(
            private string $n,
            private string $c,
            private Status $s,
            /** @var list<string> */
            private array $e,
        ) {}

        public function name(): string
        {
            return $this->n;
        }

        public function conformanceClass(): string
        {
            return $this->c;
        }

        public function entities(): array
        {
            return $this->e;
        }

        public function run(StaClient $sta, ?StaClient $oracle = null): ScenarioResult
        {
            return new ScenarioResult(
                name: $this->n,
                conformanceClass: $this->c,
                status: $this->s,
                assertions: [new AssertionResult('stub', $this->s, 'ran')],
            );
        }
    };
}

it('runs every registered scenario in order', function (): void {
    $sta = new StaClient(new HttpFactory, 'http://localhost/v1.1/');
    $runner = new ConformanceRunner([
        makeStub('A', 'Core / Sensing', Status::Pass),
        makeStub('B', 'Response encoding', Status::Pass),
    ], $sta);

    $results = $runner->run();

    expect($results)->toHaveCount(2);
    expect($results[0]->name)->toBe('A');
    expect($results[1]->name)->toBe('B');
});

it('rolls up to fail when any scenario fails', function (): void {
    $sta = new StaClient(new HttpFactory, 'http://localhost/v1.1/');
    $runner = new ConformanceRunner([
        makeStub('A', 'Core / Sensing', Status::Pass),
        makeStub('B', 'CUD', Status::Fail),
    ], $sta);

    $results = $runner->run();

    expect(ConformanceRunner::rollup($results))->toBe(Status::Fail);
});

it('rolls up to partial when partials exist but no failures', function (): void {
    $sta = new StaClient(new HttpFactory, 'http://localhost/v1.1/');
    $runner = new ConformanceRunner([
        makeStub('A', 'Core / Sensing', Status::Pass),
        makeStub('B', 'CUD', Status::Partial),
    ], $sta);

    $results = $runner->run();

    expect(ConformanceRunner::rollup($results))->toBe(Status::Partial);
});

it('defaults() filters per-entity scenarios but keeps wire-shape scenarios', function (): void {
    $sta = new StaClient(new HttpFactory, 'http://localhost/v1.1/');

    $allRunner = ConformanceRunner::defaults($sta);
    // reason: Sensors is in CoreSensing's entity-set list but not in any
    // of the per-Things OData scenarios, so filtering by Sensors drops
    // ResourcePath/CUD/Filter/OrderBy/Select while keeping the entity-less
    // wire-shape scenarios (request/response encoding).
    $sensorsOnly = ConformanceRunner::defaults($sta, null, ['Sensors']);

    expect(count($allRunner->scenarios()))->toBeGreaterThan(count($sensorsOnly->scenarios()));

    $sensorsClasses = array_map(static fn (ConformanceScenarioContract $s): string => $s::class, $sensorsOnly->scenarios());
    // request-encoding and response-encoding have no pinned entities and must remain
    expect($sensorsClasses)->toContain(RequestEncodingScenario::class);
    expect($sensorsClasses)->toContain(ResponseEncodingScenario::class);
});

it('Status::worseThan promotes severity correctly', function (): void {
    expect(Status::Fail->worseThan(Status::Pass))->toBeTrue();
    expect(Status::Partial->worseThan(Status::Pass))->toBeTrue();
    expect(Status::Pass->worseThan(Status::Pass))->toBeFalse();
    expect(Status::Pass->worseThan(Status::Fail))->toBeFalse();
});
