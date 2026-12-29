<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\AbstractResource;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\GradebookEvaluation;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Enums\GradebookCalculationMode;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CourseBundle\Entity\CAnnouncement;
use Chamilo\CourseBundle\Entity\CAnnouncementAttachment;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CAssignmentRelDocument;
use Chamilo\CourseBundle\Entity\CAssignmentSettings;
use Chamilo\CourseBundle\Entity\CCalendarEvent;
use Chamilo\CourseBundle\Entity\CCalendarEventAttachment;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumCategory;
use Chamilo\CourseBundle\Entity\CForumThread;
use Chamilo\CourseBundle\Entity\CGlossary;
use Chamilo\CourseBundle\Entity\CGlossaryCategory;
use Chamilo\CourseBundle\Entity\CLink;
use Chamilo\CourseBundle\Entity\CLinkCategory;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpCategory;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizQuestionCategory;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Entity\CSurvey;
use Chamilo\CourseBundle\Entity\CSurveyQuestion;
use Chamilo\CourseBundle\Entity\CSurveyQuestionOption;
use Chamilo\CourseBundle\Entity\CTool;
use Chamilo\CourseBundle\Entity\CToolIntro;
use Chamilo\CourseBundle\Repository\CAnnouncementAttachmentRepository;
use Chamilo\CourseBundle\Repository\CCalendarEventAttachmentRepository;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;

use const JSON_THROW_ON_ERROR;

/**
 * What a teacher does with a whole course: copy it, export it, bring a backup back, empty it and delete it.
 */
class CourseMaintenanceRoundTripTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const string TITLE = 'round-trip-notes.txt';

    private KernelBrowser $client;
    private User $teacher;
    private Course $source;
    private Course $target;
    private string $previousTimezone;

    protected function setUp(): void
    {
        // Not UTC, the time zone of the database: a date read back in the time zone of the server would move.
        $this->previousTimezone = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');

        $this->client = static::createClient();
        $this->client->disableReboot();
        Container::setContainer(self::getContainer());
        $courses = self::getContainer()->get(CourseRepository::class);

        $this->teacher = $this->createUser('cm_trip_teacher');
        $this->source = $this->createCourse('CM trip source');
        $this->source->addUserAsTeacher($this->teacher);
        $courses->update($this->source);
        $this->target = $this->createCourse('CM trip target');
        $this->target->addUserAsTeacher($this->teacher);
        $courses->update($this->target);

        $documents = self::getContainer()->get(CDocumentRepository::class);
        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle(self::TITLE)
            ->setTemplate(false)
            ->setReadonly(false)
            ->setParent($this->source)
            ->setCreator($this->teacher)
            ->addCourseLink($this->source, null, null, ResourceLink::VISIBILITY_PUBLISHED)
        ;
        $documents->create($document);
        $documents->addFileFromString($document, self::TITLE, 'text/plain', 'take these along', true);

        $this->client->loginUser($this->teacher);
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousTimezone);
        parent::tearDown();
    }

    public function testOnlyATeacherOfTheCourseReachesItsMaintenance(): void
    {
        $this->client->loginUser($this->createUser('cm_trip_stranger'));

        foreach (['/import/options', '/copy/options', '/recycle/resources', '/moodle/export/options', '/cc13/export/options'] as $path) {
            $this->send('GET', $this->source, $path);
            $this->assertResponseStatusCodeSame(403, $path);
        }
        $this->send('POST', $this->source, '/delete', ['confirm' => $this->source->getCode()]);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testTheFormsOfferTheirChoices(): void
    {
        $this->assertSame(['local', 'server'], $this->json('GET', $this->source, '/import/options')['sources']);
        $this->assertSame('select_items', $this->json('GET', $this->source, '/recycle/options')['defaults']['recycleOption']);
        $this->assertContains('documents', $this->json('GET', $this->source, '/moodle/export/options')['defaults']['tools']);
        $this->assertContains('document', $this->json('GET', $this->source, '/cc13/export/options')['supportedTypes']);
        $this->assertSame([$this->target->getCode()], array_column($this->json('GET', $this->source, '/copy/options')['courses'], 'code'), 'Not the course itself.');
    }

    public function testADocumentIsCopiedThenRecycled(): void
    {
        $this->assertSame([], $this->titlesIn($this->target));
        $code = $this->source->getCode();

        $this->assertStringContainsString(self::TITLE, json_encode($this->json('GET', $this->target, '/copy/resources?sourceCourseId='.$code), JSON_THROW_ON_ERROR));
        $this->send('POST', $this->target, '/copy/execute', []);
        $this->assertResponseStatusCodeSame(400);
        $this->assertTrue($this->json('POST', $this->target, '/copy/execute', ['sourceCourseId' => $code, 'copyOption' => 'full_copy'])['ok']);
        $this->assertSame([self::TITLE], $this->titlesIn($this->target));

        $this->assertStringContainsString(self::TITLE, json_encode($this->json('GET', $this->target, '/recycle/resources'), JSON_THROW_ON_ERROR));
        $this->send('POST', $this->target, '/recycle/execute', ['recycleOption' => 'select_items']);
        $this->assertResponseStatusCodeSame(400);
        $this->send('POST', $this->target, '/recycle/execute', ['recycleOption' => 'full_recycle', 'confirm' => 'wrong']);
        $this->assertResponseStatusCodeSame(400);
        $this->assertSame([self::TITLE], $this->titlesIn($this->target));

        $this->assertTrue($this->json('POST', $this->target, '/recycle/execute', ['recycleOption' => 'full_recycle', 'confirm' => $this->target->getCode()])['ok']);
        $this->assertSame([], $this->titlesIn($this->target));
        $this->assertSame([self::TITLE], $this->titlesIn($this->source), 'The source keeps its own.');
    }

    /**
     * @param list<string>|null $types   what the teacher marks, null to delete everything
     * @param list<string>      $deleted
     */
    #[DataProvider('recyclings')]
    public function testOnlyWhatTheTeacherMarksIsRecycled(?array $types, array $deleted): void
    {
        $em = $this->getEntityManager();
        $session = $this->createSession('Spring');
        $session->addCourse($this->source);
        $em->flush();
        $inTheSession = function (AbstractResource $resource, ?AbstractResource $parent = null) use ($em, $session): void {
            $resource->setParent($parent ?? $this->source)->setCreator($this->teacher)->addCourseLink($this->source, $session);
            $em->persist($resource);
        };

        $photos = $this->addDocument('photos', null, ResourceLink::VISIBILITY_PUBLISHED);
        $this->addDocument('photo.png', 'a photo', ResourceLink::VISIBILITY_PUBLISHED, $photos);
        $plans = $this->addDocument('plans', null, ResourceLink::VISIBILITY_PUBLISHED);
        $this->addDocument('plan.txt', 'a plan', ResourceLink::VISIBILITY_PUBLISHED, $plans);
        $inTheSession((new CDocument())->setFiletype('file')->setTitle('session plan.txt'), $plans);
        $template = $this->addDocument('certificate.html', '<p>Well done</p>', ResourceLink::VISIBILITY_PUBLISHED, null, 'certificate');
        $em->persist((new GradebookCategory())->setTitle('Scores')->setCourse($this->source)->setUser($this->teacher)->setWeight(100)->setVisible(true)->setDocument($template));

        $links = $this->inTheSource((new CLinkCategory())->setTitle('Links'));
        $this->inTheSource((new CLink())->setTitle('Site')->setUrl('https://example.org')->setCategory($links));
        $inTheSession((new CLink())->setTitle('Session site')->setUrl('https://example.org')->setCategory($links));
        $forums = $this->inTheSource((new CForumCategory())->setTitle('Forums')->setCatComment(''));
        $lessons = $this->inTheSource((new CLpCategory())->setTitle('Lessons'));
        $lesson = $this->inTheSource((new CLp())->setLpType(CLp::LP_TYPE)->setTitle('Lesson')->setCategory($lessons));
        $inTheSession((new CLp())->setLpType(CLp::LP_TYPE)->setTitle('Session lesson')->setCategory($lessons));
        $this->inTheSource((new CForum())->setTitle('Debate')->setForumComment('')->setForumCategory($forums)->setLp($lesson));
        $inTheSession((new CForum())->setTitle('Session debate')->setForumComment('')->setForumCategory($forums));
        $terms = $this->inTheSource((new CGlossaryCategory())->setTitle('Terms'));
        $inTheSession((new CGlossary())->setTitle('Session term')->setDescription('')->setCategory($terms));

        $trip = $this->inTheSource((new CCalendarEvent())->setTitle('Trip')->setContent('')->setStartDate(new DateTime())->setEndDate(new DateTime()));
        $this->inTheSource((new CCalendarEvent())->setTitle('Next trip')->setContent('')->setStartDate(new DateTime())->setEndDate(new DateTime())->setParentEvent($trip));
        $tool = $em->getRepository(CTool::class)->findOneBy(['course' => $this->source, 'title' => 'course_homepage']);
        $this->inTheSource((new CToolIntro())->setCourseTool($tool)->setIntroText('Welcome'));

        $kinds = $this->inTheSource((new CQuizQuestionCategory())->setTitle('Kind'));
        $unused = $this->inTheSource((new CQuizQuestionCategory())->setTitle('Other kind'));
        $exam = $this->inTheSource((new CQuiz())->setTitle('Exam'));
        $sessionExam = (new CQuiz())->setTitle('Session exam');
        $inTheSession($sessionExam);
        foreach (['Question' => [$exam, $unused], 'Shared question' => [$sessionExam, $kinds], 'Loose question' => [null, $unused]] as $title => [$quiz, $kind]) {
            $question = $this->inTheSource((new CQuizQuestion())->setQuestion($title)->setType(UNIQUE_ANSWER)->setPonderation(1)->setPosition(1)->setLevel(1)->setMandatory(0));
            $question->updateCategory($kind);
            if (null !== $quiz) {
                $em->persist((new CQuizRelQuestion())->setQuiz($quiz)->setQuestion($question)->setQuestionOrder(1));
            }
        }
        $em->flush();

        $before = $this->contentOf($this->source);
        $tree = $this->json('GET', $this->source, '/recycle/resources')['tree'];
        $this->assertNotContains('gradebook', array_column($tree, 'type'), 'The marks of the learners are not recycled.');
        $documents = array_column($tree, null, 'type')['document']['children'];
        $this->assertSame('document', array_column($documents, 'type', 'label')['photos/'] ?? null, 'The page sends back a marked folder.');
        $payload = null === $types
            ? ['recycleOption' => 'full_recycle', 'confirm' => $this->source->getCode()]
            : ['recycleOption' => 'select_items', 'resources' => $this->markAll($tree, $types)];
        [$teacher, $source] = [$this->teacher->getId(), $this->source->getId()];
        // A teacher sends this in a request of its own, where nothing is loaded yet.
        $em->clear();
        $this->source = $em->find(Course::class, $source);
        $this->client->loginUser($em->find(User::class, $teacher));

        $this->assertTrue($this->json('POST', $this->source, '/recycle/execute', $payload)['ok']);

        $this->assertEqualsCanonicalizing($deleted, array_values(array_diff($before, $this->contentOf($this->source))));
    }

    /**
     * @return iterable<string, array{0: list<string>|null, 1: list<string>}>
     */
    public static function recyclings(): iterable
    {
        yield 'a link and its category' => [['link'], ['Links', 'Site']];

        yield 'a forum, not its learning path' => [['forum'], ['Forums', 'Debate']];

        yield 'a learning path, not its forum' => [['learnpath'], ['Lesson']];

        yield 'a category of learning paths' => [['learnpath_category'], ['Lessons']];

        yield 'an event and not the next ones' => [['calendar_event: Trip'], ['Trip']];

        yield 'the introduction' => [['tool_intro'], ['Welcome']];

        yield 'a test, its questions stay in the bank' => [['quiz'], ['Exam']];

        yield 'a folder without its files' => [['document: photos'], []];

        yield 'the template of the certificate' => [['document: certificate'], ['certificate.html', 'template of Scores']];

        yield 'the documents, not those of the session' => [['document'], ['photos', 'photo.png', 'plan.txt', self::TITLE, 'certificate.html', 'template of Scores']];

        yield 'everything' => [null, [
            'photos', 'photo.png', 'plan.txt', self::TITLE, 'certificate.html', 'template of Scores', 'Links', 'Site', 'Forums', 'Debate', 'Lessons', 'Lesson',
            'Terms', 'Trip', 'Next trip', 'Welcome', 'Exam', 'Question', 'Loose question', 'Other kind',
        ]];
    }

    /**
     * The students of the copy cannot open the files of the source course.
     */
    public function testTheTextsOfACopyUseTheCopiedDocuments(): void
    {
        $em = $this->getEntityManager();
        $documents = self::getContainer()->get(CDocumentRepository::class);
        $folder = $this->addDocument('My photos & más', null, ResourceLink::VISIBILITY_PUBLISHED);
        $url = $documents->getResourceFileUrl($this->addDocument('my photo.png', 'png', ResourceLink::VISIBILITY_PUBLISHED, $folder));
        $text = '<p>Look</p><img src="'.$url.'" alt="p" /><a href="https://example.org/document/a.png">out</a>';

        $category = (new CForumCategory())->setTitle('Cat')->setParent($this->source)->addCourseLink($this->source);
        $em->persist($category);
        $em->persist((new CForum())->setTitle('Forum')->setForumComment($text)->setForumCategory($category)->setParent($category)->addCourseLink($this->source));
        $em->persist((new CAnnouncement())->setTitle('News')->setContent($text)->setParent($this->source)->addCourseLink($this->source));
        $em->persist((new CLp())->setLpType(CLp::LP_TYPE)->setTitle('Path')->setDescription($text)->setParent($this->source)->addCourseLink($this->source));
        $em->flush();

        $this->send('POST', $this->target, '/copy/execute', ['sourceCourseId' => $this->source->getCode(), 'copyOption' => 'full_copy']);
        $this->assertResponseIsSuccessful();

        $db = $em->getConnection();
        $copy = $db->fetchOne("SELECT d.iid FROM c_document d INNER JOIN resource_link l ON l.resource_node_id = d.resource_node_id WHERE l.c_id = ? AND d.title = 'my photo.png'", [$this->target->getId()]);
        $newUrl = $documents->getResourceFileUrl($documents->find((int) $copy));
        $this->assertNotSame($url, $newUrl);
        foreach (['c_forum_forum' => 'forum_comment', 'c_announcement' => 'content', 'c_lp' => 'description'] as $table => $column) {
            $this->assertSame(
                [str_replace($url, $newUrl, $text)],
                $db->fetchFirstColumn("SELECT t.$column FROM $table t INNER JOIN resource_link l ON l.resource_node_id = t.resource_node_id WHERE l.c_id = ?", [$this->target->getId()]),
                $table,
            );
            $this->assertSame(
                [$text],
                $db->fetchFirstColumn("SELECT t.$column FROM $table t INNER JOIN resource_link l ON l.resource_node_id = t.resource_node_id WHERE l.c_id = ?", [$this->source->getId()]),
                'The source course does not change.',
            );
        }
    }

    #[DataProvider('waysToMoveACourse')]
    public function testTheSettingsOfACourseGoWithIt(bool $isBackup): void
    {
        $em = $this->getEntityManager();
        $template = $this->addDocument('My certificate', '<html><body>((user_firstname))</body></html>', ResourceLink::VISIBILITY_PUBLISHED, null, 'certificate');
        $this->addDocument('clip.mp4', 'a video', ResourceLink::VISIBILITY_PUBLISHED, null, 'video');

        $gradebook = (new GradebookCategory())->setTitle('Course')->setCourse($this->source)->setUser($this->teacher)->setWeight(100)->setVisible(true)
            ->setGenerateCertificates(true)->setCertifMinScore(70)->setCertificateValidityPeriod(12)->setIsRequirement(true)
            ->setCalculationMode(GradebookCalculationMode::POINTS_SUM)->setDocument($template)
        ;
        $em->persist($gradebook);
        $em->persist((new GradebookEvaluation())->setTitle('Oral')->setCourse($this->source)->setCategory($gradebook)->setWeight(30)->setMax(20)->setVisible(1)->setType('evaluation')->setLocked(0)->setMinScore(5));

        $first = (new CLp())->setLpType(CLp::LP_TYPE)->setTitle('First')->setMaxAttempts(4)->setSubscribeUsers(1)->setAccumulateWorkTime(60)->setHideTocFrame(true)
            ->setAutoForwardVideo(true)->setDuration(25)->setPublishedOn(new DateTime('2027-03-04 10:20:00'))->setExpiredOn(new DateTime('2027-04-05 11:30:00'))
            ->setParent($this->source)->addCourseLink($this->source)
        ;
        $lps = self::getContainer()->get(CLpRepository::class);
        $lps->createLp($first);
        $second = (new CLp())->setLpType(CLp::LP_TYPE)->setTitle('Second')->setPrerequisite((int) $first->getIid())->setParent($this->source)->addCourseLink($this->source);
        $lps->createLp($second);
        $first->setNextLpId((int) $second->getIid());
        $chapter = (new CLpItem())->setLp($first)->setTitle('Chapter')->setItemType('dir')->setDisplayOrder(1)->setDuration(8)->setExportAllowed(true)->setParent($em->getRepository(CLpItem::class)->findOneBy(['lp' => $first, 'path' => 'root']));
        $em->persist($chapter);
        $first->getItems()->add($chapter);

        $survey = (new CSurvey())->setCode('S1')->setTitle('Survey')->setLang('en')->setParent($this->source)->addCourseLink($this->source);
        $em->persist($survey);
        $parent = $parentOption = null;
        foreach (['Do you work?', 'Where?'] as $index => $text) {
            $question = (new CSurveyQuestion())->setSurvey($survey)->setSurveyQuestion($text)->setSurveyQuestionComment('')->setType('yesno')->setDisplay('vertical')->setSort($index + 1)->setSharedQuestionId(0)->setMaxValue(0)
                ->setParent($parent)->setParentOption($parentOption)
            ;
            $em->persist($question);
            $survey->getQuestions()->add($question);
            foreach (['No', 'Yes'] as $sort => $answer) {
                $option = (new CSurveyQuestionOption())->setSurvey($survey)->setQuestion($question)->setOptionText($answer)->setSort($sort + 1)->setValue($sort);
                $em->persist($option);
                $question->getOptions()->add($option);
                $parentOption = $option;
            }
            $parent = $question;
        }
        $em->flush();

        $this->moveTheCourse($isBackup);

        $this->assertSame($this->settingsOf($this->source, !$isBackup), $this->settingsOf($this->target, !$isBackup));
    }

    #[DataProvider('waysToMoveACourse')]
    public function testForumsAssignmentsLinksAndEventsAreTheSame(bool $isBackup): void
    {
        $em = $this->getEntityManager();
        $guide = $this->addDocument('guide.txt', 'a guide', ResourceLink::VISIBILITY_PUBLISHED);
        $start = new DateTime('2027-03-04 10:20:00');
        $end = new DateTime('2027-04-05 11:30:00');

        $category = $this->inTheSource((new CForumCategory())->setTitle('Debates')->setCatComment('<p>About</p>'));
        $forum = $this->inTheSource((new CForum())->setTitle('Closed')->setForumComment('<p>Rules</p>')->setForumCategory($category)->setAllowAnonymous(1)->setAllowEdit(1)
            ->setApprovalDirectPost('1')->setAllowAttachments(0)->setAllowNewThreads(0)->setDefaultView('nested')->setModerated(true)->setLocked(1)->setStartTime($start)->setEndTime($end), $category);
        $this->inTheSource((new CForum())->setTitle('Open')->setForumComment('')->setForumCategory($category)->setAllowAnonymous(0)->setAllowEdit(0)
            ->setApprovalDirectPost('0')->setAllowAttachments(1)->setAllowNewThreads(1)->setDefaultView('flat')->setModerated(false), $category);
        $this->inTheSource((new CForumThread())->setTitle('Topic')->setForum($forum)->setUser($this->teacher)->setThreadSticky(true)->setLocked(1)->setThreadTitleQualify('Grade')
            ->setThreadQualifyMax(20)->setThreadWeight(5)->setThreadPeerQualify(true)->setThreadCloseDate($end)->setThreadDate($start), $forum);

        $links = $this->inTheSource((new CLinkCategory())->setTitle('Useful')->setDescription('More'));
        $this->inTheSource((new CLink())->setTitle('Site')->setUrl('https://example.com/a')->setDescription('<p>Read it</p>')->setTarget('_blank')->setCategory($links));

        $work = $this->inTheSource((new CAssignment())->setTitle('Essay')->setDescription('<p>Write</p>')->setFiletype('folder')->setUser($this->teacher)->setQualification(20)->setWeight(10)
            ->setAllowTextAssignment(2)->setDefaultVisibility(true)->setStudentDeleteOwnPublication(true)->setExtensions('pdf')->setDuration(8));
        $settings = (new CAssignmentSettings())->setPublication($work)->setEnableQualification(true)->setAllowMultipleFiles(true)->setMaxSubmissions(5)->setExpiresOn($start)->setEndsOn($end);
        $em->persist($settings);
        $work->setAssignment($settings);
        $em->persist((new CAssignmentRelDocument())->setPublication($work)->setDocument($guide));

        $event = $this->inTheSource((new CCalendarEvent())->setTitle('Trip')->setContent('<p>Bus</p>')->setStartDate($start)->setEndDate($end)->setAllDay(true)->setColor('#ff0000'));
        $map = $this->inTheSource((new CCalendarEventAttachment())->setFilename('map.txt')->setComment('Where')->setEvent($event), $event);
        self::getContainer()->get(CCalendarEventAttachmentRepository::class)->addFileFromString($map, 'map.txt', 'text/plain', 'a map');
        $event->addAttachment($map);
        $announcement = $this->inTheSource((new CAnnouncement())->setTitle('News')->setContent('<p>Hello</p>')->setEndDate($end));
        $list = $this->inTheSource((new CAnnouncementAttachment())->setFilename('list.txt')->setPath('list')->setSize(6)->setComment('')->setAnnouncement($announcement), $announcement);
        self::getContainer()->get(CAnnouncementAttachmentRepository::class)->addFileFromString($list, 'list.txt', 'text/plain', 'a list');
        $announcement->addAttachment($list);

        $lp = (new CLp())->setLpType(CLp::LP_TYPE)->setTitle('Lesson')->setParent($this->source)->addCourseLink($this->source);
        self::getContainer()->get(CLpRepository::class)->createLp($lp);
        $item = (new CLpItem())->setLp($lp)->setTitle('Discuss')->setItemType('forum')->setPath((string) $forum->getIid())->setDisplayOrder(1)->setParent($em->getRepository(CLpItem::class)->findOneBy(['lp' => $lp, 'path' => 'root']));
        $em->persist($item);
        $lp->getItems()->add($item);
        $em->flush();

        $expected = $this->activitiesOf($this->source);
        $this->assertSame(['Closed'], array_column($expected['items'], 'forum'));

        $this->moveTheCourse($isBackup);

        $this->assertSame($expected, $this->activitiesOf($this->target));
        $attachments = $this->getEntityManager()->getRepository(CCalendarEventAttachment::class)->findBy(['filename' => 'map.txt'], ['iid' => 'DESC']);
        $this->assertSame('a map', self::getContainer()->get(CCalendarEventAttachmentRepository::class)->getResourceFileContent($attachments[0]));
    }

    #[DataProvider('waysToMoveACourse')]
    public function testPagesCertificatesAndTestsWithTheSameTitleAreAllThere(bool $isBackup): void
    {
        foreach ([['1. A page of the AI', 'a.html', 'html'], ['A page', 'b.html', 'file'], ['Certificate', 'c.html', 'certificate']] as [$title, $file, $type]) {
            $page = $this->addDocument($title, null, ResourceLink::VISIBILITY_PUBLISHED)->setFiletype($type);
            self::getContainer()->get(CDocumentRepository::class)->addFileFromString($page, $file, 'text/html', '<html><body><p>'.$title.'</p></body></html>', true);
        }
        foreach ([1, 3] as $attempts) {
            $quiz = $this->inTheSource((new CQuiz())->setTitle('Exam')->setMaxAttempt($attempts));
            $question = (new CQuizQuestion())->setQuestion('Question '.$attempts)->setType(UNIQUE_ANSWER)->setPonderation(1)->setPosition(1)->setLevel(1)->setMandatory(0);
            $this->inTheSource($question);
            $this->getEntityManager()->persist((new CQuizRelQuestion())->setQuiz($quiz)->setQuestion($question)->setQuestionOrder(1));
        }
        $this->getEntityManager()->flush();
        $expected = $this->pagesAndTestsOf($this->source);
        $this->assertCount(4, $expected['documents']);
        $this->assertCount(2, $expected['tests']);

        $this->moveTheCourse($isBackup);

        $this->assertSame($expected, $this->pagesAndTestsOf($this->target));
    }

    /**
     * @return iterable<string, array{0: bool}>
     */
    public static function waysToMoveACourse(): iterable
    {
        yield 'copy' => [false];

        yield 'backup' => [true];
    }

    /**
     * @param string|null $kept what the learner has in the other course
     */
    #[DataProvider('marksOfTheDestination')]
    public function testTheMarksOfTheOtherCourseAreNotLost(bool $isBackup, ?string $kept): void
    {
        $em = $this->getEntityManager();
        foreach (['Source' => $this->source, 'Target' => $this->target] as $title => $course) {
            $category = (new GradebookCategory())->setTitle($title)->setCourse($course)->setUser($this->teacher)->setWeight(100)->setVisible(true);
            $evaluation = (new GradebookEvaluation())->setTitle($title.' exam')->setCourse($course)->setCategory($category)->setCreatedAt(new DateTime())->setWeight(100)->setMax(20)->setVisible(1)->setType('evaluation')->setLocked(0);
            $em->persist($category);
            $em->persist($evaluation);
            $em->flush();
            $em->refresh($category);
        }
        $learner = $this->createUser('cm_marks_learner')->getId();
        $connection = $em->getConnection();
        if ('mark' === $kept) {
            $connection->insert('gradebook_result', ['evaluation_id' => $evaluation->getId(), 'user_id' => $learner, 'score' => 17, 'created_at' => '2026-05-05 10:00:00']);
        }
        if ('certificate' === $kept) {
            $connection->insert('gradebook_certificate', ['cat_id' => $category->getId(), 'user_id' => $learner, 'score_certificate' => 90, 'created_at' => '2026-05-05 10:00:00']);
        }

        $answer = $this->moveTheCourse($isBackup);

        $this->assertSame(null !== $kept, $answer['gradebookKept']);
        $this->assertSame(
            [null !== $kept ? 'Target exam' : 'Source exam'],
            $connection->fetchFirstColumn('SELECT title FROM gradebook_evaluation WHERE c_id = ?', [$this->target->getId()])
        );
        $this->assertSame('mark' === $kept ? 1 : 0, (int) $connection->fetchOne('SELECT COUNT(*) FROM gradebook_result WHERE user_id = ?', [$learner]));
        $this->assertSame('certificate' === $kept ? 1 : 0, (int) $connection->fetchOne('SELECT COUNT(*) FROM gradebook_certificate WHERE user_id = ?', [$learner]));
        $this->assertContains(self::TITLE, $this->contentOf($this->target), 'The rest of the course is copied.');
    }

    /**
     * @return iterable<string, array{0: bool, 1: string|null}>
     */
    public static function marksOfTheDestination(): iterable
    {
        foreach (self::waysToMoveACourse() as $way => [$isBackup]) {
            yield $way.' over a mark' => [$isBackup, 'mark'];

            yield $way.' over a certificate' => [$isBackup, 'certificate'];

            yield $way.' over assessments without marks' => [$isBackup, null];
        }
    }

    /**
     * @param list<string>                $types    what the teacher marks in the page
     * @param array<string, list<string>> $expected what has to be in the other course, and nothing else
     */
    #[DataProvider('selections')]
    public function testOnlyTheSelectedResourcesAndWhatTheyNeedAreMoved(string $way, array $types, array $expected): void
    {
        $em = $this->getEntityManager();
        $photo = $this->addDocument('photo.png', 'a photo', ResourceLink::VISIBILITY_PUBLISHED);
        $this->addDocument('other.txt', 'another', ResourceLink::VISIBILITY_PUBLISHED);
        $guide = $this->addDocument('guide.txt', 'a guide', ResourceLink::VISIBILITY_PUBLISHED);
        $image = '<p><img src="'.self::getContainer()->get(ResourceNodeRepository::class)->getResourceFileUrl($photo->getResourceNode()).'" /></p>';
        $page = $this->addDocument('Page', null, ResourceLink::VISIBILITY_PUBLISHED)->setFiletype('file');
        self::getContainer()->get(CDocumentRepository::class)->addFileFromString($page, 'page.html', 'text/html', '<html><body>'.$image.'</body></html>', true);
        $plain = $this->addDocument('Guide of the course', null, ResourceLink::VISIBILITY_PUBLISHED)->setFiletype('file');
        self::getContainer()->get(CDocumentRepository::class)->addFileFromString($plain, 'Guide of the course', 'text/html', '<h1>Guide</h1>'.$image, true);

        $quiz = $this->inTheSource((new CQuiz())->setTitle('Exam')->setDescription($image));
        $question = $this->inTheSource((new CQuizQuestion())->setQuestion('Question')->setType(UNIQUE_ANSWER)->setPonderation(1)->setPosition(1)->setLevel(1)->setMandatory(0));
        $em->persist((new CQuizRelQuestion())->setQuiz($quiz)->setQuestion($question)->setQuestionOrder(1));
        $this->inTheSource((new CQuiz())->setTitle('Another exam'));
        $work = $this->inTheSource((new CAssignment())->setTitle('Essay')->setDescription('')->setFiletype('folder')->setUser($this->teacher));
        $settings = (new CAssignmentSettings())->setPublication($work);
        $em->persist($settings);
        $work->setAssignment($settings);
        $em->persist((new CAssignmentRelDocument())->setPublication($work)->setDocument($guide));
        $forum = $this->inTheSource((new CForum())->setTitle('Debate')->setForumComment(''));
        $this->inTheSource((new CForumThread())->setTitle('Topic')->setForum($forum)->setUser($this->teacher)->setThreadDate(new DateTime()), $forum);
        $this->inTheSource((new CAnnouncement())->setTitle('News')->setContent($image));
        $this->inTheSource((new CCalendarEvent())->setTitle('Trip')->setContent('')->setStartDate(new DateTime())->setEndDate(new DateTime()));
        $this->inTheSource((new CGlossary())->setTitle('Term')->setDescription('Meaning'));
        $em->persist((new GradebookCategory())->setTitle('Scores')->setCourse($this->source)->setUser($this->teacher)->setWeight(100)->setVisible(true));

        $lp = (new CLp())->setLpType(CLp::LP_TYPE)->setTitle('Lesson')->setParent($this->source)->addCourseLink($this->source);
        self::getContainer()->get(CLpRepository::class)->createLp($lp);
        $root = $em->getRepository(CLpItem::class)->findOneBy(['lp' => $lp, 'path' => 'root']);
        foreach (['quiz' => $quiz, 'student_publication' => $work] as $type => $resource) {
            $item = (new CLpItem())->setLp($lp)->setTitle($type)->setItemType($type)->setPath((string) $resource->getIid())->setDisplayOrder(1)->setParent($root);
            $em->persist($item);
            $lp->getItems()->add($item);
        }
        $em->flush();

        $this->moveTheSelection($way, $types);

        $this->assertSame($expected, $this->titlesOf($this->target));
    }

    /**
     * @return iterable<string, array{0: string, 1: list<string>, 2: array<string, list<string>>}>
     */
    public static function selections(): iterable
    {
        $selections = [
            'a term' => [['glossary'], ['c_glossary' => ['Term']]],
            'an announcement' => [['announcement'], ['c_document' => ['photo.png'], 'c_announcement' => ['News']]],
            'events' => [['calendar_event', 'events'], ['c_calendar_event' => ['Trip']]],
            'forums and gradebook' => [['forum', 'gradebook'], ['c_forum_forum' => ['Debate'], 'c_forum_thread' => ['Topic'], 'gradebook_category' => ['Scores']]],
            'assignments' => [['work'], ['c_document' => ['guide.txt'], 'c_assignment' => ['Essay']]],
            'documents' => [['document'], ['c_document' => ['Guide of the course', 'Page', 'guide.txt', 'other.txt', 'photo.png', 'round-trip-notes.txt']]],
            'a page whose file has no extension' => [['document: Guide of the course'], ['c_document' => ['Guide of the course', 'photo.png']]],
            'a page with an image' => [['document: Page'], ['c_document' => ['Page', 'photo.png']]],
            'a learning path' => [['learnpath'], ['c_document' => ['guide.txt', 'photo.png'], 'c_quiz' => ['Exam'], 'c_assignment' => ['Essay'], 'c_lp' => ['Lesson']]],
        ];

        foreach (['copy', 'export', 'restore'] as $way) {
            foreach ($selections as $name => [$types, $expected]) {
                yield "$way: $name" => [$way, $types, $expected];
            }
        }
    }

    #[DataProvider('answersAboutTheDates')]
    public function testTheDatesOfTheSourceAreCopiedOnlyWhenAsked(?bool $resetDates): void
    {
        $em = $this->getEntityManager();
        $start = new DateTime('2020-03-04 10:20:00', new DateTimeZone('UTC'));
        $end = new DateTime('2020-04-05 11:30:00', new DateTimeZone('UTC'));

        $this->inTheSource((new CQuiz())->setTitle('Exam')->setStartTime($start)->setEndTime($end));
        $this->inTheSource((new CSurvey())->setTitle('Opinion')->setCode('OPINION')->setLang('en')->setInviteMail('')->setReminderMail('')->setAvailFrom($start)->setAvailTill($end));
        $forum = $this->inTheSource((new CForum())->setTitle('Debate')->setForumComment('')->setStartTime($start)->setEndTime($end));
        $this->inTheSource((new CForumThread())->setTitle('Topic')->setForum($forum)->setUser($this->teacher)->setThreadCloseDate($end)->setThreadDate($start), $forum);
        $lp = (new CLp())->setLpType(CLp::LP_TYPE)->setTitle('Lesson')->setParent($this->source)->addCourseLink($this->source)->setPublishedOn($start)->setExpiredOn($end);
        self::getContainer()->get(CLpRepository::class)->createLp($lp);
        $this->inTheSource((new CCalendarEvent())->setTitle('Trip')->setContent('')->setStartDate($start)->setEndDate($end));
        $reminder = $this->inTheSource((new CCalendarEvent())->setTitle('Handing over of task Essay')->setContent('')->setStartDate($end)->setEndDate($end));
        $work = $this->inTheSource((new CAssignment())->setTitle('Essay')->setDescription('')->setFiletype('folder')->setUser($this->teacher));
        $settings = (new CAssignmentSettings())->setPublication($work)->setExpiresOn($start)->setEndsOn($end)->setEventCalendarId((int) $reminder->getIid());
        $em->persist($settings);
        $work->setAssignment($settings);
        $em->flush();
        $source = $this->datesOf($this->source);

        $answer = null === $resetDates ? [] : ['resetDates' => $resetDates];
        $this->json('POST', $this->target, '/copy/execute', ['sourceCourseId' => $this->source->getCode(), 'copyOption' => 'full_copy'] + $answer);

        $copy = $this->datesOf($this->target);
        $this->assertSame($source, $this->datesOf($this->source), 'The source course does not change.');
        if (true !== $resetDates) {
            $this->assertSame($source, $copy);

            return;
        }

        $this->assertNotNull($copy['lesson from']);
        $this->assertGreaterThan('2026', $copy['lesson from'], 'The lesson is published now.');
        unset($copy['lesson from']);
        $this->assertSame(['Trip 2020-03-04 10:20:00'], $copy['events']);
        unset($copy['events']);
        $this->assertSame([], array_filter($copy));
    }

    /**
     * @return iterable<string, array{0: bool|null}>
     */
    public static function answersAboutTheDates(): iterable
    {
        yield 'reset' => [true];

        yield 'keep' => [false];

        yield 'nothing said' => [null];
    }

    public function testAMoodleBackupGoesOutAndComesBack(): void
    {
        $tree = json_encode($this->json('GET', $this->source, '/moodle/export/resources?tools[]=documents'), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString(self::TITLE, $tree);
        $this->send('POST', $this->source, '/moodle/export/execute', ['moodleVersion' => '2']);
        $this->assertResponseStatusCodeSame(400);
        $this->send('POST', $this->source, '/moodle/export/execute', ['scope' => 'selected']);
        $this->assertResponseStatusCodeSame(400);

        $this->send('POST', $this->source, '/moodle/export/execute', ['moodleVersion' => '4', 'scope' => 'full']);
        $this->assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $backup = sys_get_temp_dir().'/cm_trip_'.bin2hex(random_bytes(4)).'.mbz';
        copy($response->getFile()->getPathname(), $backup);

        $uploaded = $this->upload($this->target, '/import/upload', $backup, 'course.mbz');
        $this->assertResponseIsSuccessful();
        $id = $uploaded['backupId'];

        $found = json_encode($this->json('GET', $this->target, '/import/'.$id.'/resources'), JSON_THROW_ON_ERROR);
        $this->assertStringContainsString('round-trip-notes', $found);
        $restored = $this->json('POST', $this->target, '/import/'.$id.'/restore', ['importOption' => 'full_backup', 'sameFileNameOption' => 2]);
        $this->assertTrue($restored['ok']);
        $this->assertSame([self::TITLE], $this->titlesIn($this->target));
    }

    /**
     * A name such as "report.pdf" was taken for the name of a host, and its document was lost without a word.
     */
    public function testAMoodleBackupBringsBackEveryDocument(): void
    {
        $folder = $this->addDocument('Unit 1', null, ResourceLink::VISIBILITY_PUBLISHED);
        $this->addDocument('report.pdf', 'root report', ResourceLink::VISIBILITY_PUBLISHED);
        $this->addDocument('my report.pdf', 'my report', ResourceLink::VISIBILITY_PUBLISHED);
        $this->addDocument('hidden.pdf', 'not yet', ResourceLink::VISIBILITY_DRAFT);
        $this->addDocument($this->source->getCode().'-guide.pdf', 'guide', ResourceLink::VISIBILITY_PUBLISHED);
        $this->addDocument('report.pdf', 'report of the unit', ResourceLink::VISIBILITY_PUBLISHED, $folder);

        $this->send('POST', $this->source, '/moodle/export/execute', ['moodleVersion' => '4', 'scope' => 'full']);
        $this->assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $backup = sys_get_temp_dir().'/cm_trip_'.bin2hex(random_bytes(4)).'.mbz';
        copy($response->getFile()->getPathname(), $backup);

        $id = $this->upload($this->target, '/import/upload', $backup, 'course.mbz')['backupId'];
        $this->json('POST', $this->target, '/import/'.$id.'/restore', ['importOption' => 'full_backup', 'sameFileNameOption' => 2]);

        $this->assertSame($this->filesOf($this->source), $this->filesOf($this->target));
    }

    public function testACommonCartridgeIsExportedAndOnlyItsCourseDownloadsIt(): void
    {
        $listed = $this->json('GET', $this->source, '/cc13/export/resources');
        $this->assertSame(1, $listed['preview']['counts']['total']);
        $this->assertSame([self::TITLE], array_column($listed['tree'][0]['items'], 'label'), 'The page lists the items of each group.');
        $picked = ['documents' => [$listed['tree'][0]['items'][0]['id'] => true]];
        $this->assertTrue($this->json('POST', $this->source, '/cc13/export/execute', ['scope' => 'selected', 'resources' => $picked])['ok']);

        $export = $this->json('POST', $this->source, '/cc13/export/execute', ['scope' => 'full']);
        $this->assertStringStartsWith($this->source->getCode().'_cc13_', $export['file']);
        $this->send('GET', $this->source, '/cc13/export/download?file='.$export['file']);
        $this->assertResponseIsSuccessful();
        $this->send('GET', $this->target, '/cc13/export/download?file='.$export['file']);
        $this->assertResponseStatusCodeSame(404);
        $this->send('GET', $this->source, '/cc13/export/download?file=../../etc/passwd');
        $this->assertResponseStatusCodeSame(400);
        $this->send('POST', $this->source, '/cc13/export/execute', ['scope' => 'selected', 'resources' => []]);
        $this->assertResponseStatusCodeSame(400);
    }

    public function testFilesThatAreNotBackupsAreRefused(): void
    {
        $text = sys_get_temp_dir().'/cm_trip_'.bin2hex(random_bytes(4)).'.txt';
        file_put_contents($text, 'not a backup');

        $this->upload($this->source, '/import/upload', $text, 'notes.txt');
        $this->assertResponseStatusCodeSame(415);
        $this->upload($this->source, '/cc13/import', $text, 'notes.txt');
        $this->assertResponseStatusCodeSame(415);
        $this->send('POST', $this->source, '/import/server', ['filename' => '']);
        $this->assertResponseStatusCodeSame(400);
        $this->send('POST', $this->source, '/import/server', ['filename' => '../../etc/passwd']);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testACourseIsDeletedOnlyWithItsCodeTyped(): void
    {
        $id = $this->target->getId();

        $this->send('POST', $this->target, '/delete', []);
        $this->assertResponseStatusCodeSame(400);
        $this->send('POST', $this->target, '/delete', ['confirm' => 'something else']);
        $this->assertResponseStatusCodeSame(400);
        $this->assertTrue($this->json('POST', $this->target, '/delete', ['confirm' => $this->target->getCode()])['ok']);
        // The row stays so that its id is never reused.
        $this->assertNotNull($this->getEntityManager()->getConnection()->fetchOne('SELECT deleted_at FROM course WHERE id = ?', [$id]));
    }

    /**
     * @return array<string, mixed> what the page receives
     */
    private function moveTheCourse(bool $isBackup): array
    {
        if (!$isBackup) {
            return $this->json('POST', $this->target, '/copy/execute', ['sourceCourseId' => $this->source->getCode(), 'copyOption' => 'full_copy']);
        }

        $this->send('POST', $this->source, '/moodle/export/execute', ['moodleVersion' => '4', 'scope' => 'full']);
        $response = $this->client->getResponse();
        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $backup = sys_get_temp_dir().'/cm_trip_'.bin2hex(random_bytes(4)).'.mbz';
        copy($response->getFile()->getPathname(), $backup);
        $id = $this->upload($this->target, '/import/upload', $backup, 'course.mbz')['backupId'];

        return $this->json('POST', $this->target, '/import/'.$id.'/restore', ['importOption' => 'full_backup', 'sameFileNameOption' => 2]);
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function settingsOf(Course $course, bool $withTemplate): array
    {
        $db = $this->getEntityManager()->getConnection();
        $in = static fn (string $table): string => " INNER JOIN resource_link l ON l.resource_node_id = $table.resource_node_id WHERE l.c_id = ? AND l.deleted_at IS NULL";
        $queries = [
            'videos' => 'SELECT d.title FROM c_document d'.$in('d')." AND d.title = 'clip.mp4'",
            'gradebook' => 'SELECT g.generate_certificates, g.certif_min_score, g.certificate_validity_period, g.is_requirement, g.calculation_mode'
                .($withTemplate ? ', d.title AS template, d.filetype' : '').' FROM gradebook_category g LEFT JOIN c_document d ON d.iid = g.document_id WHERE g.c_id = ? AND g.session_id IS NULL',
            'evaluations' => 'SELECT title, min_score FROM gradebook_evaluation WHERE c_id = ?',
            'learning paths' => 'SELECT p.title, p.max_attempts, p.subscribe_users, p.accumulate_work_time, p.hide_toc_frame, p.auto_forward_video, p.duration, p.expired_on, p.published_on, r.title AS required, n.title AS next FROM c_lp p LEFT JOIN c_lp r ON r.iid = p.prerequisite LEFT JOIN c_lp n ON n.iid = p.next_lp_id'.$in('p').' ORDER BY p.title',
            'items' => 'SELECT i.title, i.duration, i.export_allowed FROM c_lp_item i INNER JOIN c_lp p ON p.iid = i.lp_id'.$in('p')." AND i.item_type = 'dir'",
            'survey' => 'SELECT q.survey_question, p.survey_question AS parent, o.option_text AS answer FROM c_survey_question q INNER JOIN c_survey s ON s.iid = q.survey_id LEFT JOIN c_survey_question p ON p.iid = q.parent_id LEFT JOIN c_survey_question_option o ON o.iid = q.parent_option_id'.$in('s').' ORDER BY q.sort',
        ];

        return array_map(static fn (string $sql): array => $db->fetchAllAssociative($sql, [$course->getId()]), $queries);
    }

    /**
     * @template T of AbstractResource
     *
     * @param T $resource
     *
     * @return T
     */
    private function inTheSource(AbstractResource $resource, ?AbstractResource $parent = null): AbstractResource
    {
        $resource->setParent($parent ?? $this->source)->setCreator($this->teacher)->addCourseLink($this->source);
        $this->getEntityManager()->persist($resource);
        $this->getEntityManager()->flush();

        return $resource;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function activitiesOf(Course $course): array
    {
        $db = $this->getEntityManager()->getConnection();
        $in = static fn (string $table): string => " INNER JOIN resource_link l ON l.resource_node_id = $table.resource_node_id WHERE l.c_id = ? AND l.deleted_at IS NULL";
        $queries = [
            'categories' => 'SELECT c.title, c.cat_comment FROM c_forum_category c'.$in('c').' ORDER BY c.title',
            'forums' => 'SELECT f.title, f.forum_comment, f.allow_anonymous, f.allow_edit, f.approval_direct_post, f.allow_attachments, f.allow_new_threads, f.default_view, f.moderated, f.locked, f.start_time, f.end_time FROM c_forum_forum f'.$in('f').' ORDER BY f.title',
            'threads' => 'SELECT t.title, t.thread_sticky, t.locked, t.thread_title_qualify, t.thread_qualify_max, t.thread_weight, t.thread_peer_qualify, t.thread_close_date FROM c_forum_thread t'.$in('t'),
            'links' => 'SELECT k.title, k.description, k.target, c.title AS category, c.description AS about FROM c_link k LEFT JOIN c_link_category c ON c.iid = k.category_id'.$in('k'),
            'assignments' => 'SELECT w.title, w.qualification, w.weight, w.allow_text_assignment, w.default_visibility, w.student_delete_own_publication, w.extensions, w.duration, s.expires_on, s.ends_on, s.enable_qualification, s.allow_multiple_files, s.max_submissions, d.title AS document FROM c_assignment w INNER JOIN c_assignment_settings s ON s.publication_id = w.iid LEFT JOIN c_assignment_rel_document r ON r.work_id = w.iid LEFT JOIN c_document d ON d.iid = r.document_id'.$in('w'),
            'events' => 'SELECT e.title, e.all_day, e.color, a.filename, a.comment FROM c_calendar_event e LEFT JOIN c_calendar_event_attachment a ON a.agenda_id = e.iid'.$in('e'),
            'announcements' => 'SELECT n.title, n.end_date, a.filename FROM c_announcement n LEFT JOIN c_announcement_attachment a ON a.announcement_id = n.iid'.$in('n'),
            'items' => 'SELECT i.title, f.title AS forum FROM c_lp_item i INNER JOIN c_lp p ON p.iid = i.lp_id LEFT JOIN c_forum_forum f ON f.iid = i.path'.$in('p')." AND i.item_type = 'forum'",
        ];

        return array_map(static fn (string $sql): array => $db->fetchAllAssociative($sql, [$course->getId()]), $queries);
    }

    /**
     * @return array{documents: list<array{0: string, 1: string, 2: string}>, tests: list<array<string, mixed>>}
     */
    private function pagesAndTestsOf(Course $course): array
    {
        $documents = self::getContainer()->get(CDocumentRepository::class);
        $db = $this->getEntityManager()->getConnection();
        $rows = $db->fetchAllAssociative("SELECT d.iid, d.title, d.filetype FROM c_document d INNER JOIN resource_link l ON l.resource_node_id = d.resource_node_id WHERE l.c_id = ? AND l.deleted_at IS NULL AND d.filetype <> 'folder' ORDER BY d.title", [$course->getId()]);

        return [
            'documents' => array_map(static fn (array $row): array => [$row['title'], $row['filetype'], $documents->getResourceFileContent($documents->find((int) $row['iid']))], $rows),
            'tests' => $db->fetchAllAssociative('SELECT q.title, q.max_attempt, u.question FROM c_quiz q INNER JOIN resource_link l ON l.resource_node_id = q.resource_node_id INNER JOIN c_quiz_rel_question r ON r.quiz_id = q.iid INNER JOIN c_quiz_question u ON u.iid = r.question_id WHERE l.c_id = ? ORDER BY q.max_attempt', [$course->getId()]),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function datesOf(Course $course): array
    {
        $db = $this->getEntityManager()->getConnection();
        $get = static fn (string $table, string $field, string $join = ''): mixed => $db->fetchOne("SELECT $field FROM $table x $join INNER JOIN resource_link l ON l.resource_node_id = x.resource_node_id WHERE l.c_id = ? AND l.deleted_at IS NULL ORDER BY x.iid DESC LIMIT 1", [$course->getId()]);
        $settings = 'INNER JOIN c_assignment_settings s ON s.publication_id = x.iid';

        return [
            'exam from' => $get('c_quiz', 'x.start_time'), 'exam until' => $get('c_quiz', 'x.end_time'),
            'survey from' => $get('c_survey', 'x.avail_from'), 'survey until' => $get('c_survey', 'x.avail_till'),
            'forum from' => $get('c_forum_forum', 'x.start_time'), 'forum until' => $get('c_forum_forum', 'x.end_time'),
            'topic until' => $get('c_forum_thread', 'x.thread_close_date'),
            'lesson from' => $get('c_lp', 'x.published_on'), 'lesson until' => $get('c_lp', 'x.expired_on'),
            'task until' => $get('c_assignment', 's.expires_on', $settings), 'task end' => $get('c_assignment', 's.ends_on', $settings),
            'task reminder' => $get('c_assignment', 'v.title', $settings.' LEFT JOIN c_calendar_event v ON v.iid = s.add_to_calendar'),
            'events' => $db->fetchFirstColumn("SELECT CONCAT(x.title, ' ', x.start_date) FROM c_calendar_event x INNER JOIN resource_link l ON l.resource_node_id = x.resource_node_id WHERE l.c_id = ? AND l.deleted_at IS NULL ORDER BY x.title", [$course->getId()]),
        ];
    }

    /**
     * @param list<string> $types
     */
    private function moveTheSelection(string $way, array $types): void
    {
        if ('copy' === $way) {
            $tree = $this->json('GET', $this->target, '/copy/resources?sourceCourseId='.$this->source->getCode())['tree'];
            $this->json('POST', $this->target, '/copy/execute', ['sourceCourseId' => $this->source->getCode(), 'copyOption' => 'select_items', 'resources' => $this->markAll($tree, $types)]);

            return;
        }

        $export = ['moodleVersion' => '4', 'scope' => 'full'];
        if ('export' === $way) {
            $tree = $this->json('GET', $this->source, '/moodle/export/resources')['tree'];
            $export = ['moodleVersion' => '4', 'scope' => 'selected', 'resources' => $this->markAll($tree, $types)];
        }
        $this->send('POST', $this->source, '/moodle/export/execute', $export);
        $response = $this->client->getResponse();
        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $backup = sys_get_temp_dir().'/cm_trip_'.bin2hex(random_bytes(4)).'.mbz';
        copy($response->getFile()->getPathname(), $backup);
        $id = $this->upload($this->target, '/import/upload', $backup, 'course.mbz')['backupId'];

        $restore = ['importOption' => 'full_backup', 'sameFileNameOption' => 2];
        if ('restore' === $way) {
            $tree = $this->json('GET', $this->target, '/import/'.$id.'/resources')['tree'];
            $restore = ['importOption' => 'select_items', 'sameFileNameOption' => 2, 'resources' => $this->markAll($tree, $types)];
        }
        $this->json('POST', $this->target, '/import/'.$id.'/restore', $restore);
    }

    /**
     * What the page sends when these groups are marked.
     *
     * @param list<string> $types
     *
     * @return array<string, array<int|string, int>>
     */
    private function markAll(array $tree, array $types): array
    {
        $marked = [];
        $mark = static function (array $nodes, string $type, string $label = '') use (&$mark, &$marked): void {
            foreach ($nodes as $node) {
                if (($node['selectable'] ?? false) && str_contains($node['label'], $label)) {
                    $marked[$node['type'] ?? $type][$node['id']] = 1;
                }
                $mark($node['items'] ?? $node['children'] ?? [], $node['type'] ?? $type, $label);
            }
        };
        foreach ($tree as $group) {
            foreach ($types as $type) {
                [$name, $label] = explode(': ', $type.': ');
                if ($group['type'] === $name) {
                    $mark($group['items'] ?? $group['children'] ?? [], $name, $label);
                }
            }
        }

        return $marked;
    }

    /**
     * @return array<string, list<string>>
     */
    private function titlesOf(Course $course): array
    {
        $db = $this->getEntityManager()->getConnection();
        $titles = [];
        foreach (['c_document', 'c_glossary', 'c_announcement', 'c_calendar_event', 'c_forum_forum', 'c_forum_thread', 'c_quiz', 'c_assignment', 'c_lp'] as $table) {
            $titles[$table] = $db->fetchFirstColumn("SELECT DISTINCT x.title FROM $table x INNER JOIN resource_link l ON l.resource_node_id = x.resource_node_id WHERE l.c_id = ? AND l.deleted_at IS NULL".('c_document' === $table ? " AND x.filetype <> 'folder'" : '').' ORDER BY BINARY x.title', [$course->getId()]);
        }
        $titles['gradebook_category'] = $db->fetchFirstColumn('SELECT title FROM gradebook_category WHERE c_id = ?', [$course->getId()]);

        return array_filter($titles);
    }

    /**
     * The titles of everything in the course and in its sessions.
     *
     * @return list<string>
     */
    private function contentOf(Course $course): array
    {
        $db = $this->getEntityManager()->getConnection();
        $titles = $db->fetchFirstColumn("SELECT CONCAT('template of ', title) FROM gradebook_category WHERE c_id = ? AND document_id IS NOT NULL", [$course->getId()]);
        foreach ([
            'c_document', 'c_link_category', 'c_link', 'c_forum_category', 'c_forum_forum', 'c_lp_category', 'c_lp', 'c_glossary_category', 'c_glossary',
            'c_calendar_event', 'c_quiz', 'c_quiz_question_category', 'c_quiz_question' => 'question', 'c_tool_intro' => 'intro_text',
        ] as $table => $column) {
            [$table, $column] = \is_int($table) ? [$column, 'title'] : [$table, $column];
            $titles = [...$titles, ...$db->fetchFirstColumn("SELECT DISTINCT x.$column FROM $table x INNER JOIN resource_link l ON l.resource_node_id = x.resource_node_id WHERE l.c_id = ? AND l.deleted_at IS NULL", [$course->getId()])];
        }

        return $titles;
    }

    private function addDocument(string $title, ?string $content, int $visibility, ?CDocument $folder = null, string $filetype = 'file'): CDocument
    {
        $documents = self::getContainer()->get(CDocumentRepository::class);
        $document = (new CDocument())
            ->setFiletype(null === $content ? 'folder' : $filetype)
            ->setTitle($title)
            ->setParent($folder ?? $this->source)
            ->setCreator($this->teacher)
            ->addCourseLink($this->source, null, null, $visibility)
        ;
        $documents->create($document);
        if (null !== $content) {
            $documents->addFileFromString($document, $title, 'text/plain', $content, true);
        }

        return $document;
    }

    /**
     * @return list<array{0: string, 1: int, 2: string}> title, visibility and content
     */
    private function filesOf(Course $course): array
    {
        $documents = self::getContainer()->get(CDocumentRepository::class);
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            "SELECT d.iid, d.title, l.visibility FROM c_document d INNER JOIN resource_link l ON l.resource_node_id = d.resource_node_id WHERE l.c_id = ? AND l.deleted_at IS NULL AND d.filetype = 'file'",
            [$course->getId()],
        );
        $files = array_map(
            static fn (array $row): array => [(string) $row['title'], (int) $row['visibility'], $documents->getResourceFileContent($documents->find((int) $row['iid']))],
            $rows,
        );
        sort($files);

        return $files;
    }

    /**
     * @return list<string>
     */
    private function titlesIn(Course $course): array
    {
        return $this->getEntityManager()->getConnection()->fetchFirstColumn(
            "SELECT d.title FROM c_document d INNER JOIN resource_link l ON l.resource_node_id = d.resource_node_id WHERE l.c_id = ? AND l.deleted_at IS NULL AND d.filetype = 'file' ORDER BY d.title",
            [$course->getId()],
        );
    }

    private function send(string $method, Course $course, string $path, array $payload = []): void
    {
        $this->client->request(
            $method,
            $this->url($course, $path),
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'],
            'GET' === $method ? null : json_encode($payload, JSON_THROW_ON_ERROR)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function json(string $method, Course $course, string $path, array $payload = []): array
    {
        $this->send($method, $course, $path, $payload);
        $body = (string) $this->client->getResponse()->getContent();
        $this->assertSame(200, $this->client->getResponse()->getStatusCode(), $path.' '.substr($body, 0, 500));

        return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function upload(Course $course, string $path, string $file, string $name): array
    {
        $this->client->request(
            'POST',
            $this->url($course, $path),
            [],
            ['file' => new UploadedFile($file, $name, null, null, true)],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin'],
        );

        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function url(Course $course, string $path): string
    {
        $separator = str_contains($path, '?') ? '&' : '?';

        return '/course_maintenance/'.$course->getResourceNode()->getId().$path.$separator.'cid='.$course->getId().'&sid=0&gid=0';
    }
}
