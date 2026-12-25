<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Session;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Sequence;
use Chamilo\CoreBundle\Entity\SequenceResource;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionCategory;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\CourseCodeHelper;
use Chamilo\CoreBundle\Helpers\CourseHelper;
use Chamilo\CoreBundle\Service\Session\NewSession;
use Chamilo\CoreBundle\Service\Session\SessionCategoryWriter;
use Chamilo\CoreBundle\Service\Session\SessionRefusedException;
use Chamilo\CoreBundle\Service\Session\SessionWriter;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\Tests\ChamiloTestTrait;
use Database;
use DateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class SessionWriterTest extends KernelTestCase
{
    use ChamiloTestTrait;

    private SessionWriter $writer;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $this->getEntityManager();
        Container::setContainer($container);
        Database::setManager($em);
        Database::setConnection($em->getConnection());
        $httpSession = new HttpSession(new MockArraySessionStorage());
        $httpSession->set('access_url_id', $this->getAccessUrl()->getId());
        $request = Request::create('/');
        $request->setSession($httpSession);
        $container->get('request_stack')->push($request);
        Container::setSession($httpSession);
        Container::$twig = $container->get('twig');
        $settings = $container->get(SettingsManager::class);
        $settings->setUrl($this->getAccessUrl());
        $settings->updateSetting('mail.mailer_from_email', 'platform@example.com');
        $_SERVER['REQUEST_URI'] = '/';
        $_SERVER['HTTP_USER_AGENT'] ??= 'test';

        $admin = $this->getUser('admin');
        $container->get('security.token_storage')->setToken(new UsernamePasswordToken($admin, 'main', $admin->getRoles()));
        $httpSession->set('_user', ['id' => $admin->getId()]);
        $settings->updateSetting('platform.timezone', 'UTC');
        $settings->updateSetting('profile.use_users_timezone', 'false');
        $settings->updateSetting('session.session_days_before_coach_access', '3');
        $settings->updateSetting('session.session_days_after_coach_access', '0');
        $this->writer = $container->get(SessionWriter::class);
    }

    public function testASessionIsCreatedWithItsDates(): void
    {
        $coach = $this->createUser('session_coach', '', '', 'ROLE_TEACHER');
        $session = $this->writer->create(new NewSession(
            ' Writer dates ',
            '2030-01-10 08:00',
            '2030-02-10 08:00',
            coachIds: [(int) $coach->getId()]
        ));

        self::assertSame('Writer dates', $session->getTitle());
        self::assertSame('2030-01-10 08:00', $session->getAccessStartDate()?->format('Y-m-d H:i'));
        self::assertNull($session->getDisplayStartDate());
        self::assertSame('2030-01-07 08:00', $session->getCoachAccessStartDate()?->format('Y-m-d H:i'), 'Three days before.');
        self::assertNull($session->getCoachAccessEndDate());
        self::assertSame([$coach], $session->getGeneralCoaches()->getValues());
        self::assertCount(1, $session->getSessionAdmins());
        self::assertCount(1, $session->getUrls());

        $byDuration = $this->writer->create(new NewSession('Writer duration', '2030-01-10 08:00', duration: 30));
        self::assertSame(30, $byDuration->getDuration());
        self::assertNull($byDuration->getAccessStartDate());
        self::assertNull($byDuration->getCoachAccessEndDate());
    }

    #[DataProvider('provideRefusedSessions')]
    public function testTheSessionsThatAreRefused(NewSession $data): void
    {
        $this->writer->create(new NewSession('Writer taken'));

        $this->expectException(SessionRefusedException::class);
        $this->writer->create($data);
    }

    /**
     * @return iterable<string, array{NewSession}>
     */
    public static function provideRefusedSessions(): iterable
    {
        yield 'no title' => [new NewSession(' ')];

        yield 'title of another one' => [new NewSession('Writer taken')];

        yield 'bad date' => [new NewSession('Writer bad', '2030-02-31 08:00')];

        yield 'end before the start' => [new NewSession('Writer bad', '2030-02-01 08:00', '2030-01-01 08:00')];
    }

    public function testARepeatedTitleGetsANumber(): void
    {
        $this->writer->create(new NewSession('Writer copy'));

        self::assertSame('Writer copy_2', $this->writer->create(new NewSession('Writer copy', renumber: true))->getTitle());
    }

    public function testTheCoursesMoveOnePlace(): void
    {
        $session = $this->writer->create(new NewSession('Writer courses'));
        $courses = array_map($this->createCourse(...), ['Writer A', 'Writer B', 'Writer C']);
        foreach ($courses as $course) {
            $session->addCourse($course);
        }
        $this->getEntityManager()->flush();
        $sessionId = (int) $session->getId();
        [$a, $b, $c] = array_map(static fn (Course $course): int => (int) $course->getId(), $courses);

        self::assertTrue($this->writer->moveCourse($sessionId, $c, true));
        self::assertSame([$a, $c, $b], $this->getCourseIds($sessionId));
        self::assertTrue($this->writer->moveCourse($sessionId, $a, false));
        self::assertSame([$c, $a, $b], $this->getCourseIds($sessionId));
        self::assertFalse($this->writer->moveCourse($sessionId, $c, true), 'The first one.');
        self::assertFalse($this->writer->moveCourse($sessionId, 999999999, true));
        self::assertSame([$c, $a, $b], $this->getCourseIds($sessionId));
    }

    public function testASessionThatASequenceNeedsIsNotDeleted(): void
    {
        $em = $this->getEntityManager();
        $session = $this->writer->create(new NewSession('Writer sequence'));
        $sessionId = (int) $session->getId();
        $sequence = (new Sequence())->setTitle('Writer')->setGraph('');
        $resource = (new SequenceResource())
            ->setSequence($sequence)
            ->setType(SequenceResource::SESSION_TYPE)
            ->setResourceId($sessionId)
        ;
        $em->persist($sequence);
        $em->persist($resource);
        $em->flush();

        try {
            $this->writer->delete($session);
            self::fail('The session must stay.');
        } catch (SessionRefusedException) {
            self::assertNotNull($em->find(Session::class, $sessionId));
        }

        $em->remove($resource);
        $em->flush();
        $this->writer->delete($session);
        self::assertNull($em->find(Session::class, $sessionId));
    }

    public function testTheSessionsStayWithoutTheirCategory(): void
    {
        $em = $this->getEntityManager();
        $categories = self::getContainer()->get(SessionCategoryWriter::class);
        $category = $categories->create($this->getAccessUrl(), 'Writer', new DateTime('2030-01-01'), new DateTime('2030-02-01'));
        $categories->update($category, 'Writer edited', new DateTime('2030-01-02'));
        $categoryId = (int) $category->getId();
        $session = $this->writer->create(new NewSession('Writer category', categoryId: $categoryId));
        self::assertSame('Writer edited', $session->getCategory()?->getTitle());
        self::assertNull($category->getDateEnd());

        $categories->delete([$categoryId]);
        $em->clear();

        self::assertNull($em->find(SessionCategory::class, $categoryId));
        $session = $em->find(Session::class, $session->getId());
        self::assertNotNull($session);
        self::assertNull($session->getCategory());
    }

    public function testTheCodesHaveNoAccents(): void
    {
        self::assertSame('CURSONANDU1', CourseCodeHelper::normalize('Curso Ñandú-1.'));
        self::assertSame('', CourseCodeHelper::normalize('¿?'));
        self::assertSame(CourseHelper::MAX_COURSE_LENGTH_CODE, \strlen(CourseCodeHelper::normalize(str_repeat('abc', 40))));
    }

    public function testTheTemplateOfTheNewCoursesIsRead(): void
    {
        $courseHelper = self::getContainer()->get(CourseHelper::class);
        $course = $this->createCourse('Writer template');
        self::assertSame(0, $courseHelper->getDefaultTemplateId());

        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('course.course_creation_use_template', (string) $course->getId())
        ;

        self::assertSame($course->getId(), $courseHelper->getDefaultTemplateId());
    }

    /**
     * @return list<int>
     */
    private function getCourseIds(int $sessionId): array
    {
        return array_map('intval', $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT c_id FROM session_rel_course WHERE session_id = ? ORDER BY position',
            [$sessionId]
        ));
    }
}
