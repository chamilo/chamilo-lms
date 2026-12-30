<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Level;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillLevelProfile;
use Chamilo\CoreBundle\Entity\SkillRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

use const JSON_THROW_ON_ERROR;

final class BadgeControllerTest extends WebTestCase
{
    use ChamiloTestTrait;

    private KernelBrowser $client;
    private User $learner;
    private Skill $skill;
    private SkillRelUser $issue;
    private Course $course;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->setting('skill.allow_skills_tool', 'true');
        $this->setting('skill.hide_skill_levels', 'false');
        $this->setting('skill.allow_private_skills', 'false');
        $this->setting('skill.allow_hr_skills_management', 'false');
        $this->course = $this->createCourse('Badge course');
        $this->learner = $this->createUser('badge_learner');
        $this->skill = (new Skill())->setTitle('Juggling "well"')->setShortCode('JUG')->setDescription('Five balls')->setAccessUrlId(1)->setIcon('')->setStatus(Skill::STATUS_ENABLED)->setUpdatedAt(new DateTime());
        $this->issue = (new SkillRelUser())->setUser($this->learner)->setSkill($this->skill)->setAcquiredSkillAt(new DateTime('2020-01-02 03:04:05'))->setArgumentation('Seen it')->setArgumentationAuthorId((int) $this->learner->getId());
        $this->em()->persist($this->skill);
        $this->em()->persist($this->issue);
        $this->em()->flush();
    }

    public function testAnyoneOpensTheSharedBadgeWithoutItsComments(): void
    {
        $this->client->request('GET', '/badge/'.$this->issue->getId());
        self::assertResponseIsSuccessful();
        $head = $this->client->getCrawler()->filter('meta[property="og:title"]')->attr('content');
        self::assertStringContainsString('Juggling "well"', (string) $head);
        self::assertSame('Five balls', $this->client->getCrawler()->filter('meta[property="og:description"]')->attr('content'));

        $boss = $this->boss();
        $this->send($boss, 'comment', ['text' => 'Great', 'value' => 8]);
        $this->client->restart();
        $data = $this->get('/badge/'.$this->issue->getId().'/data');
        self::assertSame('JUG', $data['skill']['shortCode']);
        self::assertFalse($data['canManage']);
        self::assertFalse($data['canShare']);
        self::assertSame([1, '8.00', [], []], [$data['badges'][0]['commentsCount'], $data['badges'][0]['average'], $data['badges'][0]['comments'], $data['badges'][0]['exportLinks']]);
    }

    public function testARemovedBadgeIsNotFound(): void
    {
        $this->issue->setStatus(SkillRelUser::STATUS_REMOVED);
        $this->em()->flush();

        $this->client->request('GET', '/badge/'.$this->issue->getId());
        self::assertResponseStatusCodeSame(404);
        $this->get('/badge/'.$this->issue->getId().'/data', 404);
    }

    public function testWhoReadsTheBadgesOfALearner(): void
    {
        $url = '/badge/'.$this->skill->getId().'/user/'.$this->learner->getId().'/data';
        $this->client->request('GET', $url, [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertContains($this->client->getResponse()->getStatusCode(), [302, 401, 403]);

        $this->login($this->learner);
        $own = $this->get($url);
        self::assertFalse($own['canManage']);
        self::assertArrayHasKey('v2', $own['badges'][0]['exportLinks']);

        $this->login($this->createUser('badge_stranger'));
        $this->get($url, 403);
        $this->login($this->boss());
        self::assertTrue($this->get($url)['canManage']);

        $teacher = $this->createUser('badge_teacher', role: 'ROLE_TEACHER');
        $this->login($teacher);
        $this->get($url, 403);
        $course = $this->em()->find(Course::class, $this->course->getId());
        $this->em()->persist((new CourseRelUser())->setCourse($course)->setUser($this->em()->find(User::class, $teacher->getId()))->setStatus(CourseRelUser::TEACHER)->setRelationType(0));
        $this->em()->persist((new CourseRelUser())->setCourse($course)->setUser($this->em()->find(User::class, $this->learner->getId()))->setStatus(CourseRelUser::STUDENT)->setRelationType(0));
        $this->em()->flush();
        $this->get($url, 403);
        $this->setting('skill.allow_private_skills', 'true');
        $this->login($teacher);
        self::assertFalse($this->get($url)['canManage']);
    }

    public function testOnlyWhoManagesTheLearnerCommentsAndChangesTheLevel(): void
    {
        $profile = (new SkillLevelProfile())->setTitle('Circus');
        $level = (new Level())->setTitle('Expert')->setShortTitle('E')->setPosition(1)->setProfile($profile);
        $this->em()->persist($profile);
        $this->em()->persist($level);
        $this->skill->setLevelProfile($profile);
        $this->em()->flush();

        $this->send($this->learner, 'comment', ['text' => 'I am great', 'value' => 10], 403);
        $this->send($this->learner, 'level', ['level' => $level->getId()], 403);

        $boss = $this->boss();
        $this->send($boss, 'comment', ['text' => ' ', 'value' => 5], 422);
        $this->send($boss, 'comment', ['text' => 'Too much', 'value' => 11], 422);
        $this->send($boss, 'comment', ['text' => 'No value']);
        $this->send($boss, 'comment', ['text' => 'Value', 'value' => 6]);
        $this->send($boss, 'level', ['level' => 999999], 422);
        $this->send($boss, 'level', ['level' => $level->getId()]);

        $data = $this->get('/badge/'.$this->skill->getId().'/user/'.$this->learner->getId().'/data');
        self::assertSame('Expert', $data['badges'][0]['level']);
        self::assertCount(2, $data['badges'][0]['comments']);
        self::assertSame('6.00', $data['badges'][0]['average'], 'A comment without a value does not count.');
        self::assertTrue($data['badges'][0]['canRemove']);
    }

    public function testNothingIsShownWithoutTheSkillsTool(): void
    {
        $this->setting('skill.allow_skills_tool', 'false');
        $this->login($this->learner);
        $this->get('/badge/'.$this->issue->getId().'/data', 403);
        $this->get('/badge/'.$this->skill->getId().'/user/'.$this->learner->getId().'/data', 403);
    }

    private function em(): EntityManagerInterface
    {
        return $this->getEntityManager();
    }

    private function boss(): User
    {
        $boss = $this->createUser('badge_boss', role: 'ROLE_STUDENT_BOSS');
        $this->em()->persist((new UserRelUser())->setUser($this->em()->find(User::class, $this->learner->getId()))->setFriend($boss)->setRelationType(UserRelUser::USER_RELATION_TYPE_BOSS));
        $this->em()->flush();

        return $boss;
    }

    private function setting(string $name, string $value): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting($name, $value);
    }

    private function login(User $user): void
    {
        $this->client->loginUser($this->em()->find(User::class, $user->getId()));
    }

    private function get(string $url, int $status = 200): array
    {
        $this->client->request('GET', $url, [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame($status);

        return 200 === $status ? json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR) : [];
    }

    private function send(User $user, string $action, array $data, int $status = 200): void
    {
        $this->login($user);
        $this->client->jsonRequest('POST', '/badge/'.$this->issue->getId().'/'.$action, $data, ['HTTP_SEC_FETCH_SITE' => 'same-origin']);
        self::assertResponseStatusCodeSame($status);
    }
}
