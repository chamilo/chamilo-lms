<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Api;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\CourseBundle\Repository\CLpItemRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A base course resource is shared by the course and all its sessions. A coach of one session must not change it,
 * neither through the exercise editors nor through a learning path of the session.
 */
final class SessionCoachBaseContentApiSecurityTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private Course $course;
    private Session $session;
    private User $teacher;
    private User $coach;

    public function testTheCoachCannotChangeABaseCourseExercise(): void
    {
        $this->createContext('config');
        $quiz = $this->quiz('Base exercise', false);
        $url = '/api/exercise/configuration/'.$quiz->getIid();

        $denied = $this->call('PATCH', $url, $this->coach, ['title' => 'Hijacked', 'language' => '']);
        $this->assertSame(403, $denied['status'], json_encode($denied['data']));
        $action = $this->call('POST', '/api/exercise/questions/'.$quiz->getIid().'/action', $this->coach, ['action' => 'reorder', 'questionIds' => [1]]);
        $this->assertSame(403, $action['status']);
        $this->assertSame('Base exercise', $this->freshTitle($quiz));

        $allowed = $this->call('PATCH', $url, $this->teacher, ['title' => 'Renamed by the teacher', 'language' => '']);
        $this->assertSame(200, $allowed['status'], json_encode($allowed['data']));
    }

    public function testTheCoachCanChangeAnExerciseOfTheirSession(): void
    {
        $this->createContext('own');
        $quiz = $this->quiz('Session exercise', true);

        $allowed = $this->call('PATCH', '/api/exercise/configuration/'.$quiz->getIid(), $this->coach, ['title' => 'Renamed by the coach', 'language' => '']);

        $this->assertSame(200, $allowed['status'], json_encode($allowed['data']));
        $this->assertSame('Renamed by the coach', $this->freshTitle($quiz));
    }

    public function testASessionLearningPathDoesNotRewriteABaseDocumentNorHideABaseExerciseEverywhere(): void
    {
        $this->createContext('lp');
        $quiz = $this->quiz('Base exercise', false);
        $document = $this->document('Base page');
        $lp = $this->learningPath();

        $added = $this->call('POST', '/api/learning_paths/'.$lp->getIid().'/builder/resources', $this->coach, ['resourceType' => 'quiz', 'resourceId' => (int) $quiz->getIid()]);
        $this->assertSame(201, $added['status'], json_encode($added['data']));

        $em = $this->getEntityManager();
        $em->clear();
        $node = $em->find(CQuiz::class, $quiz->getIid())->getResourceNode();
        $visibilities = [];
        foreach ($node->getResourceLinks() as $link) {
            $visibilities[$link->getSession()?->getId() ?? 0] = $link->getVisibility();
        }
        $this->assertSame(ResourceLink::VISIBILITY_PUBLISHED, $visibilities[0], 'The base course link is not the session\'s.');
        $this->assertSame(ResourceLink::VISIBILITY_DRAFT, $visibilities[$this->session->getId()] ?? null);

        $added = $this->call('POST', '/api/learning_paths/'.$lp->getIid().'/builder/resources', $this->coach, ['resourceType' => 'document', 'resourceId' => (int) $document->getIid()]);
        $this->assertSame(201, $added['status'], json_encode($added['data']));
        $item = $em->getRepository(CLpItem::class)->findOneBy(['lp' => $lp->getIid(), 'itemType' => 'document']);

        $payload = ['lpId' => (int) $lp->getIid(), 'title' => 'Rewritten', 'content' => '<p>Rewritten</p>'];
        $denied = $this->call('PATCH', '/api/learning_path_builder_items/'.$item->getIid(), $this->coach, $payload);

        $this->assertSame(403, $denied['status'], json_encode($denied['data']));
        $em->clear();
        $this->assertSame('Base page', $em->find(CDocument::class, $document->getIid())->getTitle());
    }

    private function createContext(string $prefix): void
    {
        self::getContainer()->get(SettingsManager::class)
            ->updateSetting('session.allow_coach_to_edit_course_session', 'true')
        ;
        $this->course = $this->createCourse('Coach scope '.$prefix);
        $this->teacher = $this->createUser('coach_scope_teacher_'.$prefix);
        $this->coach = $this->createUser('coach_scope_coach_'.$prefix);
        // In a course open to the platform, everybody is only given the student role
        $this->course->setVisibility(Course::REGISTERED);
        $this->course->addUserAsTeacher($this->teacher);
        $this->getEntityManager()->flush();

        $this->session = $this->createSession('Coach scope session '.$prefix);
        // A new session is read-only for its coaches until it has access dates
        $this->session
            ->setAccessStartDate(new DateTime('-1 day'))
            ->setAccessEndDate(new DateTime('+1 day'))
            ->setCoachAccessStartDate(new DateTime('-1 day'))
            ->setCoachAccessEndDate(new DateTime('+1 day'))
        ;
        $this->session->addCourse($this->course);
        $this->session->addUserInCourse(Session::COURSE_COACH, $this->coach, $this->course);
        self::getContainer()->get(SessionRepository::class)->update($this->session);
    }

    private function quiz(string $title, bool $inSession): CQuiz
    {
        $quiz = (new CQuiz())
            ->setTitle($title)
            ->setCreator($this->getAdmin())
            ->setParent($this->course)
            ->addCourseLink($this->course, $inSession ? $this->session : null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        self::getContainer()->get(CQuizRepository::class)->create($quiz);

        return $quiz;
    }

    private function document(string $title): CDocument
    {
        $file = tempnam(sys_get_temp_dir(), 'coach-');
        file_put_contents($file, '<html><body><p>'.$title.'</p></body></html>');
        $document = (new CDocument())
            ->setTitle($title)
            ->setFiletype('file')
            ->setParent($this->course)
            ->setCreator($this->teacher)
            ->addCourseLink($this->course, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $repository = self::getContainer()->get(CDocumentRepository::class);
        $repository->create($document);
        $repository->addFile($document, new UploadedFile($file, $title.'.html', 'text/html', null, true));
        $this->getEntityManager()->flush();

        return $document;
    }

    private function learningPath(): CLp
    {
        $lp = (new CLp())
            ->setTitle('Session path')
            ->setParent($this->course)
            ->setCreator($this->coach)
            ->setLpType(CLp::LP_TYPE)
            ->addCourseLink($this->course, $this->session, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        self::getContainer()->get(CLpRepository::class)->createLp($lp);
        self::getContainer()->get(CLpItemRepository::class)->getRootItem((int) $lp->getIid());

        return $lp;
    }

    private function freshTitle(CQuiz $quiz): string
    {
        $em = $this->getEntityManager();
        $em->clear();

        return $em->find(CQuiz::class, $quiz->getIid())->getTitle();
    }

    /**
     * @param array<string, mixed> $json
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    private function call(string $method, string $url, User $as, array $json): array
    {
        $options = ['json' => $json];
        if ('PATCH' === $method) {
            $options['headers'] = ['Content-Type' => 'application/merge-patch+json'];
        }
        // The teacher works in the base course, the coach in their session
        $sessionId = $as->getId() === $this->coach->getId() ? $this->session->getId() : 0;
        $url .= '?cid='.$this->course->getId().'&sid='.$sessionId.'&gid=0';
        $response = $this->createClientWithCredentials($this->getUserTokenFromUser($as))->request($method, $url, $options);

        return ['status' => $response->getStatusCode(), 'data' => json_decode($response->getContent(false), true) ?? []];
    }
}
