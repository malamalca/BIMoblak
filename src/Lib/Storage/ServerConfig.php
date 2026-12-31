<?php
declare(strict_types=1);

namespace App\Lib\Storage;

use Cake\Core\Configure;

/**
 * Connection settings of a storage server that uses HTTPS and one service account.
 */
final class ServerConfig
{
    /**
     * Accept a bare hostname with an optional port. Never downgrade to HTTP.
     */
    public static function url(): string
    {
        $url = rtrim(trim((string)Configure::read('Cde.url')), '/');
        if (preg_match('/^[a-z0-9.-]+(?::[0-9]+)?$/iD', $url)) {
            return 'https://' . $url;
        }

        return $url;
    }

    /**
     * Require an HTTPS address without credentials or parameters, and a complete service account.
     */
    public static function valid(): bool
    {
        $url = self::url();

        return filter_var($url, FILTER_VALIDATE_URL) && str_starts_with($url, 'https://') &&
            !array_intersect(['user', 'pass', 'query', 'fragment'], array_keys((array)parse_url($url))) &&
            Configure::read('Cde.account') && Configure::read('Cde.password');
    }
}
