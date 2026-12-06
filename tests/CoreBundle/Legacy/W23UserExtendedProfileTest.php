<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Legacy;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use UserManager;

/**
 * UserManager::saveExtendedProfileFields(): the extended profile storage of auth/registration.php, which used
 * to run "UPDATE user ... WHERE user_id = x" (the key of user is id) and so never stored anything.
 */
final class W23UserExtendedProfileTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($httpSession);
        self::getContainer()->get('request_stack')->push($request);
        Container::setContainer(self::getContainer());
        Container::setSession($httpSession);
        Container::setRequest($request);
        Database::setManager($this->getEntityManager());
        Database::setConnection($this->getEntityManager()->getConnection());
    }

    private function row(int $id): array
    {
        return $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT competences, diplomas, teach, openarea FROM user WHERE id = ?',
            [$id]
        );
    }

    public function testGivenFieldsAreStoredForThatUserOnly(): void
    {
        $user = $this->createUser('w23ep-a');
        $other = $this->createUser('w23ep-b');
        $this->getEntityManager()->flush();
        $this->getEntityManager()->clear();

        $this->assertTrue(UserManager::saveExtendedProfileFields((int) $user->getId(), [
            'competences' => 'php',
            'teach' => "it's ok",
        ]));

        $row = $this->row((int) $user->getId());
        $this->assertSame('php', $row['competences']);
        $this->assertSame("it's ok", $row['teach']);
        $this->assertNull($row['diplomas'], 'a field that was not given is untouched');
        $this->assertNull($row['openarea']);
        $this->assertNull($this->row((int) $other->getId())['competences'], 'another user is untouched');
    }

    public function testUnknownKeysAreIgnoredAndNothingGivenStoresNothing(): void
    {
        $user = $this->createUser('w23ep-c');
        $this->getEntityManager()->flush();
        $this->getEntityManager()->clear();

        $this->assertFalse(UserManager::saveExtendedProfileFields((int) $user->getId(), []));
        $this->assertFalse(UserManager::saveExtendedProfileFields((int) $user->getId(), ['email' => 'x@example.com']));
        $this->assertFalse(UserManager::saveExtendedProfileFields(0, ['teach' => 'x']));
        $this->assertNotSame('x@example.com', $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT email FROM user WHERE id = ?',
            [$user->getId()]
        ));
    }
}
