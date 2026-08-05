# 2 — Ship the SensorThings API as a standalone composer package, not an in-tree host module

- Status: accepted
- Date: 2026-05-18
- Deciders: Collaborall (STA-001)

## Context

The deliverable for the Geonovum tender is an OGC SensorThings API server. Two structural options were on the table:

1. **In-tree module** — implement directly inside the reference host application (`ant-backend` in our deployment) under `app/Modules/SensorThings/`. Single repo, single deploy artefact, fastest to wire.
2. **Standalone composer package** — implement under its own repo `collaborall/testbed-sensordata-server` and consume it from the host via composer. Two repos, two release cadences, explicit boundary.

The tender's scoring rubric weighs reusability at 75% of the total non-code score. The package must be installable into a vanilla Laravel 12 app without dragging any host-specific code along.

## Decision

Ship as a standalone composer package `collaborall/testbed-sensordata-server`. The package owns OGC semantics, entities, OData parsing, observation storage, and migrations. A thin integration module in the host application wires authentication, RBAC mapping, and host config.

The package has **zero hard dependencies** on any specific host application or organisation-internal package (RULES.md R2.1).

## Consequences

Positive:

- Reusable by construction — any Laravel 12 host can install it.
- Boundary is enforced by the composer namespace and repo split — accidental coupling is visible in `composer.json` diffs.
- Easier to open-source standalone for the tender's dissemination requirement.
- The host-side integration code stays tiny and reviewable.
- Independent release cadence; semver applies to the API package.

Negative:

- Two repos to maintain, two CI pipelines, two changelogs.
- Local development of cross-cutting changes needs a path repository (the host application's `composer.json` points at a local clone). The integration `composer.snippet.json` documents this.
- A change touching both repos needs coordinated PRs.

Neutral:

- The host-side integration module gains an explicit role: it is host glue, not business logic. Anything resembling OGC semantics must live in the package or this ADR is being violated.

## References

- RULES.md R2 (Package boundary)
- MODULE-LAYOUT.md (Two-repo split)
- OGC 15-078r6
