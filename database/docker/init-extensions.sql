-- Bootstrap the SensorThings dev/test database with the required extensions.
-- The package's ExtensionGuard refuses to boot if these are missing.
CREATE EXTENSION IF NOT EXISTS timescaledb;
CREATE EXTENSION IF NOT EXISTS postgis;
