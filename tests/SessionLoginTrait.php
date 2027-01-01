<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests;

use ApiPlatform\Symfony\Bundle\Test\Client;
use Chamilo\CoreBundle\Entity\User;

/**
 * On 2.0 only /api accepts a bearer token: pages outside it need the session login of the "main" firewall.
 */
trait SessionLoginTrait
{
    protected function createClientWithCredentials($token = null): Client
    {
        $token = $token ?: $this->getUserToken();
        $client = parent::createClientWithCredentials($token);

        $payload = json_decode((string) base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);
        $user = static::getContainer()->get('doctrine')->getRepository(User::class)
            ->findOneBy(['username' => $payload['username']])
        ;
        $client->getKernelBrowser()->loginUser($user, 'main');

        return $client;
    }
}
