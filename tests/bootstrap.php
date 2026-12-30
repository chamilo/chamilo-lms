<?php

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

if (method_exists(Dotenv::class, 'bootEnv')) {
    (new Dotenv())->bootEnv(dirname(__DIR__).'/.env');
}

// The JWT key pair of the test environment is generated on this machine: a committed private key would let anyone
// sign tokens for a reachable platform running with APP_ENV=test. It lives in var/, so that a tree that ran the tests
// does not ship the files UPDATE-METADATA.json removes.
(static function (): void {
    $directory = dirname(__DIR__).'/var/jwt-test';
    $privateFile = $directory.'/private-test.pem';
    $publicFile = $directory.'/public-test.pem';

    // Parallel test processes must not write two halves of different pairs.
    $lock = fopen(__FILE__, 'r');
    flock($lock, \LOCK_EX);

    if (!is_file($privateFile) || !is_file($publicFile)) {
        if (!is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
        // Same passphrase as config/packages/test/lexik_jwt_authentication.yaml.
        if (false === $key || !openssl_pkey_export($key, $privatePem, 'test')) {
            throw new RuntimeException('Could not generate the JWT key pair of the test environment.');
        }

        file_put_contents($privateFile, $privatePem);
        file_put_contents($publicFile, openssl_pkey_get_details($key)['key']);
    }

    flock($lock, \LOCK_UN);
    fclose($lock);
})();
