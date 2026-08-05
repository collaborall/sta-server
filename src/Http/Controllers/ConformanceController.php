<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Controllers;

use Carbon\CarbonImmutable;
use Collaborall\TestbedSensordataServer\Entities\ConformanceRun;
use Collaborall\TestbedSensordataServer\Exceptions\BadRequestException;
use Collaborall\TestbedSensordataServer\Exceptions\NotFoundException;
use Collaborall\TestbedSensordataServer\Jobs\RunConformanceJob;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * HTTP wrapper around the ADR-0016 sta:conformance CLI runner.
 *
 * Implements §3 of `docs/management-api-spec.md` (STA-043). Four routes:
 *
 *   POST   /v1.1/conformance/runs                  — queue a new run (sta.write)
 *   GET    /v1.1/conformance/runs                  — list runs (sta.read)
 *   GET    /v1.1/conformance/runs/{id}             — one run with full results (sta.read)
 *   GET    /v1.1/conformance/runs/{id}/report.html — ADR-0016 HTML report (sta.read)
 *
 * The controller stays thin: it validates input, persists state to the
 * `conformance_runs` table, and dispatches `RunConformanceJob` which
 * owns the actual scenario execution. State transitions and report
 * generation live in the job.
 *
 * Gate enforcement lives in the host integration's `StaGate` middleware —
 * `sta.write` for POST, `sta.read` for the three GETs. None of these
 * routes is on the gate's `BYPASS_ROUTES` list (only `/health` is); a
 * caller without the matching ability gets a 403 via the OGC error
 * envelope. ADR-0018 documents the gate-mapping rationale.
 */
