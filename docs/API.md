# STA Server — API Reference

Base URL: `https://sta.example.org/v1.1`

All endpoints (except `/auth/login` and `/health`) require a Sanctum bearer token:

```
Authorization: Bearer <token>
```

Tokens are issued via `POST /v1.1/auth/login` or the token management endpoints.

---

## Authentication

### `POST /v1.1/auth/login`
Obtain a Sanctum token. No authentication required.

**Request body**
```json
{ "email": "user@example.com", "password": "secret" }
```

**Response `200`**
```json
{ "token": "1|plainTextToken..." }
```

---

### `POST /v1.1/auth/logout`
Revoke the current token. Auth required.

---

### `GET /v1.1/auth/me`
Return the authenticated user. Auth required.

---

### `GET /v1.1/auth/tokens`
List all personal access tokens for the current user.

---

### `POST /v1.1/auth/tokens`
Create a new named token.

**Request body**
```json
{ "name": "my-client" }
```

**Response `201`**
```json
{ "token": "2|plainTextToken..." }
```

---

### `DELETE /v1.1/auth/tokens/{id}`
Revoke a token by its numeric ID.

---

## Service root

### `GET /v1.1`
OGC SensorThings capabilities document — returns the list of entity-set URLs.

```json
{
  "value": [
    { "name": "Things",              "url": "https://sta.example.org/v1.1/Things" },
    { "name": "Locations",           "url": "..." },
    { "name": "Datastreams",         "url": "..." },
    { "name": "Sensors",             "url": "..." },
    { "name": "ObservedProperties",  "url": "..." },
    { "name": "Observations",        "url": "..." },
    { "name": "FeaturesOfInterest",  "url": "..." },
    { "name": "HistoricalLocations", "url": "..." }
  ]
}
```

---

## Management endpoints

### `GET /v1.1/health`
Server health probe. Auth required, no `sta.read` gate — safe for the portal to poll without data access.

**Response `200`**
```json
{ "status": "ok", "db": "ok", "version": "0.2" }
```

---

### `GET /v1.1/stats`
Aggregated row counts for portal dashboards. Requires `sta.read`.

**Response `200`**
```json
{
  "things": 2,
  "datastreams": 4,
  "observations": 14246,
  "sensors": 4,
  "observed_properties": 2
}
```

---

### Conformance runs (Management API §3)

| Method | Path | Description |
|--------|------|-------------|
| `POST` | `/v1.1/conformance/runs` | Start a new OGC conformance test run (`sta.write`) |
| `GET` | `/v1.1/conformance/runs` | List all runs (`sta.read`) |
| `GET` | `/v1.1/conformance/runs/{id}` | Get a single run by UUID (`sta.read`) |
| `GET` | `/v1.1/conformance/runs/{id}/report.html` | Download the HTML conformance report (`sta.read`) |

---

## OGC SensorThings entities

All entity endpoints follow OGC 15-078r6 §9.2 conventions:
- IDs use parentheses: `Things(1)` not `Things/1`
- Collection responses include `@iot.count` and `value[]`
- Each entity includes `@iot.id` and `@iot.selfLink`

### Standard CRUD per entity

Each of the entities below supports the full six-route pattern:

| Method | Path | Description |
|--------|------|-------------|
| `GET` | `/{EntitySet}` | List all (supports `$top`, `$skip`, `$filter`, `$orderby`, `$select`, `$expand`, `$count`) |
| `GET` | `/{EntitySet}({id})` | Get single entity |
| `POST` | `/{EntitySet}` | Create new entity |
| `PATCH` | `/{EntitySet}({id})` | Partial update |
| `PUT` | `/{EntitySet}({id})` | Full replace |
| `DELETE` | `/{EntitySet}({id})` | Delete |

All write operations require `sta.write`; all reads require `sta.read`.

---

### Things

Represents a physical or virtual object (e.g. a pump, sensor platform).

**Properties**
```json
{
  "@iot.id": 1,
  "@iot.selfLink": "https://sta.example.org/v1.1/Things(1)",
  "name": "Pomp RWZI Bath",
  "description": "Demo asset — pomp in RWZI Bath",
  "properties": { "site": "rwzi-bath", "asset_tag": "pomp-1" }
}
```

