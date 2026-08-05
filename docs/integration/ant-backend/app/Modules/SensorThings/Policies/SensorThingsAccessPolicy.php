<?php

declare(strict_types=1);

namespace App\Modules\SensorThings\Policies;

/**
 * Maps ant-backend's permission rows onto the package's two abstract
 * abilities, sta.read and sta.write.
 *
 * The default implementation denies everything. The tenant administrator
 * edits this class (or extends it via a host-side override) to grant
 * access based on the permission strings already used elsewhere in
 * ant-backend.
 */
final class SensorThingsAccessPolicy
{
    /**
     * @param  object|null  $user  The host User model, kept as object to avoid
     *                             a hard coupling on ant-backend's class.
     */
    public function read(?object $user): bool
    {
        if ($user === null) {
            return false;
        }

        // Replace with ant-backend's actual permission check, e.g.
        // return $user->hasPermission('sensordata.read');
        return method_exists($user, 'hasPermission')
            && (bool) $user->hasPermission('sensordata.read');
    }

    public function write(?object $user): bool
    {
        if ($user === null) {
            return false;
        }

        return method_exists($user, 'hasPermission')
            && (bool) $user->hasPermission('sensordata.write');
    }
}
