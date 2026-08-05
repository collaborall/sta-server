<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests\Concerns;

use Collaborall\TestbedSensordataServer\Exceptions\BadRequestException;

/**
 * Rejects OGC deep-insert payloads with a spec-shaped STA-400 instead of
 * letting Laravel's `validated()` silently strip the embedded entities.
 *
 * OGC 15-078r6 § 9.2.6 permits POSTing an entity with inline related
 * entities (deep insert). This package does not implement deep insert:
 * `validated()` only carries the scalar keys the FormRequest declares, so an
 * unguarded POST with e.g. `{"name": "...", "Datastreams": [{...}]}` would
 * return 201 while the embedded Datastreams vanished — silent data loss.
 *
 * The guard runs before validation and raises STA-400 for any navigation
 * property that carries inline entity data. The one exception is a
 * link-by-reference array of pure `{"@iot.id": N}` objects (OGC navigation
 * link-by-reference, § 8.2): those keys are listed in
 * {@see linkByReferenceKeys()} and are handled by the controller instead of
 * being rejected here.
 *
 * A consuming FormRequest declares:
 *   - {@see deepInsertNavigationKeys()} — the entity's navigation property
 *     names (PascalCase) that must never carry inline entities;
 *   - {@see linkByReferenceKeys()} — the subset that may instead carry an
 *     array of `{"@iot.id": N}` references (link-by-id), which the guard
 *     leaves for the controller.
 */
trait GuardsAgainstDeepInsert
{
    /**
     * Navigation property names (OGC PascalCase) that may never carry an
     * inline related entity on this request.
     *
     * @return list<string>
     */
    abstract protected function deepInsertNavigationKeys(): array;

    /**
     * Navigation keys that MAY carry an array of pure `{"@iot.id": N}`
     * link-by-reference objects (handled by the controller, not rejected).
     *
     * @return list<string>
     */
    protected function linkByReferenceKeys(): array
    {
        return [];
    }

    protected function prepareForValidation(): void
    {
        /** @var array<string, mixed> $input */
        $input = $this->all();

        $linkByReference = $this->linkByReferenceKeys();

        foreach ($this->deepInsertNavigationKeys() as $navigation) {
            if (! array_key_exists($navigation, $input)) {
                continue;
            }

            $value = $input[$navigation];

            if (in_array($navigation, $linkByReference, true) && $this->isLinkByReference($value)) {
                continue;
            }

            throw BadRequestException::invalidQuery(
                "Deep insert is not supported: remove the inline '{$navigation}' entity from the request body. "
                .'Create related entities separately, or link an existing one with a {"@iot.id": N} reference where supported.',
                target: $navigation,
            );
        }
    }

    /**
     * A link-by-reference value is a non-empty array where every element is
     * an object carrying only an `@iot.id` (int or numeric string). Anything
     * else (inline `name`, `location`, nested objects, …) is a deep insert.
     */
    private function isLinkByReference(mixed $value): bool
    {
        if (! is_array($value) || $value === []) {
            return false;
        }

        foreach ($value as $element) {
            if (! is_array($element)) {
                return false;
            }

            $keys = array_keys($element);
            if ($keys !== ['@iot.id']) {
                return false;
            }

            $id = $element['@iot.id'];
            if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
                return false;
            }
        }

        return true;
    }
}