**Navigation paths**

| Path | Returns |
|------|---------|
| `GET /v1.1/Things({id})/Locations` | Locations for this Thing |
| `GET /v1.1/Things({id})/HistoricalLocations` | Historical location entries |
| `GET /v1.1/Things({id})/Datastreams` | Datastreams on this Thing |
| `GET /v1.1/Things({id})/Configurations` | Device configurations (RQ3) |
| `GET /v1.1/Things({id})/DeviceSecrets` | Device key-pairs (RQ3) |
| `GET /v1.1/Things({id})/TaskingCapabilities` | Tasking capabilities (RQ3) |
| `GET /v1.1/Things({id})/ControlledDevices` | Devices controlled by this Thing (RQ3) |
| `GET /v1.1/Things({id})/ControllingConnector` | Connector managing this Thing (RQ3, singleton) |

---

### Locations

Physical location of a Thing.

**Properties**
```json
{
  "@iot.id": 1,
  "name": "RWZI Bath",
  "description": "Rioolwaterzuiveringsinstallatie Bath",
  "encodingType": "application/geo+json",
  "location": {
    "type": "Point",
    "coordinates": [4.222, 51.402]
  }
}
```

**Navigation paths**

| Path | Returns |
|------|---------|
| `GET /v1.1/Locations({id})/HistoricalLocations` | Historical location entries |

---

### HistoricalLocations

Auto-created when a Thing is associated with a new Location. Read-only in practice.

---

### Sensors

Describes the sensor instrument (not the physical device — the measurement procedure).

**Properties**
```json
{
  "@iot.id": 1,
  "name": "Drukopnemer pomp-1",
  "description": "Drukmeting pomp 1",
  "encodingType": "application/pdf",
  "metadata": "https://example.org/sensor-spec"
}
```

**Navigation paths**

| Path | Returns |
|------|---------|
| `GET /v1.1/Sensors({id})/Datastreams` | Datastreams using this Sensor |

---

### ObservedProperties

The physical phenomenon being measured (e.g. "Druk in kPa").

**Properties**
```json
{
  "@iot.id": 1,
  "name": "Druk",
  "description": "Waterdruk",
  "definition": "http://www.qudt.org/qudt/owl/1.0.0/quantity/Instances.html#Pressure"
}
```

**Navigation paths**

| Path | Returns |
|------|---------|
| `GET /v1.1/ObservedProperties({id})/Datastreams` | Datastreams for this property |

---

### Datastreams

Links a Thing × Sensor × ObservedProperty; observations land here.

**Properties**
```json
{
  "@iot.id": 1,
  "name": "Pomp-1 druk",
  "description": "Druk-tijdreeks van pomp-1",
  "unitOfMeasurement": {
    "name": "Kilopascal",
    "symbol": "kPa",
    "definition": "http://qudt.org/vocab/unit/KiloPa"
  },
  "observationType": "http://www.opengis.net/def/observationType/OGC-OM/2.0/OM_Measurement",
  "Thing": { "@iot.id": 1 },
  "Sensor": { "@iot.id": 1 },
  "ObservedProperty": { "@iot.id": 1 }
}
```

**Navigation paths**

| Path | Returns |
|------|---------|
| `GET /v1.1/Datastreams({id})/Observations` | Observations in this Datastream |

---

### Observations

The actual measurements. Backed by a TimescaleDB hypertable — high-volume endpoint (~4/s in the demo).

**Properties**
```json
{
  "@iot.id": 1234,
  "phenomenonTime": "2026-05-28T14:00:00Z",
  "result": 312.5,
  "Datastream": { "@iot.id": 1 }
}
```

**POST body (create)**
```json
{
  "phenomenonTime": "2026-05-28T14:00:00Z",
  "result": 312.5,
  "Datastream": { "@iot.id": 1 }
}
```

**Navigation paths**

| Path | Returns |
|------|---------|
| `GET /v1.1/Datastreams({id})/Observations` | All observations in a Datastream |
| `GET /v1.1/FeaturesOfInterest({id})/Observations` | Observations at a feature |
| `GET /v1.1/Observations({id})/FeatureOfInterest` | Feature of interest for one observation (singleton) |

