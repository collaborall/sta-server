# 1 — License the package under Apache-2.0

- Status: accepted
- Date: 2026-05-18
- Deciders: Collaborall (STA-001)

## Context

The Geonovum Testbed Sensordata 2026 tender requires documentation deliverables under CC-BY 4.0 but leaves the code license to the vendor. Two practical options for a permissive open-source license:

- **MIT** — short, simple, no patent grant
- **Apache-2.0** — explicit patent grant, explicit NOTICE handling, clearer contributor terms

Constraints:

- We must avoid LGPL contamination from FROST (the LGPL-v3 reference implementation). Both MIT and Apache-2.0 satisfy this (RULES.md R1.4).
- Several enterprise targets (Rijkswaterstaat, utility companies) audit dependencies and prefer or mandate licenses with an explicit patent grant.
- Collaborall's own SaaS code stays proprietary; the package is a separate codebase whose license does not propagate.

## Decision

License the package under **Apache-2.0**. Documentation under `docs/` is published CC-BY 4.0 per the tender.

## Consequences

Positive:

- Explicit patent grant — protects downstream adopters from contributor patent claims.
- Aligned with major Apache projects in the geospatial ecosystem (PostGIS docs, GeoServer, deegree).
- NOTICE file convention makes attribution unambiguous when the package is repackaged.

Negative:

- Slightly more verbose than MIT (LICENSE + NOTICE).
- Apache-2.0 is incompatible with GPLv2-only code — not an issue for our stack.

Neutral:

- Permissive — anyone can fork, embed in proprietary products, or relicense Derivative Works under stricter terms.

## References

- [Apache License 2.0](https://www.apache.org/licenses/LICENSE-2.0)
- Tender CC-BY clause (project procurement requirement)
- RULES.md R1.4
