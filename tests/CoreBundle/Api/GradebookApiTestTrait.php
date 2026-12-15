<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use ApiPlatform\Symfony\Bundle\Test\Client;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Settings\SettingsManager;

/**
 * Plumbing shared by the Gradebook API tests: every Gradebook endpoint wants `cid` and the `node` of the
 * course, and its writes want a token that a previous read handed out.
 *
 * Needs ChamiloTestTrait in the using class.
 */
trait GradebookApiTestTrait
{
    /**
     * assertResponse*() read the last response of the most recently selected client, which after a second
     * login is not the one that just made the request: select it before every request.
     *
     * @psalm-suppress InvalidArgument KernelBrowser is an AbstractBrowser, Psalm cannot see it through the template
     */
    private function gbSelectClient(Client $client): void
    {
        static::getClient($client->getKernelBrowser());
    }

    private function gbClient(User $user): Client
    {
        return $this->getClientWithGuiCredentials($user->getUsername(), $user->getUsername());
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function gbQuery(Course $course, array $extra = []): string
    {
        return '?'.http_build_query(['cid' => $course->getId(), 'node' => $course->getResourceNode()->getId()] + $extra);
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function gbGet(Client $client, string $path, Course $course, array $extra = []): array
    {
        $this->gbSelectClient($client);

        return $client->request('GET', $path.$this->gbQuery($course, $extra), [
            'headers' => ['Accept' => 'application/json'],
        ])->toArray(false);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function gbPost(Client $client, string $path, Course $course, array $payload): array
    {
        $this->gbSelectClient($client);

        return $client->request('POST', $path.$this->gbQuery($course), [
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
            'json' => $payload,
        ])->toArray(false);
    }

    private function gbInitialize(Client $client, Course $course): int
    {
        $data = $this->gbPost($client, '/api/gradebook/categories/action', $course, [
            'action' => 'initialize',
            'submittedCsrfToken' => $this->gbGet($client, '/api/gradebook/overview', $course)['csrfToken'],
        ]);
        $this->assertResponseIsSuccessful();

        return (int) $data['categoryId'];
    }

    private function gbSetSetting(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
    }
}
