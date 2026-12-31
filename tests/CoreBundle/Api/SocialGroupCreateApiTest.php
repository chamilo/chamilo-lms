<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Usergroup;
use Chamilo\CoreBundle\Repository\Node\UsergroupRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Who may create a social group: the administrators, and the other users when the platform lets them.
 */
final class SocialGroupCreateApiTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    #[DataProvider('settings')]
    public function testTheUsersCreateSocialGroupsWhenThePlatformLetsThem(string $socialTool, string $creation, int $status): void
    {
        $this->set($socialTool, $creation);

        $this->create($this->createUser('sgc_learner'), Usergroup::SOCIAL_CLASS, $status);
        $this->create($this->createUser('sgc_teacher', '', '', 'ROLE_TEACHER'), Usergroup::SOCIAL_CLASS, $status);
        $this->create($this->getAdmin(), Usergroup::SOCIAL_CLASS, 201);
    }

    public static function settings(): iterable
    {
        yield 'allowed' => ['true', 'true', 201];

        yield 'only administrators' => ['true', 'false', 403];

        yield 'without social network' => ['false', 'true', 403];
    }

    public function testOnlyAnAdministratorCreatesAClass(): void
    {
        $this->set('true', 'true');

        $this->create($this->createUser('sgc_class'), Usergroup::NORMAL_CLASS, 403);
        $this->create($this->getAdmin(), Usergroup::NORMAL_CLASS, 201);
    }

    public function testTheCreatorManagesTheGroupButCannotMakeItAClass(): void
    {
        $this->set('true', 'true');
        $user = $this->createUser('sgc_creator');
        $id = $this->create($user, Usergroup::SOCIAL_CLASS, 201);

        $repository = self::getContainer()->get(UsergroupRepository::class);
        self::assertSame(Usergroup::GROUP_USER_PERMISSION_ADMIN, $repository->getUserGroupRole($id, (int) $user->getId()));
        self::assertTrue($repository->isGroupInCurrentAccessUrl($id));

        $this->patch($user, $id, ['title' => 'Renamed'], 200);
        $this->patch($user, $id, ['groupType' => Usergroup::NORMAL_CLASS], 403);
        $this->patch($this->createUser('sgc_other'), $id, ['title' => 'Not mine'], 403);
        $this->patch($this->getAdmin(), $id, ['groupType' => Usergroup::NORMAL_CLASS], 200);
    }

    private function set(string $socialTool, string $creation): void
    {
        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('social.allow_social_tool', $socialTool);
        $settings->updateSetting('social.allow_students_to_create_groups_in_social', $creation);
    }

    private function create(User $user, int $type, int $status): int
    {
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request('POST', '/api/usergroups', [
            'json' => ['title' => 'sgc_group', 'visibility' => '1', 'groupType' => $type, 'allowMembersToLeaveGroup' => 0],
        ]);
        self::assertResponseStatusCodeSame($status);

        return 201 === $status ? (int) $response->toArray()['id'] : 0;
    }

    private function patch(User $user, int $id, array $data, int $status): void
    {
        $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request('PATCH', '/api/usergroups/'.$id, [
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
            'json' => $data,
        ]);
        self::assertResponseStatusCodeSame($status);
    }
}
