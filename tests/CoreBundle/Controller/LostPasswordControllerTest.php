<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use ExtraFieldValue;
use Login;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class LostPasswordControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    public function testAPasswordSentByMailMustBeChangedAtTheNextLogin(): void
    {
        self::bootKernel();
        Container::setContainer(self::getContainer());
        Container::setLegacyServices(self::getContainer());
        $user = $this->createUser('lost_password_mailed_'.uniqid());
        self::assertNotNull($user);
        $token = bin2hex(random_bytes(32));
        $user->setConfirmationToken($token);
        $user->setPasswordRequestedAt(new DateTime());
        $this->getEntityManager()->flush();
        $request = Request::create('/main/auth/lostPassword.php');
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get('request_stack')->push($request);

        Login::reset_password('wrong-token', $user->getId(), true);
        self::assertFalse($this->mustRenew($user->getId()));

        Login::reset_password($token, $user->getId(), true);
        self::assertTrue($this->mustRenew($user->getId()));
    }

    private function mustRenew(int $userId): bool
    {
        $value = (new ExtraFieldValue('user'))->get_values_by_handler_and_field_variable($userId, 'ask_new_password');

        return 1 === (int) ($value['value'] ?? 0);
    }
}