final readonly class ConformanceController
{
    /**
     * Hard cap on `$top` for the list endpoint. Matches the OGC default
     * pagination cap; runs are small rows so a high cap would only
     * waste portal-side memory.
     */
    private const int LIST_MAX_TOP = 100;

    private const int LIST_DEFAULT_TOP = 20;

    public function __construct(
        private Config $config,
        private UrlGenerator $url,
    ) {}

    /**
     * `POST /v1.1/conformance/runs` — enqueue a run.
     *
     * Body shape (all fields optional):
     *   {
     *     "scenarios": ["core", "filter", "expand"],
     *     "oracle_url": "https://oracle.example.org/v1.1"
     *   }
     *
     * Responds 202 Accepted with the queued row. The job processes
     * asynchronously; clients poll the show endpoint.
     */
    public function store(Request $request): JsonResponse
    {
        [$scenarios, $oracleUrl] = $this->validateStore($request);

        $run = new ConformanceRun;
        $run->forceFill([
            'status' => ConformanceRun::STATUS_QUEUED,
            'queued_at' => CarbonImmutable::now('UTC'),
            'oracle_url' => $oracleUrl,
        ])->save();

        RunConformanceJob::dispatch($run, $scenarios, $oracleUrl);

        return new JsonResponse(
            data: [
                'id' => $run->id,
                'status' => $run->status,
                'queued_at' => $this->formatTimestamp($run->queued_at),
                'scenarios' => $scenarios,
                'oracle_url' => $oracleUrl,
            ],
            status: Response::HTTP_ACCEPTED,
            headers: ['Content-Type' => 'application/json;charset=UTF-8'],
            options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    /**
     * `GET /v1.1/conformance/runs` — paginated list, most-recent-first.
     *
     * Honours `$top` (1..100, default 20) and `$skip` (≥0, default 0).
     * The response envelope matches spec §3.3 with `value` and
     * `@iot.nextLink`.
     */
    public function index(Request $request): JsonResponse
    {
        [$top, $skip] = $this->validateListParameters($request);

        $query = ConformanceRun::query()
            ->orderByDesc('queued_at')
            ->skip($skip)
            ->take($top + 1);

        /** @var list<ConformanceRun> $rows */
        $rows = $query->get()->all();

        $hasMore = count($rows) > $top;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $top);
        }

        $value = [];
        foreach ($rows as $row) {
            $value[] = $this->shapeListItem($row);
        }

        $payload = ['value' => $value];

        if ($hasMore) {
            $payload['@iot.nextLink'] = $this->buildNextLink($top, $skip + $top);
        }

        return new JsonResponse(
            data: $payload,
            status: Response::HTTP_OK,
            headers: ['Content-Type' => 'application/json;charset=UTF-8'],
            options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    /**
     * `GET /v1.1/conformance/runs/{id}` — one row, full detail.
     * 404 via {@see NotFoundException} when the id is unknown.
     */
    public function show(string $id): JsonResponse
    {
        $run = ConformanceRun::query()->find($id);

        if (! $run instanceof ConformanceRun) {
            $this->notFound($id);
        }

        return new JsonResponse(
            data: $this->shapeDetail($run),
            status: Response::HTTP_OK,
            headers: ['Content-Type' => 'application/json;charset=UTF-8'],
            options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    /**
     * `GET /v1.1/conformance/runs/{id}/report.html` — verbatim ADR-0016
     * HTML report. 404 when the run isn't completed yet (the report
     * file does not exist until the job finishes). 404 also when the
     * id is unknown.
     */
    public function report(string $id): BinaryFileResponse
    {
        $run = ConformanceRun::query()->find($id);

        if (! $run instanceof ConformanceRun) {
            $this->notFound($id);
        }

        if ($run->status !== ConformanceRun::STATUS_COMPLETED) {
            $this->notFound($id);
        }

        $path = $run->report_path;
        if (! is_string($path) || ! is_file($path)) {
            $this->notFound($id);
        }

        return new BinaryFileResponse(
            $path,
            Response::HTTP_OK,
            [
                'Content-Type' => 'text/html; charset=UTF-8',
                // reason: portal-side rendering is in-iframe; CSP locks
                // remote-content loading down to inline styles (Bootstrap
                // is delivered via CDN <link> tags from the reporter; the
                // header allows it explicitly so the report renders).
                'Content-Security-Policy' => "default-src 'self'; "
                    ."style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; "
                    ."img-src 'self' data:; "
                    ."script-src 'none'",
            ],
            // public — non-streamed; we want the host to set Content-Length
            true,
            null,
            false,
            false,
        );
    }

    /**
     * Validate the optional JSON body for the store action.
     *
     * @return array{0: list<string>, 1: ?string}
     */
    private function validateStore(Request $request): array
    {
        $scenarios = [];
        $scenariosRaw = $request->input('scenarios');
        if ($scenariosRaw !== null) {
            if (! is_array($scenariosRaw)) {
                throw BadRequestException::invalidQuery(
                    "Field 'scenarios' must be an array of scenario names.",
                    target: 'scenarios',
                );
            }
            foreach ($scenariosRaw as $value) {
                if (! is_string($value) || $value === '') {
                    throw BadRequestException::invalidQuery(
                        "Field 'scenarios' must contain only non-empty strings.",
                        target: 'scenarios',
                    );
                }
                $scenarios[] = $value;
            }
        }

        $oracleUrl = null;
        $oracleRaw = $request->input('oracle_url');
        if ($oracleRaw !== null && $oracleRaw !== '') {
            if (! is_string($oracleRaw)) {
                throw BadRequestException::invalidQuery(
                    "Field 'oracle_url' must be a string.",
                    target: 'oracle_url',
                );
            }
            if (filter_var($oracleRaw, FILTER_VALIDATE_URL) === false) {
                throw BadRequestException::invalidQuery(
                    "Field 'oracle_url' must be a valid URL.",
                    target: 'oracle_url',
                );
            }
            $oracleUrl = $oracleRaw;
        }

        return [$scenarios, $oracleUrl];
    }

    /**
     * Validate `$top` and `$skip`.
     *
     * @return array{0: int, 1: int}
     */
    private function validateListParameters(Request $request): array
    {
        $top = self::LIST_DEFAULT_TOP;
        $topRaw = $request->query('$top');
        if ($topRaw !== null && $topRaw !== '') {
            if (! is_string($topRaw) || ! ctype_digit($topRaw)) {
                throw BadRequestException::invalidQuery(
                    'Query option $top must be a non-negative integer.',
                    target: '$top',
                );
            }
            $top = (int) $topRaw;
            if ($top < 1) {
                throw BadRequestException::invalidQuery(
                    'Query option $top must be at least 1.',
                    target: '$top',
                );
            }
            if ($top > self::LIST_MAX_TOP) {
                $top = self::LIST_MAX_TOP;
            }
        }

        $skip = 0;
        $skipRaw = $request->query('$skip');
        if ($skipRaw !== null && $skipRaw !== '') {
            if (! is_string($skipRaw) || ! ctype_digit($skipRaw)) {
                throw BadRequestException::invalidQuery(
                    'Query option $skip must be a non-negative integer.',
                    target: '$skip',
                );
            }
            $skip = (int) $skipRaw;
        }

        return [$top, $skip];
    }

    /**
     * @return array<string, mixed>
     */
    private function shapeListItem(ConformanceRun $run): array
    {
        return [
            'id' => $run->id,
            'status' => $run->status,
            'queued_at' => $this->formatTimestamp($run->queued_at),
            'started_at' => $this->formatTimestamp($run->started_at),
            'finished_at' => $this->formatTimestamp($run->finished_at),
            'duration_ms' => $run->duration_ms,
            'overall' => $run->overall,
            'summary' => $run->summary,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function shapeDetail(ConformanceRun $run): array
    {
        $payload = [
            'id' => $run->id,
            'status' => $run->status,
            'queued_at' => $this->formatTimestamp($run->queued_at),
            'started_at' => $this->formatTimestamp($run->started_at),
            'finished_at' => $this->formatTimestamp($run->finished_at),
            'duration_ms' => $run->duration_ms,
            'overall' => $run->overall,
            'summary' => $run->summary,
            'scenarios' => $run->scenarios,
            'oracle_url' => $run->oracle_url,
            'oracle_diff' => $run->oracle_diff,
        ];

        if ($run->status === ConformanceRun::STATUS_COMPLETED && is_string($run->report_path) && is_file($run->report_path)) {
            $payload['report_url'] = $this->reportUrl($run->id);
        } else {
            $payload['report_url'] = null;
        }

        return $payload;
    }

    private function formatTimestamp(?CarbonImmutable $value): ?string
    {
        if (! $value instanceof CarbonImmutable) {
            return null;
        }

        return $value->utc()->format('Y-m-d\TH:i:s\Z');
    }

    private function buildNextLink(int $top, int $skip): string
    {
        return rtrim($this->linkBaseUrl(), '/').'/conformance/runs?$top='.$top.'&$skip='.$skip;
    }

    private function reportUrl(string $id): string
    {
        return rtrim($this->linkBaseUrl(), '/').'/conformance/runs/'.$id.'/report.html';
    }

    private function linkBaseUrl(): string
    {
        $value = $this->config->get('sensorthings.links.base_url');
        if (is_string($value) && $value !== '') {
            return $value;
        }

        return $this->url->to('/v1.1');
    }

    /**
     * Throw a 404 for the conformance-runs resource. Pulled into a
     * private helper because four call sites need the same shape and
     * the @return-never lets static analysis treat the call as a
     * terminating branch.
     */
    private function notFound(string $id): never
    {
        // reason: NotFoundException::forEntity is shaped around integer
        // OGC ids. We construct directly through the base class so the
        // STA-404 envelope carries the UUID verbatim as `target`.
        throw new NotFoundException(
            message: "ConformanceRuns({$id}) was not found.",
            errorCode: 'STA-404',
            httpStatus: 404,
            target: "ConformanceRuns({$id})",
        );
    }
}
