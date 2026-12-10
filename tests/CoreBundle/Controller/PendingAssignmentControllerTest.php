<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CStudentPublication;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;

/**
 * The "Pending assignments" page (formerly work/pending.php) lists the work learners submitted in every course
 * the user corrects. What matters is WHO sees WHICH submission: an administrator every course of the URL, a
 * teacher only the courses they teach (never one where they are only a learner) and the sessions they coach,
 * the base course teacher the sessions of that course only with
 * session.assignment_base_course_teacher_access_to_all_session, and a learner nothing at all.
 */
final class PendingAssignmentControllerTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const string URI = '/assignments/pending-data';

    protected function tearDown(): void
    {
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('session.assignment_base_course_teacher_access_to_all_session', 'false')
        ;

        parent::tearDown();
    }

    public function testAnAdministratorSeesEverySubmittedWorkButNotTheFoldersNorTheDeletedOrUnpublishedOnes(): void
    {
        $course = $this->createCourse('Pending admin course');
        $folder = $this->folder($course, 'Pending admin folder');
        $learner = $this->createUser('pnd_admin_learner');
        $other = $this->createUser('pnd_admin_other');
        $this->submission($folder, $learner, 'pnd_open');
        $this->submission($folder, $other, 'pnd_graded', ['qualification' => 6.0, 'qualificatorId' => (int) $this->getAdmin()->getId()]);
        $this->submission($folder, $learner, 'pnd_hidden_flag', ['active' => 0]);
        $this->submission($folder, $learner, 'pnd_deleted', ['active' => 2]);
        $this->submission($folder, $learner, 'pnd_draft', ['visibility' => ResourceLink::VISIBILITY_DRAFT]);

        $data = $this->fetch($this->createUser('pnd_admin', '', '', 'ROLE_ADMIN'), ['course' => $course->getId()]);

        $this->assertSame(['pnd_graded', 'pnd_hidden_flag', 'pnd_open'], $this->titles($data));
        $this->assertSame(3, $data['totalItems']);
        $graded = $this->item($data, 'pnd_graded');
        $this->assertSame('Pending admin folder', $graded['assignmentTitle']);
        $this->assertTrue($graded['reviewed']);
        $this->assertSame(6.0, (float) $graded['qualification']);
        $this->assertNull($this->item($data, 'pnd_open')['qualification'], 'no score yet is shown as no score');
        $this->assertContains($course->getId(), array_column($data['courseOptions'], 'id'));
    }

    public function testTheListFiltersByReviewStatus(): void
    {
        $course = $this->createCourse('Pending status course');
        $folder = $this->folder($course, 'Pending status folder');
        $this->submission($folder, $this->createUser('pnd_status_a'), 'pnd_not_reviewed');
        $this->submission($folder, $this->createUser('pnd_status_b'), 'pnd_reviewed', ['qualificatorId' => (int) $this->getAdmin()->getId()]);
        $admin = $this->createUser('pnd_status_admin', '', '', 'ROLE_ADMIN');

        $this->assertSame(['pnd_not_reviewed'], $this->titles($this->fetch($admin, ['course' => $course->getId(), 'status' => 2])));
        $this->assertSame(['pnd_reviewed'], $this->titles($this->fetch($admin, ['course' => $course->getId(), 'status' => 3])));
        $this->assertSame(['pnd_not_reviewed', 'pnd_reviewed'], $this->titles($this->fetch($admin, ['course' => $course->getId(), 'status' => 99])), 'an unknown status lists everything');
    }

    public function testSortingOnlyAcceptsKnownColumnsAndPagingKeepsTheTotal(): void
    {
        $course = $this->createCourse('Pending sort course');
        $folder = $this->folder($course, 'Pending sort folder');
        $learner = $this->createUser('pnd_sort_learner');
        foreach (['b' => '2020-02-01', 'a' => '2020-03-01', 'c' => '2020-01-01'] as $letter => $date) {
            $this->submission($folder, $learner, 'pnd_'.$letter, ['sentDate' => new DateTime($date)]);
        }
        $admin = $this->createUser('pnd_sort_admin', '', '', 'ROLE_ADMIN');
        $query = ['course' => $course->getId()];

        $this->assertSame(['pnd_a', 'pnd_b', 'pnd_c'], $this->orderedTitles($this->fetch($admin, $query + ['sort' => 'title', 'order' => 'asc'])));
        $this->assertSame(['pnd_c', 'pnd_b', 'pnd_a'], $this->orderedTitles($this->fetch($admin, $query + ['sort' => 'title', 'order' => 'desc'])));
        $this->assertSame(['pnd_c', 'pnd_b', 'pnd_a'], $this->orderedTitles($this->fetch($admin, $query + ['sort' => 'sentDate', 'order' => 'asc'])));
        // An unknown column falls back to the sent date: it never reaches the query.
        $this->assertSame(['pnd_c', 'pnd_b', 'pnd_a'], $this->orderedTitles($this->fetch($admin, $query + ['sort' => '1; DROP TABLE user', 'order' => 'asc'])));

        $secondPage = $this->fetch($admin, $query + ['sort' => 'title', 'order' => 'asc', 'page' => 2, 'itemsPerPage' => 2]);
        $this->assertSame(['pnd_c'], $this->orderedTitles($secondPage));
        $this->assertSame(3, $secondPage['totalItems']);
    }

    public function testTheWorkOfInviteesIsLeftOut(): void
    {
        $course = $this->createCourse('Pending invitee course');
        $folder = $this->folder($course, 'Pending invitee folder');
        $invitee = $this->createUser('pnd_invitee');
        $invitee->setStatus(20);
        $this->getEntityManager()->flush();
        $this->submission($folder, $invitee, 'pnd_invited');
        $this->submission($folder, $this->createUser('pnd_invitee_learner'), 'pnd_normal');

        $data = $this->fetch($this->createUser('pnd_invitee_admin', '', '', 'ROLE_ADMIN'), ['course' => $course->getId()]);

        $this->assertSame(['pnd_normal'], $this->titles($data));
    }

    public function testALearnerCannotOpenTheList(): void
    {
        $learner = $this->createUser('pnd_learner_only');

        $this->createClientWithCredentials($this->getUserTokenFromUser($learner))->request('GET', self::URI);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testATeacherOnlySeesTheCoursesTheyTeachNotTheOnesWhereTheyAreALearner(): void
    {
        $taught = $this->createCourse('Pending taught course');
        $followed = $this->createCourse('Pending followed course');
        $teacher = $this->createUser('pnd_teacher', '', '', 'ROLE_TEACHER');
        $this->subscribe($taught, $teacher, true);
        $this->subscribe($followed, $teacher, false);
        $classmate = $this->createUser('pnd_teacher_classmate');
        $this->submission($this->folder($taught, 'Pending taught folder'), $classmate, 'pnd_taught');
        $this->submission($this->folder($followed, 'Pending followed folder'), $classmate, 'pnd_classmate');

        $data = $this->fetch($teacher);

        $this->assertSame(['pnd_taught'], $this->titles($data));
        $this->assertSame([$taught->getId()], array_column($data['courseOptions'], 'id'));
        $this->assertSame([], $this->titles($this->fetch($teacher, ['course' => $followed->getId()])), 'asking for that course explicitly changes nothing');
    }

    public function testASessionCoachSeesTheSessionsTheyCoachAndNoOther(): void
    {
        $course = $this->createCourse('Pending coach course');
        $course2 = $this->createCourse('Pending coach course 2');
        $coach = $this->createUser('pnd_coach', '', '', 'ROLE_TEACHER');
        $learner = $this->createUser('pnd_coach_learner');

        $courseCoachSession = $this->createSession('Pending course coach session')->addCourse($course);
        $courseCoachSession->addUserInCourse(Session::COURSE_COACH, $coach, $course);
        $generalCoachSession = $this->createSession('Pending general coach session')->addCourse($course2)->addGeneralCoach($coach);
        $foreignSession = $this->createSession('Pending foreign session')->addCourse($course);
        $this->getEntityManager()->flush();

        $this->submission($this->folder($course, 'Pending cc folder', $courseCoachSession), $learner, 'pnd_course_coach', [], $courseCoachSession);
        $this->submission($this->folder($course2, 'Pending gc folder', $generalCoachSession), $learner, 'pnd_general_coach', [], $generalCoachSession);
        $this->submission($this->folder($course, 'Pending foreign folder', $foreignSession), $learner, 'pnd_not_his_session', [], $foreignSession);
        $this->submission($this->folder($course, 'Pending base folder'), $learner, 'pnd_base_course');

        $this->assertSame(['pnd_course_coach', 'pnd_general_coach'], $this->titles($this->fetch($coach)), 'both coach roles, and neither another session nor the base course');
        $this->assertSame(['pnd_general_coach'], $this->titles($this->fetch($coach, ['course' => $course2->getId()])));
        $this->assertSame([], $this->titles($this->fetch($coach, ['status' => 3])), 'the status filter still applies');
    }

    public function testTheBaseCourseTeacherSeesTheSessionsOfTheCourseOnlyWhenTheSettingIsOn(): void
    {
        $course = $this->createCourse('Pending setting course');
        $teacher = $this->createUser('pnd_setting_teacher', '', '', 'ROLE_TEACHER');
        $this->subscribe($course, $teacher, true);
        $session = $this->createSession('Pending setting session')->addCourse($course);
        $this->getEntityManager()->flush();
        $learner = $this->createUser('pnd_setting_learner');
        $this->submission($this->folder($course, 'Pending setting base folder'), $learner, 'pnd_in_base_course');
        $this->submission($this->folder($course, 'Pending setting session folder', $session), $learner, 'pnd_in_session', [], $session);
        $settings = self::getContainer()->get(SettingsManager::class);

        $settings->updateSetting('session.assignment_base_course_teacher_access_to_all_session', 'false');
        $this->assertSame(['pnd_in_base_course'], $this->titles($this->fetch($teacher)));

        $settings->updateSetting('session.assignment_base_course_teacher_access_to_all_session', 'true');
        $this->assertSame(['pnd_in_base_course', 'pnd_in_session'], $this->titles($this->fetch($teacher)));
    }

    private function subscribe(Course $course, User $user, bool $asTeacher): void
    {
        $asTeacher ? $course->addUserAsTeacher($user) : $course->addUserAsStudent($user);
        self::getContainer()->get(CourseRepository::class)->update($course);
    }

    private function folder(Course $course, string $title, ?Session $session = null): CStudentPublication
    {
        $folder = (new CStudentPublication())
            ->setTitle($title)
            ->setParent($course)
            ->setFiletype('folder')
            ->setWeight(100)
            ->setCreator($this->getAdmin())
            ->setUser($this->getAdmin())
            ->setActive(1)
            ->addCourseLink($course, $session)
        ;
        $this->getEntityManager()->persist($folder);
        $this->getEntityManager()->flush();

        return $folder;
    }

    /**
     * @param array{qualification?: float, qualificatorId?: int, active?: int, visibility?: int, sentDate?: DateTime} $options
     */
    private function submission(CStudentPublication $folder, User $learner, string $title, array $options = [], ?Session $session = null): void
    {
        $course = $folder->getFirstResourceLink()?->getCourse();
        $this->assertNotNull($course);

        $submission = (new CStudentPublication())
            ->setTitle($title)
            ->setPublicationParent($folder)
            ->setParent($folder)
            ->setFiletype('file')
            ->setWeight(100)
            ->setCreator($learner)
            ->setUser($learner)
            ->setActive($options['active'] ?? 1)
            ->setAccepted(true)
            ->setSentDate($options['sentDate'] ?? new DateTime())
            ->setQualification($options['qualification'] ?? 0.0)
            ->setQualificatorId($options['qualificatorId'] ?? 0)
            ->addCourseLink($course, $session, null, $options['visibility'] ?? ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $this->getEntityManager()->persist($submission);
        $this->getEntityManager()->flush();
    }

    /**
     * @param array<string, null|int|string> $query
     *
     * @return array<string, mixed>
     */
    private function fetch(User $user, array $query = []): array
    {
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($user))->request(
            'GET',
            self::URI.([] === $query ? '' : '?'.http_build_query($query))
        );
        $this->assertResponseIsSuccessful();

        return $response->toArray();
    }

    /**
     * @return string[] the titles created by this test, sorted
     */
    private function titles(array $data): array
    {
        $titles = $this->orderedTitles($data);
        sort($titles);

        return $titles;
    }

    /**
     * @return string[] the titles created by this test, in the order of the response
     */
    private function orderedTitles(array $data): array
    {
        return array_values(array_filter(
            array_column($data['items'], 'title'),
            static fn (string $title): bool => str_starts_with($title, 'pnd_')
        ));
    }

    private function item(array $data, string $title): array
    {
        foreach ($data['items'] as $item) {
            if ($title === $item['title']) {
                return $item;
            }
        }

        $this->fail('Missing submission '.$title);
    }
}
