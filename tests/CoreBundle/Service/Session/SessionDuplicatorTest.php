<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\Session;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookEvaluation;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Component\CourseCopy\CourseArchiver;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use DateTimeZone;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use ZipArchive;

use const JSON_THROW_ON_ERROR;

/**
 * Copies of sessions, courses added to them and their reports, from the list of sessions of the administration.
 */
final class SessionDuplicatorTest extends WebTestCase
{
    use ChamiloTestTrait;

    private KernelBrowser $client;
    private User $coach;
    private User $tutor;
    private User $manager;
    private User $learner;
    private Course $course;
    private Session $session;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->coach = $this->createUser('sd_coach', '', '', 'ROLE_TEACHER');
        $this->tutor = $this->createUser('sd_tutor', '', '', 'ROLE_TEACHER');
        $this->manager = $this->createUser('sd_manager', '', '', 'ROLE_HR');
        $this->learner = $this->createUser('sd_learner');
        $this->course = $this->createCourse('SD Course');
        $this->session = $this->createSession('SD Session');
        // The dates of the sessions are in UTC, whatever the time zone of PHP is.
        $utc = new DateTimeZone('UTC');
        $this->session
            ->setAccessStartDate(new DateTime('2020-01-01 08:00:00', $utc))
            ->setAccessEndDate(new DateTime('2020-02-01 08:00:00', $utc))
            ->setDisplayStartDate(new DateTime('2020-01-01 08:00:00', $utc))
            ->setDisplayEndDate(new DateTime('2060-02-01 08:00:00', $utc))
            ->setCoachAccessStartDate(new DateTime('2050-01-01 08:00:00', $utc))
            ->setCoachAccessEndDate(null)
            ->setDescription('About the session')
            ->setVisibility(Session::INVISIBLE)
            ->addGeneralCoach($this->coach)
            ->addUserInSession(Session::STUDENT, $this->learner)
            ->addUserInSession(Session::HRM, $this->manager)
            ->addCourse($this->course)
        ;
        $this->session->addUserInCourse(Session::STUDENT, $this->learner, $this->course);
        $this->session->addUserInCourse(Session::COURSE_COACH, $this->tutor, $this->course);
        $this->getEntityManager()->flush();
        $this->client->loginUser($this->getAdmin());
    }

    public function testTheListCopiesTheSessionWithItsStaffButNotItsLearners(): void
    {
        $sessionId = $this->session->getId();
        $courseId = $this->course->getId();
        $data = $this->copyFromList('copy');
        self::assertSame([], $data['errors']);
        self::assertCount(1, $data['copied']);
        self::assertNotSame($sessionId, $data['copied'][0]);

        $copy = $this->reload($data['copied'][0]);
        $course = $this->getEntityManager()->find(Course::class, $courseId);
        self::assertSame('SD Session Copy', $copy->getTitle());
        self::assertSame('About the session', $copy->getDescription());
        self::assertSame(Session::INVISIBLE, $copy->getVisibility());
        self::assertTrue($copy->hasUserAsGeneralCoach($this->user($this->coach)));
        self::assertTrue($copy->hasUserInSession($this->user($this->manager), Session::HRM));
        self::assertFalse($copy->hasUserInSession($this->user($this->learner), Session::STUDENT));
        self::assertTrue($copy->hasUserInCourse($this->user($this->tutor), $course, Session::COURSE_COACH));
        self::assertFalse($copy->hasUserInCourse($this->user($this->learner), $course));
        self::assertSame(1, $copy->getNbrCourses());
        self::assertCount(1, $copy->getCourses());

        // What is over starts now and ends in one month. What is to come is kept.
        self::assertSame(gmdate('Y-m-d'), $copy->getAccessStartDate()->format('Y-m-d'));
        self::assertSame(gmdate('Y-m-d', time() + 30 * 86400), $copy->getAccessEndDate()->format('Y-m-d'));
        self::assertSame('2060-02-01 08:00:00', $copy->getDisplayEndDate()->format('Y-m-d H:i:s'));
        self::assertSame('2050-01-01 08:00:00', $copy->getCoachAccessStartDate()->format('Y-m-d H:i:s'));
        self::assertSame('2050-01-31 08:00:00', $copy->getCoachAccessEndDate()->format('Y-m-d H:i:s'));

        // Another copy gets a number: two sessions cannot have the same title.
        self::assertStringStartsWith('SD Session Copy_', $this->reload($this->copyFromList('copy')['copied'][0])->getTitle());
    }

    public function testASessionToComeWithoutEndCanBeCopied(): void
    {
        $this->session->setAccessStartDate(new DateTime('2050-01-01 08:00:00', new DateTimeZone('UTC')))->setAccessEndDate(null);
        $this->getEntityManager()->flush();

        $data = $this->copyFromList('copy');
        self::assertSame([], $data['errors']);
        self::assertSame('2050-01-31 08:00:00', $this->reload($data['copied'][0])->getAccessEndDate()->format('Y-m-d H:i:s'));
    }

    public function testTheContentOfTheSessionIsCopiedOnRequest(): void
    {
        $repository = self::getContainer()->get(CDocumentRepository::class);
        foreach (['SD of the session' => $this->session, 'SD of the course' => null] as $title => $session) {
            $document = (new CDocument())
                ->setFiletype('file')
                ->setTitle($title)
                ->setTemplate(false)
                ->setReadonly(false)
                ->setParent($this->course)
                ->setCreator($this->getAdmin())
                ->addCourseLink($this->course, $session, null, ResourceLink::VISIBILITY_PUBLISHED)
            ;
            $repository->create($document);
            $repository->addFileFromString($document, 'a.html', 'text/html', '<p>Hello</p>', true);
        }

        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('session.duplicate_specific_session_content_on_session_copy', 'true')
        ;
        self::assertSame([], $this->getDocuments($this->copyFromList('copy')['copied'][0]));
        // What an import that did not finish leaves: the files are not searched there.
        $backup = CourseArchiver::getBackupDir().'CourseArchiver_sd';
        mkdir($backup.'/document', 0o777, true);

        try {
            $copyId = $this->copyFromList('copy_with_content')['copied'][0];
        } finally {
            rmdir($backup.'/document');
            rmdir($backup);
        }
        self::assertSame(['SD of the session'], $this->getDocuments($copyId));
    }

    public function testTheGradebookIsAddedWithTheCourse(): void
    {
        $em = $this->getEntityManager();
        $course = $this->createCourse('SD Gradebook');
        $course->addUserAsTeacher($this->tutor);
        $root = $this->createCategory($course, 'Main', null)->setCertifMinScore(60);
        $child = $this->createCategory($course, 'Child', $root);
        $evaluation = (new GradebookEvaluation())
            ->setTitle('Oral')
            ->setCourse($course)
            ->setCategory($child)
            ->setWeight(40)
            ->setMax(20)
            ->setVisible(1)
            ->setType('evaluation')
        ;
        $em->persist($evaluation);
        $em->flush();
        $em->clear();

        $sessionId = (int) $this->session->getId();
        $courseId = (int) $course->getId();
        $this->addCourse($sessionId, $courseId, ['copyEvaluation' => true, 'copyTeachers' => true]);

        $session = $this->reload($sessionId);
        $course = $em->find(Course::class, $courseId);
        self::assertSame(2, $session->getNbrCourses());
        self::assertTrue($session->hasUserInCourse($this->user($this->learner), $course, Session::STUDENT));
        self::assertTrue($session->hasUserInCourse($this->user($this->tutor), $course, Session::COURSE_COACH));

        $repository = $em->getRepository(GradebookCategory::class);
        $categories = $repository->findBy(['course' => $course, 'session' => $session], ['id' => 'ASC']);
        self::assertSame(['Main', 'Child'], array_map(static fn (GradebookCategory $c): string => $c->getTitle(), $categories));
        self::assertSame(60, $categories[0]->getCertifMinScore());
        self::assertSame($categories[0], $categories[1]->getParent());
        self::assertSame('Oral', $categories[1]->getEvaluations()->first()->getTitle());
        self::assertNotNull($categories[0]->getDocument(), 'The session has its own certificate.');
        self::assertCount(1, $em->getRepository(GradebookEvaluation::class)->findBy(['category' => $child->getId()]));

        // The gradebook stays when the course leaves the session: it is not repeated when it comes back.
        $em->getConnection()->delete('session_rel_course', ['session_id' => $sessionId, 'c_id' => $courseId]);
        $em->clear();
        $this->addCourse($sessionId, $courseId, ['copyEvaluation' => true]);
        $em->clear();
        $evaluations = 0;
        foreach ($repository->findBy(['course' => $courseId, 'session' => $sessionId]) as $category) {
            $evaluations += $category->getEvaluations()->count();
        }
        self::assertSame(1, $evaluations);
        self::assertCount(1, $repository->findBy(['course' => $courseId, 'session' => $sessionId, 'parent' => null]));
    }

    public function testTheReportsOfTheCoursesAreExported(): void
    {
        $twin = $this->createCourse('SD Course');
        $empty = $this->createSession('SD Empty');
        $session = $this->reload($this->session->getId());
        $session->addCourse($this->getEntityManager()->find(Course::class, $twin->getId()));
        $this->getEntityManager()->flush();

        $this->post('export_csv', [$session->getId()]);
        self::assertResponseIsSuccessful();
        self::assertStringEndsWith('.csv', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        $lines = array_map(
            static fn (string $line): array => str_getcsv($line, ',', '"', ''),
            explode("\n", trim((string) $this->client->getResponse()->getContent()))
        );
        self::assertCount(2, $lines, 'The titles and the learner of the first course: the other one has nobody.');
        self::assertCount(20, $lines[1]);
        self::assertSame('Exercise average', $lines[0][11]);
        self::assertSame(['SD Session', 'SD Course', 'sd_learner'], [$lines[1][0], $lines[1][3], $lines[1][7]]);
        self::assertStringContainsString('%', $lines[1][11], 'It was always empty.');

        $this->post('export_csv', [$empty->getId()]);
        self::assertResponseStatusCodeSame(400);
        $this->post('export_zip', [$empty->getId()]);
        self::assertResponseStatusCodeSame(400);

        $this->post('export_zip', [$session->getId()]);
        self::assertResponseIsSuccessful();
        $path = (string) tempnam(sys_get_temp_dir(), 'sd');
        file_put_contents($path, $this->client->getInternalResponse()->getContent());
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path));
        self::assertSame(2, $zip->numFiles, 'One for each course, although they have the same title.');
        self::assertStringContainsString('sd_learner', (string) $zip->getFromName('SD Session_SD Course.csv').$zip->getFromIndex(1));
        $zip->close();
        unlink($path);
    }

    /**
     * @param array<string, bool> $options
     */
    private function addCourse(int $sessionId, int $courseId, array $options): void
    {
        $this->client->request(
            'POST',
            '/admin/session-enrollment-data/'.$sessionId.'/courses?cid=0&sid=0&gid=0',
            server: ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: json_encode(['ids' => [$courseId]] + $options, JSON_THROW_ON_ERROR)
        );
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
    }

    private function createCategory(Course $course, string $title, ?GradebookCategory $parent): GradebookCategory
    {
        $category = (new GradebookCategory())
            ->setTitle($title)
            ->setWeight(100)
            ->setVisible(true)
            ->setUser($this->getAdmin())
            ->setCourse($course)
            ->setParent($parent)
        ;
        $this->getEntityManager()->persist($category);

        return $category;
    }

    /**
     * @return list<string>
     */
    private function getDocuments(int $sessionId): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('d.title')
            ->from(CDocument::class, 'd')
            ->innerJoin('d.resourceNode', 'n')
            ->innerJoin('n.resourceLinks', 'l')
            ->where('l.session = :session')
            ->andWhere("d.filetype = 'file'")
            ->setParameter('session', $sessionId)
            ->getQuery()
            ->getSingleColumnResult()
        ;
    }

    private function reload(int $sessionId): Session
    {
        $this->getEntityManager()->clear();

        return self::getContainer()->get(SessionRepository::class)->find($sessionId);
    }

    private function user(User $user): User
    {
        return $this->getEntityManager()->find(User::class, $user->getId());
    }

    /**
     * @return array{success: bool, copied: list<int>, errors: list<int>}
     */
    private function copyFromList(string $action): array
    {
        $this->post($action, [$this->session->getId()]);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<int|null> $sessionIds
     */
    private function post(string $action, array $sessionIds): void
    {
        $this->client->request(
            'POST',
            '/admin/session-list-data-action',
            ['action' => $action, 'sessionIds' => $sessionIds],
            server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );
    }
}
