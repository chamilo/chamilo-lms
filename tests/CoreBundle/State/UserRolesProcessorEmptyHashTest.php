<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\State;

use ApiPlatform\Metadata\Patch;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\State\UserRolesProcessor;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * UserRolesProcessor::guardPasswordChange() must key a password change off a real plaintext
 * actually being supplied, not only off the stored hash differing from what was loaded:
 * setPlainPassword() blanks the hash to force Doctrine's dirty tracking even when called with
 * null/''. An account whose stored hash already happens to be '' (a corrupted or badly
 * imported row) would otherwise look "unchanged" even after a real plainPassword is set,
 * skipping the current-password requirement entirely. Invokes the processor directly,
 * bypassing HTTP: changing the authenticated admin's own password hash mid-request would
 * otherwise invalidate the session via Symfony's own password-change logout, which is a
 * separate (correct) behavior this test is not about.
 */
final class UserRolesProcessorEmptyHashTest extends KernelTestCase
{
    use ChamiloTestTrait;

    public function testEmptyStoredHashDoesNotBypassTheCurrentPasswordRequirement(): void
    {
        /** @var UserRepository $repo */
        $repo = self::getContainer()->get(UserRepository::class);
        $admin = $this->getAdmin();
        $root = $this->getAccessUrl();

        $user = $repo->createUser()
            ->setLastname('emptyhash')
            ->setFirstname('emptyhash')
            ->setUsername('urp_emptyhash_'.uniqid())
            ->setStatus(1)
            ->setPlainPassword('Original-Pass-1!')
            ->setEmail('urp_emptyhash_'.uniqid().'@example.com')
            ->setCreator($admin)
            ->setCurrentUrl($root)
            ->addAuthSourceByAuthentication(UserAuthSource::PLATFORM, $root)
        ;
        $user->addRole('ROLE_GLOBAL_ADMIN');
        $repo->updateUser($user);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user->setPassword('');
        $em->flush();
        $em->clear();

        /** @var User $user */
        $user = $repo->find($user->getId());
        $user->setPlainPassword('Brand-New-Pass-1!');

        self::getContainer()->get(TokenStorageInterface::class)
            ->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()))
        ;

        $processor = self::getContainer()->get(UserRolesProcessor::class);

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('The current password is missing or incorrect.');

        $processor->process($user, new Patch());
    }
}
