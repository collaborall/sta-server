# 3 — Single Postgres 16 instance with TimescaleDB and PostGIS

- Status: accepted
- Date: 2026-05-18
- Deciders: Collaborall (STA-001)

## Context

The SensorThings API mixes three workloads:

1. **Relational** — Things, Sensors, Datastreams, ObservedProperties, FeaturesOfInterest, HistoricalLocations
2. **Time-series** — Observations, ingested at high frequency, queried by `phenomenon_time` ranges
3. **Spatial** — Locations and FeatureOfInterest geometries, queried with intersects/within

Reasonable storage architectures considered:

- **Single Postgres + extensions** (TimescaleDB + PostGIS) — one connection pool, one backup story, native joins between time-series and relational.
- **Postgres + a dedicated time-series DB** (InfluxDB / TDengine) — best per-workload performance but cross-DB joins from PHP, two ops surfaces.
- **MongoDB / Cassandra for observations** — bad fit for OGC's relational entity model, complex spatial queries.

For the tender, our pitch is also the architecture: **one Postgres, three extensions**. This matches the existing Collaborall/ANT operational baseline and is the cheapest path to a redeployable open-source reference.

## Decision

Use **PostgreSQL 16** with the **TimescaleDB** and **PostGIS** extensions, on a single dedicated connection named `pgsql_sta` in the host Laravel application.

The package's `ExtensionGuard` refuses to register routes if either extension is missing — operators learn at boot, not in production from a confusing query error (RULES.md R3.2).

Specific schema decisions:

- `observations` is a TimescaleDB hypertable partitioned by `phenomenon_time`, with composite index `(datastream_id, phenomenon_time DESC)` — the access pattern is "give me datastream N's latest observations". Hypertable creation lands in STA-011.
- `locations.location` and `features_of_interest.feature` are PostGIS `geometry(Geometry, 4326)` columns with GIST indexes. Schema creation lands in the entity tickets (STA-003, STA-009).
- The `result` column on observations is `JSONB` to accept OMS scalar, vector, and complex result types without a per-sensor migration (architecture note in `ARCHITECTURE.md`).

The image we pin for dev/test is `timescale/timescaledb-ha:pg16.4-ts2.17.1-all`, which bundles Postgres 16.4, TimescaleDB 2.17.1, and PostGIS 3.4.

## Consequences

Positive:

- One backup, one connection pool, one ops surface.
- Native joins between observations and the relational entity graph — needed for OData `$expand`.
- Open-source extensions; no vendor lock-in.
- The architecture is reusable beyond this testbed (broader Collaborall/ANT platform).

Negative:

- TimescaleDB and PostGIS must be installed and enabled on the database — bare Postgres is not enough. The guard surfaces this explicitly.
- The `-ha` image is large (~1.3 GB). Acceptable for dev/CI; production deployments can swap in slimmer official images that still satisfy the extension contract.
- TimescaleDB's community license is Apache-2 for the version we use; the proprietary tier (TSL) is not depended upon.

Neutral:

- The package is locked to Postgres. No MySQL/SQLite fallback (RULES.md R3 — explicit non-goal).

## References

- `ARCHITECTURE.md` (data flow, database design section)
- TimescaleDB docs: <https://docs.timescale.com/>
- PostGIS docs: <https://postgis.net/docs/>
- RULES.md R3 (Database — Postgres only, dedicated connection)
- OGC 15-078r6 §8 (entity definitions whose access patterns informed the schema choice)
