<?php
declare(strict_types=1);

namespace App\Lib\Connector;

use Cake\Utility\Security;
use SensitiveParameter;

/**
 * A random device identity signed for a single company. Only its fingerprint routes requests.
 */
final class DeviceKey
{
    /**
     * The internal routing credential cannot be calculated from the device key alone.
     */
    public static function route(#[SensitiveParameter] string $key): string
    {
        return hash_hmac('sha256', 'connector-rpc:' . $key, Security::getSalt());
    }

    /**
     * Bind a newly generated random device ID to one company.
     */
    public static function issue(string $company, string $device): string
    {
        $id = $company . '.' . $device;

        return $id . '.' . hash_hmac('sha256', 'connector-v1:' . $id, Security::getSalt());
    }

    /**
     * Check the signature without accessing the ORM from the event loop.
     */
    public static function valid(#[SensitiveParameter] string $key, ?string $company = null): bool
    {
        return preg_match('/^([a-f0-9-]{36})\.([a-f0-9]{32})\.[a-f0-9]{64}$/D', $key, $matches) === 1 &&
            ($company === null || $matches[1] === $company) &&
            hash_equals(self::issue($matches[1], $matches[2]), $key);
    }
}
