<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\Linking;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Builds the absolute URL strings that appear in OGC SensorThings JSON
 * payloads: `@iot.selfLink`, `<Relation>@iot.navigationLink`, and
 * `@iot.nextLink`.
 *
 * Implements OGC 15-078r6 § 9.2.5 (Common control information — id, selfLink,
 * navigationLink) and § 9.2.6 (server-driven paging — nextLink).
 *
 * The public contract is locked by docs/adr/0004-iot-link-builder-contract.md.
 * Every entity controller depends on this service for link emission so that
 * the package guarantees a single, spec-correct spelling of every `@iot.*`
 * key across the eight entities.
 */
final readonly class IotLinkBuilder
{
    public function __construct(
        private Config $config,
        private Request $request,
    ) {}

    /**
     * Absolute self link for a single entity: `{base}/{EntitySet}(id)`.
     *
     * OGC 15-078r6 § 9.2.5 — every entity instance carries an `@iot.selfLink`
     * that is the canonical URL at which the entity can be retrieved.
     */
    public function selfLink(string $entitySet, int $id): string
    {
        return $this->baseUrl().'/'.$entitySet.'('.$id.')';
    }

    /**
     * Absolute navigation link from an entity to a related entity set:
     * `{base}/{FromEntitySet}(id)/{ToEntitySet}`.
     *
     * OGC 15-078r6 § 9.2.5 — emitted as `{ToEntitySet}@iot.navigationLink`
     * on the parent entity. The link spelling is stable across the API and
     * conformance suites assert the exact string form.
     */
    public function navigationLink(string $fromEntitySet, int $fromId, string $toEntitySet): string
    {
        return $this->baseUrl().'/'.$fromEntitySet.'('.$fromId.')/'.$toEntitySet;
    }

    /**
     * Absolute link to a collection, optionally carrying query options.
     *
     * Used to build `@iot.nextLink` (OGC 15-078r6 § 9.2.6) and the URLs
     * advertised by the service-root capabilities document (§ 9.2.1).
     *
     * Query option keys whose name starts with `$` are emitted literally —
     * OGC examples and the conformance suite expect `?$top=100&$skip=200`,
     * not the percent-encoded `?%24top=100&%24skip=200` form. Other keys are
     * URL-encoded with `rawurlencode`.
     *
     * @param array<string, scalar>|null $queryParams
     */
    public function collectionLink(string $entitySet, ?array $queryParams = null): string
    {
        $url = $this->baseUrl().'/'.$entitySet;

        if ($queryParams === null || $queryParams === []) {
            return $url;
        }

        $pairs = [];
        foreach ($queryParams as $key => $value) {
            $pairs[] = $this->encodeKey($key).'='.rawurlencode((string) $value);
        }

        return $url.'?'.implode('&', $pairs);
    }

    /**
     * Absolute link for an arbitrary resource path — e.g. a deep navigation
     * path `Observations(1)/Datastream/Thing/Locations` — with optional query
     * options. Backs pagination `@iot.nextLink`s emitted by the arbitrary-depth
     * resource-path resolver, where neither `collectionLink` (single set) nor
     * `navigationLink` (single hop) fits.
     *
     * @param array<string, int|string>|null $queryParams
     */
    public function pathLink(string $path, ?array $queryParams = null): string
    {
        $url = $this->baseUrl().'/'.ltrim($path, '/');

        if ($queryParams === null || $queryParams === []) {
            return $url;
        }

        $pairs = [];
        foreach ($queryParams as $key => $value) {
            $pairs[] = $this->encodeKey($key).'='.rawurlencode((string) $value);
        }

        return $url.'?'.implode('&', $pairs);
    }

    /**
     * Resolve the absolute URL prefix that precedes every link string.
     *
     * Resolution order, per docs/adr/0004-iot-link-builder-contract.md:
     *
     *   1. `sensorthings.links.base_url` if configured (trailing slash stripped).
     *   2. Otherwise the inbound request's scheme+host joined to the configured
     *      route prefix (`sensorthings.route_prefix`).
     *   3. If neither yields a non-empty string a RuntimeException is thrown
     *      — silent fallbacks to "http://localhost" would land in production
     *      payloads on misconfigured deployments.
     */
    private function baseUrl(): string
    {
        $configured = $this->config->get('sensorthings.links.base_url');

        if (is_string($configured) && $configured !== '') {
            return rtrim($configured, '/');
        }

        $host = $this->request->getSchemeAndHttpHost();

        if ($host === '') {
            throw new RuntimeException(
                'IotLinkBuilder cannot resolve a base URL: sensorthings.links.base_url is not set and no inbound request is available.',
            );
        }

        $prefixValue = $this->config->get('sensorthings.route_prefix', 'v1.1');
        $prefix = is_string($prefixValue) ? $prefixValue : 'v1.1';

        return rtrim($host, '/').'/'.trim($prefix, '/');
    }

    private function encodeKey(string $key): string
    {
        // reason: OGC OData keys (`$top`, `$skip`, `$count`, ...) are emitted
        // literally per OGC 15-078r6 examples and the conformance suite
        // expects the dollar sign unencoded.
        if (str_starts_with($key, '$')) {
            return '$'.rawurlencode(substr($key, 1));
        }

        return rawurlencode($key);
    }
}
