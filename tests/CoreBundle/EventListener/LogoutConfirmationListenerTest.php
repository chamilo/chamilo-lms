<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\EventListener;

use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Another site must not end the session of a user, but a user who comes from it can still sign out.
 */
final class LogoutConfirmationListenerTest extends WebTestCase
{
    /**
     * @dataProvider origins
     *
     * @param array<string, string> $headers
     */
    public function testOnlyThisPortalSignsTheUserOut(array $headers, bool $signsOut): void
    {
        $client = self::createClient();
        $admin = self::getContainer()->get(UserRepository::class)->findOneBy(['username' => 'admin']);
        self::assertNotNull($admin);
        $client->loginUser($admin);

        $crawler = $client->request('GET', '/logout', [], [], $headers);

        if ($signsOut) {
            self::assertResponseRedirects();
        } else {
            self::assertResponseStatusCodeSame(403);
            self::assertCount(1, $crawler->filter('a[href="/logout"]'));
        }

        $client->request('GET', '/check-session', [], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        // A signed out user is sent to the login page.
        self::assertResponseStatusCodeSame($signsOut ? 302 : 200);
    }

    /**
     * @return iterable<string, array{array<string, string>, bool}>
     */
    public static function origins(): iterable
    {
        yield 'link of this portal' => [['HTTP_SEC_FETCH_SITE' => 'same-origin'], true];

        yield 'typed address' => [['HTTP_SEC_FETCH_SITE' => 'none'], true];

        yield 'link of this portal, without Sec-Fetch-Site' => [['HTTP_REFERER' => 'http://localhost/courses'], true];

        yield 'another site' => [['HTTP_SEC_FETCH_SITE' => 'cross-site'], false];

        yield 'another site of the same domain' => [['HTTP_SEC_FETCH_SITE' => 'same-site'], false];

        yield 'another site, without Sec-Fetch-Site' => [['HTTP_REFERER' => 'http://other.example/'], false];

        yield 'unknown origin' => [[], false];
    }

    public function testVisitorWithoutSessionIsNotAsked(): void
    {
        $client = self::createClient();

        $client->request('GET', '/logout', [], [], ['HTTP_SEC_FETCH_SITE' => 'cross-site']);

        self::assertResponseRedirects();
    }
}
