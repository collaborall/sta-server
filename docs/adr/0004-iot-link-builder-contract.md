# 4 — IotLinkBuilder public contract

- Status: accepted
- Date: 2026-05-18
- Deciders: Collaborall (STA-002)

## Context

OGC SensorThings v1.1 mandates that every entity payload carries `@iot.id`,
`@iot.selfLink`, `<Relation>@iot.navigationLink` for each navigation
property, and that paginated collections carry `@iot.nextLink` (OGC
15-078r6 § 9.2.5, § 9.2.6). The exact spelling of these keys and the link
strings is asserted by the OGC Compliance Test Suite — a single typo
("Datastream@iot.navigationLink" instead of "Datastreams@iot.navigationLink",
or a missing trailing entity name) makes a row in the conformance matrix
turn red.

We have eight entities to implement (STA-002 through STA-009) plus the
service-root capabilities document that already needs absolute URLs. If
every controller invents its own link builder, the package guarantees
nothing about cross-entity consistency. The conformance suite would catch
deviations late, after every entity is shipped.

Alternatives considered:

- **Inline `baseUrl()` helpers in each controller (status quo from STA-001).**
  Already produced one inconsistency: `CapabilitiesController` built links
  itself with semantics slightly different from anything an entity
  controller would want.
- **A static facade (`IotLink::self('Things', 1)`).** Pleasant call sites
  but harder to test (resetting the facade between tests is ceremony) and
  hides the dependency in the type signature of consumers.
- **A `JsonResource`-level trait that pulls links from the inbound
  request.** Works for entity payloads but not for `CapabilitiesController`
  (no resource) or for `@iot.nextLink` strings produced by controllers
  before the resource exists.

## Decision

Introduce `Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder`
as the single source of truth for OGC link strings. Public API, locked from
STA-002 onward:

```php
final class IotLinkBuilder
{
    public function __construct(Config $config, Request $request);

    public function selfLink(string $entitySet, int $id): string;
    public function navigationLink(string $fromEntitySet, int $fromId, string $toEntitySet): string;
    public function collectionLink(string $entitySet, ?array $queryParams = null): string;
}
```

Behaviour:

1. `selfLink('Things', 7)` → `{base}/Things(7)`.
2. `navigationLink('Things', 1, 'Datastreams')` → `{base}/Things(1)/Datastreams`.
   The trailing `EntitySet` name is in PascalCase plural per OGC examples.
3. `collectionLink('Things', ['$top' => 100, '$skip' => 200])` →
   `{base}/Things?$top=100&$skip=200`. Keys starting with `$` are emitted
   literally; other keys are `rawurlencode`-d. Values are `rawurlencode`-d
   regardless.
4. `{base}` is resolved in this order:
   - `config('sensorthings.links.base_url')` when set (trailing slash stripped).
   - Otherwise the inbound request's `getSchemeAndHttpHost()` joined to the
     configured `sensorthings.route_prefix` (default `v1.1`).
   - If neither resolves to a non-empty string, the builder throws
     `RuntimeException`. Silent fallbacks would land `http://localhost`
     URLs in production payloads on a misconfigured deployment.

The class has **no Eloquent imports** and **no Laravel facade calls** in
its body — both dependencies arrive via the constructor so the unit tests
can construct the builder directly with a stub config and request.

`CapabilitiesController` is refactored in STA-002 to depend on the builder
instead of its own `baseUrl()` helper. That eliminates the only existing
duplicate of the resolution logic.

## Consequences

Positive:

- One unit-tested place defines the `@iot.*` link spelling.
- Adding a ninth entity (e.g. a vendor extension) reuses the builder with
  zero plumbing changes.
- The boundary keeps the eventual switch to an absolute-URL signed-token
  scheme (for production hardening) localised — only the builder changes.

Negative:

- Resources (`ThingResource`) resolve the builder via the container
  (`app(IotLinkBuilder::class)`) because `JsonResource` constructors are
  not free for dependency injection. That is the only DI compromise in the
  package and matches Laravel idiom.
- The builder requires an inbound `Request` even when `base_url` is set —
  Laravel's container wires one in HTTP context, but tests must construct
  a `Request` manually. Acceptable; tests use `Request::create()`.

Neutral:

- The contract is conservative on purpose. Methods specifically not on the
  contract: per-entity `@iot.id` extraction (controllers know the id),
  full-payload link injection (resources own that), and any signing of
  URLs. These can be added in a follow-up ADR once the requirement is
  concrete.

## References

- OGC 15-078r6 § 9.2.5 — Common control information.
- OGC 15-078r6 § 9.2.6 — Server-driven paging and `@iot.nextLink`.
- RULES.md R4.3 — `@iot.*` keys must be exactly spelled.
- `tests/Unit/Linking/IotLinkBuilderTest.php` — covers the cases above.
- Issue: STA-002.