---

### FeaturesOfInterest

The geographic feature that was observed (e.g. the pump location).

**Properties**
```json
{
  "@iot.id": 1,
  "name": "RWZI Bath",
  "encodingType": "application/geo+json",
  "feature": {
    "type": "Point",
    "coordinates": [4.222, 51.402]
  }
}
```

---

## RQ3 Device registration (extension)

These endpoints implement the device-registration extension from `references/RQ3-SPEC.md §1.8`. All require auth + `sta.read`/`sta.write`.

### DeviceModels

Template for a type of IoT device.

| Method | Path |
|--------|------|
| standard CRUD | `/v1.1/DeviceModels` / `/v1.1/DeviceModels({id})` |
| `GET` | `/v1.1/DeviceModels({id})/Sensors` |
| `GET` | `/v1.1/DeviceModels({id})/Configurations` |

---

### Configurations

Device configuration records, linked to a DeviceModel and optionally a Thing.

| Method | Path |
|--------|------|
| standard CRUD | `/v1.1/Configurations` / `/v1.1/Configurations({id})` |
| `GET` | `/v1.1/Things({id})/Configurations` |

---

### DeviceSecrets

Cryptographic key-pairs for device authentication.

| Method | Path |
|--------|------|
| standard CRUD | `/v1.1/DeviceSecrets` / `/v1.1/DeviceSecrets({id})` |
| `GET` | `/v1.1/Things({id})/DeviceSecrets` |

---

### TaskingCapabilities

Declares what actions can be sent to a device.

| Method | Path |
|--------|------|
| standard CRUD | `/v1.1/TaskingCapabilities` / `/v1.1/TaskingCapabilities({id})` |
| `GET` | `/v1.1/Things({id})/TaskingCapabilities` |
| `GET` | `/v1.1/TaskingCapabilities({id})/Tasks` |

---

### Tasks

Commands dispatched to a device via its TaskingCapability.

| Method | Path |
|--------|------|
| standard CRUD | `/v1.1/Tasks` / `/v1.1/Tasks({id})` |

---

## Query parameters (OGC §9.3)

All collection endpoints support:

| Parameter | Description | Example |
|-----------|-------------|---------|
| `$top` | Max results to return | `$top=100` |
| `$skip` | Skip N results | `$skip=50` |
| `$count` | Include total count | `$count=true` |
| `$filter` | OGC filter expression | `$filter=result gt 300` |
| `$orderby` | Sort | `$orderby=phenomenonTime desc` |
| `$select` | Limit fields | `$select=name,result` |
| `$expand` | Inline related entity | `$expand=Datastream` |

---

## CORS

CORS is disabled by default (server-to-server mode). To enable for browser clients, set the `STA_CORS_ALLOWED_ORIGINS` environment variable (comma-separated origins) in the deployment's `.env` file and restart `sta-server`:

```bash
# .env
STA_CORS_ALLOWED_ORIGINS=https://portal.example.org,https://app.example.org
```

```bash
docker compose --env-file .env up -d sta-server
```

Wildcard `*` is supported only when credentials are disabled (no `Authorization` header forwarding).

---

## Response format — errors

All errors follow the OGC error envelope:

```json
{
  "code": 404,
  "description": "Thing(99) not found"
}
```

HTTP status codes: `200`, `201` (created), `204` (deleted/OPTIONS), `400` (bad request), `401` (no/invalid token), `403` (insufficient permissions), `404` (not found), `422` (validation error), `500` (server error).

---

## Connector admin API

The connector exposes an admin surface at its deployed base URL, e.g. `https://connector.example.org/admin/*`.
Auth: `Authorization: Bearer <CONNECTOR_ADMIN_TOKEN>`.

| Method | Path | Description |
|--------|------|-------------|
| `GET` | `/admin/health` | Health + source status |
| `GET` | `/admin/connector/info` | Connector identity + version |
| `GET` | `/admin/sources` | List configured sources |
| `GET` | `/admin/runs` | Recent ingest run records |

See `sta-connector` README for the full admin API specification.
