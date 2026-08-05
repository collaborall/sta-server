<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Support;

/**
 * Well-known `Datastream.observationType` constants (OGC OM hierarchy).
 *
 * OGC 15-078r6 § 8.2.4 describes `observationType` as a URI from the
 * OM_Observation hierarchy defined by the OGC Observations & Measurements
 * standard (OGC 10-004r3 / ISO 19156). The list is non-exclusive and the
 * field is removed in STA 2.0, so the server does NOT constrain the value
 * (see Geonovum testbed discussion #10). These five canonical values remain
 * available as constants for factories, tests and documentation:
 *
 *   - OM_Measurement         — numeric result (default for ratio-scale data)
 *   - OM_CategoryObservation — categorical result (terms / labels)
 *   - OM_CountObservation    — integer count result
 *   - OM_TruthObservation    — boolean result
 *   - OM_ComplexObservation  — composite result (Record-typed)
 *
 * The OpenAPI schema advertises these as `examples` (not an `enum`) so the
 * published contract stays in step with the relaxed validation.
 */
final class ObservationTypes
{
    public const string MEASUREMENT = 'http://www.opengis.net/def/observationType/OGC-OM/2.0/OM_Measurement';

    public const string CATEGORY_OBSERVATION = 'http://www.opengis.net/def/observationType/OGC-OM/2.0/OM_CategoryObservation';

    public const string COUNT_OBSERVATION = 'http://www.opengis.net/def/observationType/OGC-OM/2.0/OM_CountObservation';

    public const string TRUTH_OBSERVATION = 'http://www.opengis.net/def/observationType/OGC-OM/2.0/OM_TruthObservation';

    public const string COMPLEX_OBSERVATION = 'http://www.opengis.net/def/observationType/OGC-OM/2.0/OM_ComplexObservation';
}
