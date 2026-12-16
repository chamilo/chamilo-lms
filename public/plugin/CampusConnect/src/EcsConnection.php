<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\PluginBundle\CampusConnect;

use Chamilo\CoreBundle\Helpers\SafeHttpClientHelper;
use InvalidArgumentException;
use Symfony\Component\HttpClient\HttpClient;

final class EcsConnection
{
    public static function forPortal(int $accessUrlId): EcsClient
    {
        if ($accessUrlId <= 0) {
            throw new InvalidArgumentException('Invalid ECS portal.');
        }
        $prefix = 'CHAMILO_CAMPUSCONNECT_'.$accessUrlId.'_';
        $url = getenv($prefix.'URL');
        $username = getenv($prefix.'USERNAME');
        $password = getenv($prefix.'PASSWORD');
        $passwordFile = getenv($prefix.'PASSWORD_FILE');
        if (false === $password && false !== $passwordFile && is_file($passwordFile) && is_readable($passwordFile)) {
            $password = @file_get_contents($passwordFile, false, null, 0, 4097);
            if (false !== $password && \strlen($password) > 4096) {
                throw new InvalidArgumentException('Invalid ECS credential file.');
            }
        }
        if (false === $url || false === $username || false === $password) {
            throw new InvalidArgumentException('Missing ECS connection configuration.');
        }

        $ca = getenv($prefix.'LAB_CA_FILE');
        if (false !== $ca && '' !== $ca) {
            // Explicit operator-only opt-in for the local ECS laboratory. No arbitrary private hosts,
            // proxy, DNS resolution, redirects, or relaxed TLS verification are permitted.
            if ('https://127.0.0.1:9443' !== rtrim($url, '/') || !is_file($ca) || !is_readable($ca)) {
                throw new InvalidArgumentException('Invalid ECS laboratory configuration.');
            }
            $transport = HttpClient::create(['cafile' => $ca, 'no_proxy' => '127.0.0.1']);
        } else {
            $transport = SafeHttpClientHelper::create();
        }

        return new EcsClient($transport, $url, $username, $password);
    }
}
