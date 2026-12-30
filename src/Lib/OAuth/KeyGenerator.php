<?php
declare(strict_types=1);

namespace App\Lib\OAuth;

use Defuse\Crypto\Key;
use RuntimeException;

final class KeyGenerator
{
    /**
     * @return array{privateKey: string, publicKey: string, encryptionKey: string}
     */
    public static function generate(): array
    {
        $settings = ['private_key_bits' => 3072, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $config = tempnam(TMP, 'openssl-');
        try {
            file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n");
            $settings['config'] = $config;
            $key = openssl_pkey_new($settings);
            if (!$key || !openssl_pkey_export($key, $private, null, $settings)) {
                throw new RuntimeException('Ustvarjanje ključev ni uspelo.');
            }
        } finally {
            unlink($config);
        }

        return [
            'privateKey' => $private,
            'publicKey' => openssl_pkey_get_details($key)['key'],
            'encryptionKey' => Key::createNewRandomKey()->saveToAsciiSafeString(),
        ];
    }
}
