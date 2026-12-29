<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller\Admin;

use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

/**
 * The "replication" tab of the session list shows the sessions that repeat (a number of days to the next repetition)
 * and have at most one child. The condition is a subquery, not a GROUP BY ... HAVING over the whole session: a
 * database other than MySQL refuses a select list that is not in the GROUP BY.
 */
final class SessionListReplicationFilterTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testTheReplicationTabListsTheRepeatingSessionsWithAtMostOneChild(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $portal = $this->getAccessUrl();
        $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'];
        if (parse_url($portal->getUrl(), PHP_URL_HOST)) {
            $server['HTTP_HOST'] = parse_url($portal->getUrl(), PHP_URL_HOST);
            if ('https' === parse_url($portal->getUrl(), PHP_URL_SCHEME)) {
                $server['HTTPS'] = 'on';
            }
        }
        $suffix = 'rp'.bin2hex(random_bytes(4));
        $db = $this->getEntityManager()->getConnection();
        $db->beginTransaction();

        try {
            $sessions = [];
            foreach (['none', 'one', 'two', 'child', 'norepeat'] as $name) {
                $sessions[$name] = $this->createSession($suffix.' '.$name);
            }
            $sessions['none']->setDaysToNewRepetition(30);
            $sessions['one']->setDaysToNewRepetition(30);
            $sessions['two']->setDaysToNewRepetition(30);
            $sessions['child']->setDaysToNewRepetition(30)->setParentId((int) $sessions['one']->getId());
            $this->getEntityManager()->flush();
            // "one" has the child above; "two" has two children, which excludes it.
            foreach (['two-a', 'two-b'] as $name) {
                $this->createSession($suffix.' '.$name)->setParentId((int) $sessions['two']->getId());
            }
            $this->getEntityManager()->flush();

            $client->loginUser($this->getAdmin());
            $client->request('GET', '/admin/session-list-data?listType=replication&limit=50&keyword='.$suffix, [], [], $server);
            self::assertResponseIsSuccessful();
            $data = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

            $titles = array_column($data['items'], 'title');
            self::assertContains($suffix.' none', $titles, 'A repeating session without children is listed.');
            self::assertContains($suffix.' one', $titles, 'A repeating session with one child is listed.');
            self::assertNotContains($suffix.' two', $titles, 'A session with two children is not.');
            self::assertNotContains($suffix.' norepeat', $titles, 'A session that does not repeat is not.');
        } finally {
            $db->rollBack();
        }
    }
}
