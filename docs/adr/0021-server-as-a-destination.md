# ADR 0021 — The STA server is one "destination", not the anchor

**Status:** Accepted
**Date:** 2026-06-12
**Relates to:** sta-connector [ADR-0010](../../../sta-connector/docs/adr/0010-named-destinations.md);
portal `TERMINOLOGIE-REFACTOR-PLAN.md`

## Context

Across the testbed UI and connector, the data path was implicitly "reasoned
from the server": the STA server was the anchor and the MQTT broker a sub-detail
of it. The KPN-Things-aligned model instead treats the path as
`Device → Network → Flow(Connector) → Destination`, where a **destination** is a
pluggable endpoint — an STA server (`http`) and an MQTT broker (`mqtt`) are two
instances of the same concept.

This ADR records what that reframing means **for `sta-server`**, to set the
expectation explicitly and prevent scope creep into this package.

## Decision

`sta-server` is **one implementation of an HTTP destination** — the place
observations land over REST per OGC 15-078r6. That is a *vocabulary* decision,
not a code change:

- **No route, table, or API rename.** The OGC SensorThings surface
  (`/v1.1/...`, the entity sets, the OData options) is the conformance contract
  and is immutable. The package's `serverType` / health / stats / capabilities
  endpoints stay exactly as they are.
- The "destination" concept is owned by the **consumers** of this server — the
  connector (which routes egress to named destinations, ADR-0010) and the portal
  (which presents "Destinations" as the umbrella over STA-server + MQTT-broker).
  `sta-server` itself does not need to know it is "a destination".
- The connector-registry tables (`CAG_STA_SERVERS`, `CAG_STA_MQTT_BROKERS`) live
  in ant-backend / the portal, **not** in this package, so nothing here is
  touched by the reframing.

## Consequences

- **Zero functional change** in `sta-server`; conformance is unaffected.
- Documentation that describes the *system* (not the OGC API) may refer to this
  server as "the default HTTP destination" for clarity, but the package's own
  API documentation keeps OGC terminology verbatim.
- If a future requirement asks the server to *advertise* itself as a typed
  destination (e.g. in a discovery document), that is a new, separate ADR — it
  is deliberately out of scope here.
