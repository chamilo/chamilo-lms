<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Command;

use Chamilo\CoreBundle\Command\OAuth2BindSubjectIdsCommand;
use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\FederatedIdentityHelper;
use Chamilo\CoreBundle\Repository\ExtraFieldRepository;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * A subject id may belong to one account only: two rows with the same value make the
 * login ambiguous. A holder counts even when it is soft-deleted.
 */
final class OAuth2BindSubjectIdsCommandTest extends TestCase
{
    public function testSubjectHeldByASoftDeletedAccountIsNotBoundAgain(): void
    {
        $softDeleted = $this->user(4, 'old.account', User::SOFT_DELETED);
        $target = $this->user(5, 'jdoe', User::ACTIVE);

        [$tester, $writes] = $this->tester([$softDeleted, $target], holderIdsBySubject: ['abc' => [4]]);

        $status = $tester->execute(['provider' => 'keycloak', 'file' => $this->csv("jdoe,abc\n")]);

        self::assertSame(Command::FAILURE, $status);
        self::assertSame(0, $writes->count);
        self::assertStringContainsString('belongs to the user 4', $tester->getDisplay());
    }

    public function testFreeSubjectIsBound(): void
    {
        $target = $this->user(5, 'jdoe', User::ACTIVE);

        [$tester, $writes] = $this->tester([$target], holderIdsBySubject: []);

        $status = $tester->execute(['provider' => 'keycloak', 'file' => $this->csv("jdoe,abc\n")]);

        self::assertSame(Command::SUCCESS, $status);
        self::assertSame(1, $writes->count);
    }

    /**
     * @param array<int, User>               $users
     * @param array<string, array<int, int>> $holderIdsBySubject
     *
     * @return array{CommandTester, object{count: int}}
     */
    private function tester(array $users, array $holderIdsBySubject): array
    {
        $writes = new class {
            public int $count = 0;
        };

        $userRepo = $this->createStub(UserRepository::class);
        $userRepo->method('findOneBy')->willReturnCallback(static function (array $criteria) use ($users): ?User {
            foreach ($users as $user) {
                if ($user->getUsername() === ($criteria['username'] ?? null)) {
                    return $user;
                }
            }

            return null;
        });

        $extraFieldRepo = $this->createStub(ExtraFieldRepository::class);
        $extraFieldRepo->method('findByVariable')->willReturn($this->createStub(ExtraField::class));

        $valuesRepo = $this->createStub(ExtraFieldValuesRepository::class);
        $valuesRepo->method('findByVariableAndValue')->willReturnCallback(
            fn (ExtraField $field, int|string|null $value): array => array_map(
                function (int $id) use ($value): ExtraFieldValues {
                    $extraFieldValue = $this->createStub(ExtraFieldValues::class);
                    $extraFieldValue->method('getItemId')->willReturn($id);
                    $extraFieldValue->method('getFieldValue')->willReturn((string) $value);

                    return $extraFieldValue;
                },
                $holderIdsBySubject[(string) $value] ?? []
            )
        );
        $valuesRepo->method('updateItemData')->willReturnCallback(static function () use ($writes): null {
            ++$writes->count;

            return null;
        });

        $accessUrlRepo = $this->createStub(AccessUrlRepository::class);
        $accessUrlRepo->method('getFirstId')->willReturn(1);
        $accessUrlRepo->method('find')->willReturn(new AccessUrl());

        $helper = new FederatedIdentityHelper(
            $extraFieldRepo,
            $valuesRepo,
            $userRepo,
            new AccessUrlHelper($accessUrlRepo, new RequestStack()),
            $this->createStub(EntityManagerInterface::class),
        );

        return [new CommandTester(new OAuth2BindSubjectIdsCommand($helper, $userRepo)), $writes];
    }

    private function user(int $id, string $username, int $active): User
    {
        $user = (new User())->setUsername($username)->setActive($active);
        (new ReflectionProperty(User::class, 'id'))->setValue($user, $id);

        return $user;
    }

    private function csv(string $content): string
    {
        $file = tempnam(sys_get_temp_dir(), 'bind-subject-ids');
        file_put_contents($file, $content);

        return $file;
    }
}
