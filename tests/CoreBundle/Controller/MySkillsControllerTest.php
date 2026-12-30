<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelSkill;
use Chamilo\CoreBundle\Entity\SkillRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const COURSE_RELATION_TYPE_HRM;
use const JSON_THROW_ON_ERROR;

final class MySkillsControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->setting('skill.allow_skills_tool', 'true');
        $this->setting('skill.skill_levels_names', '');
    }

    public function testEveryoneSeesTheirOwnSkillsNewestFirst(): void
    {
        $course = $this->createCourse('My skills course');
        $first = $this->skill('First');
        $second = $this->skill('Second');
        foreach (['ROLE_STUDENT', 'ROLE_TEACHER'] as $role) {
            $user = $this->createUser('my_skills_'.uniqid(), role: $role);
            $this->acquire($user, $first, $course, '2020-01-02 03:04:05');
            $this->acquire($user, $second, null, '2021-01-02 03:04:05');
            $this->acquire($user, $this->skill('Removed'), null, '2022-01-02 03:04:05', SkillRelUser::STATUS_REMOVED);

            $data = $this->load($user);

            self::assertSame('own', $data['view']);
            self::assertNull($data['skillTree']);
            self::assertSame(['Second', 'First'], array_column($data['rows'], 'skill'));
            self::assertSame(['', 'My skills course'], array_column($data['rows'], 'course'));
            self::assertSame('2020-01-02T03:04:05+00:00', $data['rows'][1]['acquiredAt']);
            self::assertCount(2, $data['skills']);
        }
    }

    public function testTheSkillsAreInsideTheirTreeWhenTheLevelsHaveNames(): void
    {
        $this->setting('skill.skill_levels_names', '{"levels":{"1":"Area","2":"Skill"}}');
        $area = $this->skill('Area');
        $user = $this->createUser('my_skills_tree');
        $this->acquire($user, $this->skill('Inside', $area), null, '2020-01-02 03:04:05');

        $tree = $this->load($user)['skillTree'];

        self::assertSame('categories', $tree['mode']);
        self::assertSame(['Area', false], [$tree['nodes'][0]['title'], $tree['nodes'][0]['acquired']]);
        self::assertSame(['Inside', true], [$tree['nodes'][0]['children'][0]['title'], $tree['nodes'][0]['children'][0]['acquired']]);
    }

    public function testAStudentBossOnlyReadsTheLearnersTheyFollow(): void
    {
        $boss = $this->createUser('my_skills_boss', role: 'ROLE_STUDENT_BOSS');
        $followed = $this->createUser('my_skills_followed');
        $other = $this->createUser('my_skills_other');
        $this->follow($boss, $followed, UserRelUser::USER_RELATION_TYPE_BOSS);
        $skill = $this->skill('Led');
        $this->acquire($followed, $skill, null, '2020-01-02 03:04:05');
        $this->acquire($other, $skill, null, '2020-01-02 03:04:05');

        $data = $this->load($boss);
        self::assertSame(['boss', []], [$data['view'], $data['rows']]);
        self::assertSame([$followed->getId()], array_column($data['learners'], 'value'));

        self::assertSame(['Led'], array_column($this->load($boss, ['learner' => $followed->getId()])['rows'], 'skill'));
        $this->load($boss, ['learner' => $other->getId()], 403);
    }

    public function testAnHrManagerReadsTheCoursesAndUsersTheyFollow(): void
    {
        $hrm = $this->createUser('my_skills_hrm', role: 'ROLE_HR');
        $followedCourse = $this->createCourse('Followed course');
        $otherCourse = $this->createCourse('Other course');
        $this->em()->persist((new CourseRelUser())->setCourse($followedCourse)->setUser($hrm)->setStatus(4)->setRelationType(COURSE_RELATION_TYPE_HRM));
        $inCourse = $this->createUser('my_skills_in_course');
        $followed = $this->createUser('my_skills_employee');
        $stranger = $this->createUser('my_skills_stranger');
        $this->follow($hrm, $followed, UserRelUser::USER_RELATION_TYPE_HRM);
        $skill = $this->skill('Shared');
        $this->acquire($inCourse, $skill, $followedCourse, '2020-01-02 03:04:05');
        $this->acquire($followed, $skill, null, '2021-01-02 03:04:05');
        $this->acquire($stranger, $skill, $otherCourse, '2022-01-02 03:04:05');

        $data = $this->load($hrm);
        self::assertSame(['hrm', []], [$data['view'], $data['rows']]);
        self::assertSame([$followedCourse->getId()], array_column($data['courses'], 'value'));
        self::assertContains($skill->getId(), array_column($data['skills'], 'value'));
        self::assertNotContains(1, array_column($data['skills'], 'value'));

        self::assertCount(1, $this->load($hrm, ['course' => $followedCourse->getId()])['rows']);
        self::assertSame(
            ['2021-01-02T03:04:05+00:00', '2020-01-02T03:04:05+00:00'],
            array_column($this->load($hrm, ['skill' => $skill->getId()])['rows'], 'acquiredAt')
        );
        $this->load($hrm, ['course' => $otherCourse->getId()], 403);
    }

    public function testThePageNeedsAUserAndTheSkillsTool(): void
    {
        $this->client->request('GET', '/skill/my-skills-data', [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertContains($this->client->getResponse()->getStatusCode(), [302, 401, 403]);

        $this->setting('skill.allow_skills_tool', 'false');
        $this->load($this->createUser('my_skills_no_tool'), [], 403);
    }

    private function em(): EntityManagerInterface
    {
        return $this->getEntityManager();
    }

    private function setting(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
    }

    private function skill(string $title, ?Skill $parent = null): Skill
    {
        $skill = (new Skill())->setTitle($title)->setShortCode('')->setDescription('')->setAccessUrlId(1)->setIcon('')->setStatus(Skill::STATUS_ENABLED)->setUpdatedAt(new DateTime());
        $this->em()->persist($skill);
        $this->em()->persist((new SkillRelSkill())->setSkill($skill)->setParent($parent ?? $this->em()->find(Skill::class, 1))->setRelationType(0)->setLevel(0));
        $this->em()->flush();

        return $skill;
    }

    private function acquire(User $user, Skill $skill, ?Course $course, string $date, int $status = SkillRelUser::STATUS_ACQUIRED): void
    {
        $acquired = (new SkillRelUser())->setUser($user)->setSkill($skill)->setAcquiredSkillAt(new DateTime($date, new DateTimeZone('UTC')))->setStatus($status)->setArgumentation('')->setArgumentationAuthorId(0);
        if (null !== $course) {
            $acquired->setCourse($course);
        }
        $this->em()->persist($acquired);
        $this->em()->flush();
    }

    private function follow(User $follower, User $followed, int $relation): void
    {
        $this->em()->persist((new UserRelUser())->setUser($followed)->setFriend($follower)->setRelationType($relation));
        $this->em()->flush();
    }

    private function load(User $user, array $query = [], int $status = 200): array
    {
        $this->client->loginUser($this->em()->find(User::class, $user->getId()));
        $this->client->request('GET', '/skill/my-skills-data', $query, [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame($status);

        return 200 === $status ? json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR) : [];
    }
}
