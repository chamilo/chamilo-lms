<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\LpAdvancedAccessHelper;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\ChamiloTestTrait;
use DateTimeImmutable;
use DateTimeZone;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The access dates of a learning path are written in the time zone of the teacher, and saved in UTC, like the
 * other dates: otherwise the learner enters at a wrong time, by the UTC offset of the teacher.
 */
class LpAdvancedAccessDatesTest extends WebTestCase
{
    use ChamiloTestTrait;

    /**
     * Never UTC, where a missing conversion makes no difference. Lima is always at UTC-5.
     */
    private const string TEACHER_TIMEZONE = 'America/Lima';

    private KernelBrowser $client;
    private User $teacher;
    private User $student;
    private Course $course;
    private CLp $lp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = static::createClient();
        self::getContainer()->get(SettingsManager::class)->updateSetting('profile.use_users_timezone', 'true');

        $this->teacher = $this->createUser('lpad_teacher');
        $this->teacher->setTimezone(self::TEACHER_TIMEZONE);
        $this->student = $this->createUser('lpad_student');
        $this->course = $this->createCourse('lpad course');
        $this->course->setVisibility(Course::REGISTERED);
        $this->course->addUserAsTeacher($this->teacher);
        $this->course->addUserAsStudent($this->student);
        self::getContainer()->get(CourseRepository::class)->update($this->course);

        $this->lp = (new CLp())
            ->setTitle('lpad lp')
            ->setTheme('chamilo')
            ->setAuthor('author')
            ->setParent($this->course)
            ->setCreator($this->teacher)
            ->setLpType(CLp::LP_TYPE)
            ->setSubscribeUsers(1)
            ->addCourseLink($this->course)
        ;
        self::getContainer()->get(CLpRepository::class)->createLp($this->lp);

        $this->client->loginUser($this->teacher);
    }

    public function testTheDatesAreSavedInUtc(): void
    {
        $this->saveDates('2027-01-15T10:00', '2027-01-15T21:30');
        $this->assertResponseIsSuccessful();

        $this->assertSame(
            ['start_date' => '2027-01-15 15:00:00', 'end_date' => '2027-01-16 02:30:00'],
            $this->getEntityManager()->getConnection()->fetchAssociative(
                'SELECT start_date, end_date FROM c_lp_rel_user WHERE lp_id = ? AND user_id = ?',
                [$this->lp->getIid(), $this->student->getId()]
            )
        );
    }

    public function testTheDatesAreShownInTheTimeZoneOfTheUser(): void
    {
        $this->saveDates('2027-01-15T10:00', '2027-01-15T21:30');
        $this->assertResponseIsSuccessful();

        $restriction = $this->shownRestriction();
        $this->assertSame('2027-01-15T10:00', $restriction['startDate']);
        $this->assertSame('2027-01-15T21:30', $restriction['endDate']);

        // Another teacher reads the same moment in the time zone of that teacher.
        $connection = $this->getEntityManager()->getConnection();
        $connection->update('user', ['timezone' => 'Asia/Tokyo'], ['id' => $this->teacher->getId()]);
        $this->getEntityManager()->clear();
        $this->client->loginUser($this->getUser('lpad_teacher'));

        $restriction = $this->shownRestriction();
        $this->assertSame('2027-01-16T00:00', $restriction['startDate']);
        $this->assertSame('2027-01-16T11:30', $restriction['endDate']);
    }

    public function testTheLearnerEntersOnlyBetweenTheTwoDates(): void
    {
        $this->saveDates($this->teacherTime('-1 hour'), $this->teacherTime('+1 hour'));
        $this->assertResponseIsSuccessful();
        $this->assertTrue($this->learnerMayEnter());

        $this->saveDates($this->teacherTime('+1 hour'), $this->teacherTime('+2 hours'));
        $this->assertResponseIsSuccessful();
        $this->assertFalse($this->learnerMayEnter(), 'the access has not started');

        $this->saveDates($this->teacherTime('-2 hours'), $this->teacherTime('-1 hour'));
        $this->assertResponseIsSuccessful();
        $this->assertFalse($this->learnerMayEnter(), 'the access has ended');
    }

    public function testAnInvalidDateIsRefused(): void
    {
        $this->saveDates('not a date', '2027-01-15T12:00');
        $this->assertResponseStatusCodeSame(400);

        $this->saveDates('2027-01-15T12:00', '2027-01-15T10:00');
        $this->assertResponseStatusCodeSame(400);

        $this->assertSame(0, (int) $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM c_lp_rel_user WHERE lp_id = ?',
            [$this->lp->getIid()]
        ));
    }

    private function saveDates(string $startDate, string $endDate): void
    {
        $this->client->request(
            'POST',
            '/resources/lp/'.$this->lp->getIid().'/advanced-access/user?cid='.$this->course->getId(),
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'],
            (string) json_encode([
                'userId' => $this->student->getId(),
                'startDate' => $startDate,
                'endDate' => $endDate,
                'isOpenWithoutDate' => false,
            ]),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function shownRestriction(): array
    {
        $this->client->request(
            'GET',
            '/resources/lp/'.$this->lp->getIid().'/advanced-access-data?cid='.$this->course->getId()
        );
        $this->assertResponseIsSuccessful();
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        $users = array_column($data['users'], null, 'id');

        return $users[(int) $this->student->getId()]['individualRestriction'];
    }

    private function learnerMayEnter(): bool
    {
        $em = $this->getEntityManager();
        $em->clear();
        $course = $em->find(Course::class, $this->course->getId());
        $lp = $em->find(CLp::class, $this->lp->getIid());
        $student = $em->find(User::class, $this->student->getId());
        self::assertNotNull($course);
        self::assertNotNull($lp);
        self::assertNotNull($student);

        return self::getContainer()->get(LpAdvancedAccessHelper::class)->isAllowed($course, $lp, null, $student);
    }

    private function teacherTime(string $offset): string
    {
        return (new DateTimeImmutable($offset, new DateTimeZone(self::TEACHER_TIMEZONE)))->format('Y-m-d\TH:i');
    }
}
