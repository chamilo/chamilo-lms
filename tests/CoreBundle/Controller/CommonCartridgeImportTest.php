<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Repository\ResourceNodeRepository;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumCategory;
use Chamilo\CourseBundle\Entity\CLink;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizAnswer;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Entity\CQuizRelQuestion;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use ZipArchive;

use const JSON_THROW_ON_ERROR;

/**
 * A course of another platform comes in as a Common Cartridge 1.3.
 */
class CommonCartridgeImportTest extends WebTestCase
{
    use ChamiloTestTrait;

    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
    private const string RIGHT = '<resprocessing><respcondition><conditionvar>%s</conditionvar><setvar varname="SCORE">100</setvar></respcondition></resprocessing>';
    private const string BLANK = '<response_str ident="r1"><render_fib/></response_str>';

    private KernelBrowser $client;
    private Course $course;
    private User $teacher;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        Container::setContainer(self::getContainer());

        $this->teacher = $this->createUser('cc_import_teacher');
        $this->course = $this->createCourse('CC import');
        $this->course->addUserAsTeacher($this->teacher);
        self::getContainer()->get(CourseRepository::class)->update($this->course);
        $this->client->loginUser($this->teacher);
    }

    public function testEveryPartOfThePackageComesIn(): void
    {
        $result = $this->import($this->items([
            'R1' => ['webcontent', 'docs/guide.html', 'Guide'],
            'R2' => ['webcontent', 'docs/photo.png', null],
            'R3' => ['imswl_xmlv1p3', 'i3/link.xml', 'Site'],
            'R4' => ['imsdt_xmlv1p3', 'i4/topic.xml', 'Talk'],
            'R5' => ['imsqti_xmlv1p2/imscc_xmlv1p3/assessment', 'i5/test.xml', 'Capitals & more'],
        ]) + [
            'docs/guide.html' => '<html><body><p>Guide text</p><img src="photo.png" alt="p"/></body></html>',
            'docs/photo.png' => (string) base64_decode(self::PNG, true),
            'i3/link.xml' => '<webLink xmlns="http://www.imsglobal.org/xsd/imsccv1p3/imswl_v1p3"><title>Site</title><url href="https://example.org/a?b=1&amp;c=2"/></webLink>',
            'i4/topic.xml' => '<topic xmlns="http://www.imsglobal.org/xsd/imsccv1p3/imsdt_v1p3"><title>Talk</title><text texttype="text/html">&lt;p&gt;Say &lt;b&gt;hello&lt;/b&gt;&lt;/p&gt;&lt;script&gt;alert(1)&lt;/script&gt;</text></topic>',
            'i5/test.xml' => $this->assessment(
                $this->question('q1', 'cc.multiple_choice.v0p1', '&lt;p&gt;What is the capital city of &lt;b&gt;France&lt;/b&gt;?&lt;/p&gt;&lt;img src="$IMS-CC-FILEBASE$../docs/photo.png"/&gt;', $this->choices('Single'), \sprintf(self::RIGHT, '<varequal respident="r1">a0</varequal>'), 'Question about France')
                .$this->question('q2', 'cc.multiple_response.v0p1', 'Pick two', $this->choices('Multiple'), \sprintf(self::RIGHT, '<and><varequal respident="r1">a0</varequal><varequal respident="r1">a1</varequal><not><varequal respident="r1">a2</varequal></not></and>'))
                .$this->question('q3', 'cc.essay.v0p1', 'Write something', self::BLANK, '')
                .$this->question('q4', 'cc.fib.v0p1', 'The capital of Peru [South America] is', self::BLANK, \sprintf(self::RIGHT, '<varequal respident="r1">Lima</varequal><varequal respident="r1">Ciudad de los Reyes</varequal>'))
            ),
        ]);

        $this->assertSame(['documents' => 2, 'links' => 1, 'forums' => 1, 'tests' => 1, 'questions' => 4], $result['imported']);
        $this->assertSame([], $result['failures']);

        $this->assertSame(['https://example.org/a?b=1&c=2'], $this->column('SELECT url FROM c_link t'));
        $this->assertSame(['<p>Say <b>hello</b></p>'], $this->column('SELECT forum_comment FROM c_forum_forum t'));

        $photo = $this->getEntityManager()->getRepository(CDocument::class)->findOneBy(['title' => 'photo.png']);
        $photoUrl = self::getContainer()->get(ResourceNodeRepository::class)->getResourceFileUrl($photo->getResourceNode());
        $guide = $this->getEntityManager()->getRepository(CDocument::class)->findOneBy(['title' => 'Guide']);
        $page = (string) self::getContainer()->get(ResourceNodeRepository::class)->getResourceNodeFileContent($guide->getResourceNode());
        $this->assertStringContainsString('<p>Guide text</p>', $page);
        $this->assertStringContainsString('src="'.$photoUrl.'"', $page);

        $this->assertSame(['Capitals & more'], $this->column('SELECT title FROM c_quiz t'));
        $questions = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT q.iid, q.question, q.description, q.type, q.ponderation, q.extra FROM c_quiz_question q INNER JOIN c_quiz_rel_question r ON r.question_id = q.iid INNER JOIN resource_link l ON l.resource_node_id = q.resource_node_id WHERE l.c_id = ? ORDER BY r.question_order',
            [$this->course->getId()]
        );
        $this->assertSame([1, 2, 5, 3], array_map(intval(...), array_column($questions, 'type')));
        $this->assertSame('Question about France', $questions[0]['question']);
        $this->assertStringContainsString('capital city of <b>France</b>?', $questions[0]['description']);
        $this->assertStringContainsString('src="'.$photoUrl.'"', $questions[0]['description']);
        $this->assertSame(['Pick two', '', 'Write something', ''], [$questions[1]['question'], $questions[1]['description'], $questions[2]['question'], $questions[2]['description']]);
        $this->assertSame([1.0, 1.0, 1.0, 1.0], array_map(floatval(...), array_column($questions, 'ponderation')));

        $this->assertSame([['a < b', 1, 1.0], ['Lyon', 0, 0.0], ['Nice', 0, 0.0]], $this->answers($questions[0]['iid']));
        $this->assertSame([['a < b', 1, 0.5], ['Lyon', 1, 0.5], ['Nice', 0, 0.0]], $this->answers($questions[1]['iid']));
        $this->assertSame([], $this->answers($questions[2]['iid']));
        $this->assertSame('The capital of Peru [South America] is<p>{Lima||Ciudad de los Reyes}</p>::1:200:1@0', $this->answers($questions[3]['iid'])[0][0]);
        $this->assertSame('case:false', $questions[3]['extra']);
    }

    public function testWhatDoesNotComeInIsSaidAndTheRestIsImported(): void
    {
        $result = $this->import($this->items([
            'R1' => ['webcontent', 'docs/lost.pdf', 'Lost'],
            'R2' => ['webcontent', 'docs/photo.png', 'Photo'],
            'R3' => ['imswl_xmlv1p1', 'i3/link.xml', 'Old link'],
            'R4' => ['imswl_xmlv1p3', 'i4/link.xml', 'Bad link'],
            'R5' => ['imsqti_xmlv1p2/imscc_xmlv1p3/assessment', 'i5/test.xml', 'Broken test'],
            'R6' => ['imsqti_xmlv1p2/imscc_xmlv1p3/assessment', 'i6/test.xml', 'Mixed test'],
            'R7' => ['imsbasiclti_xmlv1p3', 'i7/lti.xml', 'Outside tool'],
            'R8' => ['imsqti_xmlv1p2/imscc_xmlv1p3/question-bank', 'i8/bank.xml', 'Bank'],
        ]) + [
            'docs/photo.png' => (string) base64_decode(self::PNG, true),
            'i3/link.xml' => '<webLink xmlns="http://www.imsglobal.org/xsd/imsccv1p1/imswl_v1p1"><title>Old link</title><url href="https://example.org/"/></webLink>',
            'i4/link.xml' => '<webLink><title>Bad link</title><url href="javascript:alert(1)"/></webLink>',
            'i5/test.xml' => '<questestinterop><assessment>',
            'i6/test.xml' => $this->assessment(
                $this->question('q1', 'cc.essay.v0p1', 'Fine', self::BLANK, '')
                .$this->question('q2', 'cc.hotspot.v0p1', 'Strange', '', '')
                .$this->question('q3', 'cc.multiple_choice.v0p1', 'No right answer', $this->choices('Single'), '')
            ),
            'i7/lti.xml' => '<a/>',
            'i8/bank.xml' => '<questestinterop/>',
        ]);

        $this->assertSame(['documents' => 1, 'links' => 1, 'forums' => 0, 'tests' => 1, 'questions' => 1], $result['imported']);
        $this->assertEqualsCanonicalizing([
            ['type' => 'other', 'title' => 'Outside tool', 'reason' => 'unsupported'],
            ['type' => 'document', 'title' => 'Lost', 'reason' => 'file_missing'],
            ['type' => 'link', 'title' => 'Bad link', 'reason' => 'invalid_address'],
            ['type' => 'test', 'title' => 'Broken test', 'reason' => 'file_missing'],
            ['type' => 'question', 'title' => 'Mixed test: Strange', 'reason' => 'question_type'],
            ['type' => 'question', 'title' => 'Mixed test: No right answer', 'reason' => 'question_type'],
            ['type' => 'question_bank', 'title' => 'Bank', 'reason' => 'unsupported'],
        ], $result['failures']);
    }

    public function testAnExportedCourseComesBackTheSame(): void
    {
        $em = $this->getEntityManager();
        $documents = self::getContainer()->get(CDocumentRepository::class);
        $add = function (string $title, string $file, string $type, string $content) use ($documents): string {
            $document = (new CDocument())->setFiletype('file')->setTitle($title)->setParent($this->course)->addCourseLink($this->course);
            $documents->create($document);
            $documents->addFileFromString($document, $file, $type, $content);

            return self::getContainer()->get(ResourceNodeRepository::class)->getResourceFileUrl($document->getResourceNode());
        };
        $photo = $add('My photo', 'photo 1.png', 'image/png', (string) base64_decode(self::PNG, true));
        $add('Welcome & rules', 'Welcome & rules', 'text/html', '<p>Hello</p><img src="'.$photo.'?cid=1" alt="p" />');
        $add('Same name', 'photo 1.png', 'image/png', (string) base64_decode(self::PNG, true));

        $link = (new CLink())->setUrl('https://example.org/a?b=1&c=2')->setTitle('Tips & tricks / A')->setDescription('<p>Read <b>this</b></p>')->setTarget('_blank')->setParent($this->course)->addCourseLink($this->course);
        $category = (new CForumCategory())->setTitle('Cat')->setCatComment('')->setParent($this->course)->addCourseLink($this->course);
        $em->persist($link);
        $em->persist($category);
        foreach (['Q & A' => '<p>Ask <b>here</b></p><img src="'.$photo.'" alt="p" />', 'Empty' => ''] as $title => $text) {
            $em->persist((new CForum())->setTitle($title)->setForumComment($text)->setForumCategory($category)->setParent($category)->addCourseLink($this->course));
        }
        $em->flush();

        $node = $this->course->getResourceNode()->getId();
        $query = 'cid='.$this->course->getId().'&sid=0&gid=0';
        $this->client->request('POST', '/course_maintenance/'.$node.'/cc13/export/execute?'.$query, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'], '{"scope":"full"}');
        $this->assertResponseIsSuccessful();
        $name = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['file'];
        $path = sys_get_temp_dir().'/'.$name;

        $zip = new ZipArchive();
        $zip->open($path);
        $names = array_map(static fn (int $index): string => (string) $zip->getNameIndex($index), range(0, $zip->numFiles - 1));
        $this->assertContains('resources/Welcome & rules.html', $names);
        $this->assertContains('resources/photo 1_1.png', $names);
        $this->assertStringContainsString('src="../resources/photo%201.png"', (string) $zip->getFromName('resources/Welcome & rules.html'));
        $this->assertSame([], array_filter($names, static fn (string $file): bool => str_starts_with($file, '_generated')));
        $manifest = (string) $zip->getFromName('imsmanifest.xml');
        $this->assertStringContainsString('<schemaversion>1.3.0</schemaversion>', $manifest);
        $this->assertStringContainsString('type="imswl_xmlv1p3"', $manifest);
        $this->assertStringContainsString('type="imsdt_xmlv1p3"', $manifest);
        $zip->close();

        $this->course = $this->createCourse('CC import again');
        $this->course->addUserAsTeacher($this->teacher);
        self::getContainer()->get(CourseRepository::class)->update($this->course);
        $result = $this->send($path);

        $this->assertSame(['documents' => 3, 'links' => 1, 'forums' => 2, 'tests' => 0, 'questions' => 0], $result['imported']);
        $this->assertSame([], $result['failures']);
        $this->assertSame(['My photo', 'Same name', 'Welcome & rules'], $this->column("SELECT title FROM (SELECT * FROM c_document WHERE filetype = 'file' ORDER BY title) t"));
        $this->assertSame(['https://example.org/a?b=1&c=2'], $this->column('SELECT url FROM c_link t'));
        $this->assertSame(['Tips & tricks / A'], $this->column('SELECT title FROM c_link t'));
        $this->assertSame(['<p>Read <b>this</b></p>'], $this->column('SELECT description FROM c_link t'));
        $this->assertSame(['Q & A', 'Empty'], $this->column('SELECT title FROM c_forum_forum t'));
        $newPhoto = $em->getConnection()->fetchOne("SELECT d.iid FROM c_document d INNER JOIN resource_link l ON l.resource_node_id = d.resource_node_id WHERE l.c_id = ? AND d.title = 'My photo'", [$this->course->getId()]);
        $newUrl = self::getContainer()->get(ResourceNodeRepository::class)->getResourceFileUrl($documents->find($newPhoto)->getResourceNode());
        $this->assertNotSame($photo, $newUrl);
        $comment = $this->column('SELECT forum_comment FROM c_forum_forum t')[0];
        $this->assertStringContainsString('<p>Ask <b>here</b></p>', $comment);
        $this->assertStringContainsString('src="'.$newUrl.'"', $comment);
    }

    public function testTheTestsOfACourseComeBackTheSame(): void
    {
        $target = $this->createCourse('CC tests again');
        $target->addUserAsTeacher($this->teacher);
        self::getContainer()->get(CourseRepository::class)->update($target);
        $capitals = $this->createTest('Capitals & more', '<p>Read <b>first</b></p>', 3, 20, [
            [UNIQUE_ANSWER, 'Is 1 < 2 & true?', '<p>Think <i>well</i></p>', 'Well done', null, 200.0, [['<b>Yes</b>', 1, 'Of course', 200.0], ['No', 0, 'Look again', 0.0]]],
            [MULTIPLE_ANSWER, 'Pick two', '', '', null, 3.0, [['Lima', 1, '', 1.5], ['Quito', 0, '', 0.0], ['Cusco', 1, '', 1.5]]],
            [FREE_ANSWER, 'Describe it', '', 'Any text', null, 5.0, []],
            [FILL_IN_BLANKS, 'Peru', '', '', 'case:false', 2.0, [['<p>The capital [is] {Lima||Ciudad de los Reyes}, yes</p>::2:200:1@0', 0, 'On the coast', 2.0]]],
            [FILL_IN_BLANKS, 'Two blanks', '', '', null, 2.0, [['<p>[a] and [b]</p>::1,1:200,200:0@0', 0, '', 2.0]]],
            [MATCHING, 'Match them', '', '', null, 1.0, []],
        ]);
        $this->createTest('Only drawings', '', 0, 0, [[HOT_SPOT, 'Where?', '', '', null, 1.0, []]]);
        $documents = self::getContainer()->get(CDocumentRepository::class);
        $photo = (new CDocument())->setFiletype('file')->setTitle('Photo')->setParent($this->course)->addCourseLink($this->course);
        $documents->create($photo);
        $documents->addFileFromString($photo, 'photo.png', 'image/png', (string) base64_decode(self::PNG, true));
        $photoUrl = self::getContainer()->get(ResourceNodeRepository::class)->getResourceFileUrl($photo->getResourceNode());
        $other = $this->createTest('Other', '', 0, 0, [[FREE_ANSWER, 'Say something', '<img src="'.$photoUrl.'" alt="p" />', '', null, 1.0, []]]);
        $before = $this->testsOf($this->course);

        $listed = $this->call('GET', '/cc13/export/resources');
        $group = array_values(array_filter($listed['tree'], static fn (array $group): bool => 'quiz' === $group['type']))[0];
        $this->assertEqualsCanonicalizing(['Capitals & more', 'Only drawings', 'Other'], array_column($group['items'], 'label'));
        $this->assertSame([true, true, true], array_column($group['items'], 'selectable'));

        $picked = $this->call('POST', '/cc13/export/execute', ['scope' => 'selected', 'resources' => ['quizzes' => [$other => true]]]);
        $this->assertSame([], $picked['failures']);
        $zip = new ZipArchive();
        $zip->open(sys_get_temp_dir().'/'.$picked['file']);
        $this->assertNotFalse($zip->locateName('quizzes/QZ-'.$other.'.xml'));
        $this->assertFalse($zip->locateName('quizzes/QZ-'.$capitals.'.xml'));
        $this->assertNotFalse($zip->locateName('resources/linked/0_photo.png'), 'The image of the test goes with it.');
        $this->assertStringContainsString('$IMS-CC-FILEBASE$../resources/linked/0_photo.png', (string) $zip->getFromName('quizzes/QZ-'.$other.'.xml'));
        $zip->close();
        unlink(sys_get_temp_dir().'/'.$picked['file']);

        $export = $this->call('POST', '/cc13/export/execute', ['scope' => 'full']);
        $this->assertEqualsCanonicalizing([
            ['type' => 'question', 'title' => 'Capitals & more: Two blanks', 'reason' => 'question_type'],
            ['type' => 'question', 'title' => 'Capitals & more: Match them', 'reason' => 'question_type'],
            ['type' => 'question', 'title' => 'Only drawings: Where?', 'reason' => 'question_type'],
            ['type' => 'test', 'title' => 'Only drawings', 'reason' => 'no_questions'],
        ], $export['failures']);

        $this->course = $target;
        $result = $this->send(sys_get_temp_dir().'/'.$export['file']);
        $this->assertSame(['documents' => 1, 'links' => 0, 'forums' => 0, 'tests' => 2, 'questions' => 5], $result['imported']);
        $this->assertSame([], $result['failures']);

        unset($before['Only drawings'], $before['Capitals & more']['questions'][4], $before['Capitals & more']['questions'][5]);
        $after = $this->testsOf($this->course);
        $this->assertStringContainsString('/r/document/files/', $after['Other']['questions'][0]['description']);
        $this->assertStringNotContainsString($photoUrl, $after['Other']['questions'][0]['description']);
        unset($before['Other']['questions'][0]['description'], $after['Other']['questions'][0]['description']);
        $this->assertEquals($before, $after);
    }

    /**
     * @param list<array{0: int, 1: string, 2: string, 3: string, 4: ?string, 5: float, 6: list<array{0: string, 1: int, 2: string, 3: float}>}> $questions
     */
    private function createTest(string $title, string $description, int $attempts, int $minutes, array $questions): int
    {
        $em = $this->getEntityManager();
        $test = (new CQuiz())->setTitle($title)->setDescription($description)->setMaxAttempt($attempts)->setExpiredTime($minutes)->setParent($this->course)->addCourseLink($this->course);
        $em->persist($test);
        foreach ($questions as $index => [$type, $name, $text, $feedback, $extra, $score, $answers]) {
            $question = (new CQuizQuestion())->setQuestion($name)->setDescription($text)->setFeedback($feedback)->setExtra($extra)->setType($type)->setLevel(1)->setPosition($index + 1)->setPonderation($score)->setParent($this->course)->addCourseLink($this->course);
            $em->persist($question);
            $em->persist((new CQuizRelQuestion())->setQuiz($test)->setQuestion($question)->setQuestionOrder($index + 1));
            foreach ($answers as $position => [$answer, $correct, $comment, $points]) {
                $em->persist((new CQuizAnswer())->setQuestion($question)->setAnswer($answer)->setCorrect($correct)->setComment($comment)->setPonderation($points)->setPosition($position + 1));
            }
        }
        $em->flush();

        return (int) $test->getIid();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function testsOf(Course $course): array
    {
        $db = $this->getEntityManager()->getConnection();
        $tests = [];
        foreach ($db->fetchAllAssociative('SELECT q.iid, q.title, q.description, q.max_attempt, q.expired_time FROM c_quiz q INNER JOIN resource_link l ON l.resource_node_id = q.resource_node_id WHERE l.c_id = ?', [$course->getId()]) as $test) {
            $questions = [];
            foreach ($db->fetchAllAssociative('SELECT q.iid, q.type, q.question, q.description, q.feedback, q.extra, q.ponderation FROM c_quiz_question q INNER JOIN c_quiz_rel_question r ON r.question_id = q.iid WHERE r.quiz_id = ? ORDER BY r.question_order', [$test['iid']]) as $question) {
                $question['answers'] = $db->fetchAllAssociative('SELECT answer, correct, comment, ponderation, position FROM c_quiz_answer WHERE question_id = ? ORDER BY position', [$question['iid']]);
                unset($question['iid']);
                $questions[] = $question;
            }
            unset($test['iid']);
            $tests[$test['title']] = $test + ['questions' => $questions];
        }

        return $tests;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function call(string $method, string $path, array $payload = []): array
    {
        $this->client->request($method, '/course_maintenance/'.$this->course->getResourceNode()->getId().$path.'?cid='.$this->course->getId().'&sid=0&gid=0', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_SEC_FETCH_SITE' => 'same-origin'], 'GET' === $method ? null : json_encode($payload, JSON_THROW_ON_ERROR));
        $body = (string) $this->client->getResponse()->getContent();
        $this->assertResponseIsSuccessful(substr($body, 0, 500));

        return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, array{0: string, 1: string, 2: ?string}> $resources
     *
     * @return array<string, string>
     */
    private function items(array $resources): array
    {
        $items = $list = '';
        foreach ($resources as $id => [$type, $file, $title]) {
            $list .= '<resource identifier="'.$id.'" type="'.$type.'"><file href="'.$file.'"/></resource>';
            $items .= null === $title ? '' : '<item identifier="I'.$id.'" identifierref="'.$id.'"><title>'.htmlspecialchars($title).'</title></item>';
        }

        return ['imsmanifest.xml' => '<?xml version="1.0" encoding="UTF-8"?><manifest identifier="M" xmlns="http://www.imsglobal.org/xsd/imsccv1p3/imscp_v1p1"><metadata><schema>IMS Common Cartridge</schema><schemaversion>1.3.0</schemaversion></metadata><organizations><organization identifier="O" structure="rooted-hierarchy"><item identifier="root">'.$items.'</item></organization></organizations><resources>'.$list.'</resources></manifest>'];
    }

    private function assessment(string $questions): string
    {
        return '<questestinterop xmlns="http://www.imsglobal.org/xsd/ims_qtiasiv1p2"><assessment ident="A" title="A"><section ident="S">'.$questions.'</section></assessment></questestinterop>';
    }

    private function question(string $id, string $profile, string $text, string $answers, string $right, string $name = ''): string
    {
        return '<item ident="'.$id.'" title="'.$name.'"><itemmetadata><qtimetadata><qtimetadatafield><fieldlabel>cc_profile</fieldlabel><fieldentry>'.$profile.'</fieldentry></qtimetadatafield></qtimetadata></itemmetadata><presentation><material><mattext texttype="text/html">'.$text.'</mattext></material>'.$answers.'</presentation>'.$right.'</item>';
    }

    private function choices(string $cardinality): string
    {
        $labels = '';
        foreach (['a &lt; b', 'Lyon', 'Nice'] as $index => $label) {
            $labels .= '<response_label ident="a'.$index.'"><material><mattext texttype="text/plain">'.$label.'</mattext></material></response_label>';
        }

        return '<response_lid ident="r1" rcardinality="'.$cardinality.'"><render_choice>'.$labels.'</render_choice></response_lid>';
    }

    /**
     * @return list<array{0: string, 1: int, 2: float}>
     */
    private function answers(int|string $question): array
    {
        return array_map(
            static fn (array $row): array => [html_entity_decode((string) $row['answer']), (int) $row['correct'], (float) $row['ponderation']],
            $this->getEntityManager()->getConnection()->fetchAllAssociative('SELECT answer, correct, ponderation FROM c_quiz_answer WHERE question_id = ? ORDER BY position', [$question])
        );
    }

    /**
     * @return list<mixed>
     */
    private function column(string $select): array
    {
        return $this->getEntityManager()->getConnection()->fetchFirstColumn(
            $select.' INNER JOIN resource_link l ON l.resource_node_id = t.resource_node_id WHERE l.c_id = ?',
            [$this->course->getId()]
        );
    }

    /**
     * @param array<string, string> $files
     *
     * @return array<string, mixed>
     */
    private function import(array $files): array
    {
        $path = sys_get_temp_dir().'/cc_import_'.bin2hex(random_bytes(4)).'.imscc';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $this->send($path);
    }

    /**
     * @return array<string, mixed>
     */
    private function send(string $path): array
    {
        $node = $this->course->getResourceNode()->getId();
        $this->client->request(
            'POST',
            '/course_maintenance/'.$node.'/cc13/import?cid='.$this->course->getId().'&sid=0&gid=0',
            [],
            ['file' => new UploadedFile($path, 'course.imscc', null, null, true)],
            ['HTTP_SEC_FETCH_SITE' => 'same-origin']
        );
        $body = (string) $this->client->getResponse()->getContent();
        $this->assertResponseIsSuccessful(substr($body, 0, 500));

        return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    }
}
