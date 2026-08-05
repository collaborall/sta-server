<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Entities;

use Collaborall\TestbedSensordataServer\Services\ODataParser\OdataExpandableEntity;
use Collaborall\TestbedSensordataServer\Services\ODataParser\OdataFilterableEntity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * RQ3 DeviceSecret entity — see references/RQ3-SPEC.md §1.6.
 *
 * Holds an opaque libsodium-sealed blob whose plaintext is **only ever**
 * accessible to the controlling connector. The server does not decrypt
 * `value_encrypted` and the {@see DeviceSecretController} hides the
 * ciphertext from the default list / show shape — clients must explicitly
 * opt in via `?include=ciphertext` on a single GET.
 *
 * @property int $id
 * @property int $thing_id
 * @property string $name
 * @property string $type
 * @property string $value_encrypted
 * @property string $pubkey_fingerprint
 */
final class DeviceSecret extends Model implements OdataExpandableEntity, OdataFilterableEntity
{
    protected $table = 'device_secrets';

    protected $connection = 'pgsql_sta';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'thing_id',
        'name',
        'type',
        'value_encrypted',
        'pubkey_fingerprint',
    ];

    /**
     * @return BelongsTo<Thing, $this>
     */
    public function thing(): BelongsTo
    {
        return $this->belongsTo(Thing::class, 'thing_id');
    }

    /**
     * @return array<string, string>
     */
    public static function odataProperties(): array
    {
        return [
            'id' => 'id',
            'name' => 'name',
            'type' => 'type',
            'pubkeyFingerprint' => 'pubkey_fingerprint',
            'thingId' => 'thing_id',
        ];
    }

    /**
     * @return list<string>
     */
    public static function odataSelectableProperties(): array
    {
        return array_keys(self::odataProperties());
    }

    /**
     * @return array<string, string>
     */
    public static function odataExpandableRelations(): array
    {
        return [
            'Thing' => 'thing',
        ];
    }
}
