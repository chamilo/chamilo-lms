<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\TrackEAttempt;
use Chamilo\CoreBundle\Entity\TrackEExercise;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\Node\CourseRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CCourseSetting;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CQuiz;
use Chamilo\CourseBundle\Entity\CQuizQuestion;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\CourseBundle\Repository\CQuizQuestionRepository;
use Chamilo\CourseBundle\Repository\CQuizRepository;
use Chamilo\Tests\AbstractApiTest;
use Chamilo\Tests\ChamiloTestTrait;
use DateTime;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use const JSON_THROW_ON_ERROR;
use const PHP_URL_PATH;

/**
 * What the AI endpoints send to the provider and make of its answer. Only the network is replaced: the
 * controller and the OpenAI provider run for real against a fake HTTP client.
 */
final class AiControllerGenerationTest extends AbstractApiTest
{
    use ChamiloTestTrait;

    private const string AIKEN = "Which planet is the hottest?\nA. Mars\nB. Venus\nC. Jupiter\nD. Saturn\nANSWER: B";

    private const array FEATURES = [
        'exercise_generator',
        'glossary_terms_generator',
        'learning_path_generator',
        'image_generator',
        'video_generator',
        'content_analyser',
        'course_analyser',
        'open_answers_grader',
    ];

    /**
     * @var list<array{url: string, body: string}>
     */
    private array $sent = [];

    /**
     * What the chat completion answers, in turn; the last one repeats.
     */
    private array $replies = ['A generated answer.'];

    /**
     * @var array<string, array{0: int, 1: string}> answers that replace the default one of a route
     */
    private array $routes = [];

    protected function setUp(): void
    {
        parent::setUp();

        $settings = self::getContainer()->get(SettingsManager::class);
        $settings->updateSetting('ai_helpers.enable_ai_helpers', 'true');
        foreach (self::FEATURES as $feature) {
            $settings->updateSetting('ai_helpers.'.$feature, 'true');
        }
        $this->configureProvider([]);
    }

    public function testTheConfiguredProvidersAreAnnounced(): void
    {
        [$course, $teacher] = $this->aiCourse('caps');
        $student = $this->createUser('ai_caps_student');

        $capabilities = $this->ai($teacher, 'GET', '/ai/capabilities')['data'];
        $this->assertTrue($capabilities['has']['text']);
        $this->assertTrue($capabilities['has']['video']);
        $this->assertSame(['openai'], array_column($this->ai($teacher, 'GET', '/ai/text_providers')['data']['providers'], 'key'));
        $this->assertSame(403, $this->ai($student, 'GET', '/ai/text_providers')['status']);
    }

    public function testQuestionsAreGeneratedAboutATopic(): void
    {
        [$course, $teacher] = $this->aiCourse('aiken');
        $body = ['cid' => $course->getId(), 'quiz_name' => 'Planets', 'nro_questions' => 1, 'language' => 'en'];
        $this->replies = [self::AIKEN];

        $result = $this->ai($teacher, 'POST', '/ai/generate_aiken', $body);

        $this->assertSame(200, $result['status'], $result['raw']);
        $this->assertStringContainsString('ANSWER: B', $result['data']['text']);
        $this->assertStringContainsString('Planets', $this->sent[0]['body']);

        $this->assertSame(400, $this->ai($teacher, 'POST', '/ai/generate_aiken', ['quiz_name' => ''] + $body)['status']);
        $this->assertSame(400, $this->ai($teacher, 'POST', '/ai/generate_aiken', null)['status']);
        $this->routes['/chat/completions'] = [401, '{"error":{"message":"Incorrect API key provided"}}'];
        $this->assertSame(500, $this->ai($teacher, 'POST', '/ai/generate_aiken', $body)['status']);
    }

    public function testAUserOverTheTokenLimitIsStopped(): void
    {
        [$course, $teacher] = $this->aiCourse('quota');
        $this->configureProvider(['daily_token_limit' => 500]);
        $body = ['cid' => $course->getId(), 'quiz_name' => 'Planets', 'nro_questions' => 1];

        $result = $this->ai($teacher, 'POST', '/ai/generate_aiken', $body);

        $this->assertSame(429, $result['status'], 'The request may cost more tokens than are left.');
        $this->assertStringContainsString('daily AI token limit', $result['data']['text']);
        $this->assertSame([], $this->sent);
    }

    public function testGlossaryTermsAreGeneratedFromAPrompt(): void
    {
        [$course, $teacher] = $this->aiCourse('glossary');
        $cid = (int) $course->getId();

        $prompt = $this->ai($teacher, 'GET', '/ai/glossary_default_prompt?n=3&cid='.$cid)['data']['prompt'];
        $this->assertStringContainsString('3 glossary terms', $prompt);

        $this->replies = ["Orbit\nThe path around a star."];
        $body = ['cid' => $cid, 'prompt' => $prompt, 'n' => 3];
        $result = $this->ai($teacher, 'POST', '/ai/generate_glossary_terms', $body);
        $this->assertSame(200, $result['status'], $result['raw']);
        $this->assertStringContainsString('Orbit', $result['data']['text']);

        $this->assertSame(400, $this->ai($teacher, 'POST', '/ai/generate_glossary_terms', ['cid' => $cid])['status']);
        $this->assertSame(404, $this->ai($teacher, 'POST', '/ai/generate_glossary_terms', ['cid' => 999999999] + $body)['status']);
        [, $other] = $this->aiCourse('glossary_other');
        $this->assertSame(403, $this->ai($other, 'POST', '/ai/generate_glossary_terms', $body)['status']);
        $this->replies = [''];
        $this->assertSame(500, $this->ai($teacher, 'POST', '/ai/generate_glossary_terms', $body)['status']);
    }

    public function testGlossaryTermsAreGeneratedFromADocument(): void
    {
        [$course, $teacher] = $this->aiCourse('glossary_doc');
        $cid = (int) $course->getId();
        $text = $this->document($course, $teacher, 'planets.txt', 'text/plain', 'Venus is the hottest planet.');
        $pdf = $this->document($course, $teacher, 'planets.pdf', 'application/pdf', '%PDF-1.4 planets');

        $sources = $this->ai($teacher, 'GET', '/ai/glossary_document_sources?cid='.$cid)['data'];
        $this->assertStringContainsString('planets.txt', json_encode($sources, JSON_THROW_ON_ERROR));
        $this->assertStringContainsString('planets.pdf', json_encode($sources, JSON_THROW_ON_ERROR));
        $prompt = $this->ai($teacher, 'GET', '/ai/glossary_default_prompt?cid='.$cid.'&resource_file_id='.$text)['data']['prompt'];
        $this->assertStringContainsString('planets.txt', $prompt);

        $result = $this->ai($teacher, 'POST', '/ai/generate_glossary_terms', ['cid' => $cid, 'resource_file_id' => $text]);
        $this->assertSame(200, $result['status'], $result['raw']);
        $this->assertStringContainsString('Venus is the hottest planet.', $this->sent[0]['body']);

        $this->sent = [];
        $result = $this->ai($teacher, 'POST', '/ai/generate_glossary_terms', ['cid' => $cid, 'resource_file_id' => $pdf]);
        $this->assertSame(200, $result['status'], $result['raw']);
        $this->assertSame('Text read from the file.', $result['data']['text']);
        $this->assertSame(['/files', '/responses', '/files/file-1'], $this->sentPaths(), 'The upload is removed afterwards.');

        [$otherCourse, $other] = $this->aiCourse('glossary_doc_other');
        $foreign = ['cid' => $otherCourse->getId(), 'resource_file_id' => $text];
        $this->assertSame(403, $this->ai($other, 'POST', '/ai/generate_glossary_terms', $foreign)['status']);
        $missing = ['cid' => $cid, 'resource_file_id' => 999999999];
        $this->assertSame(404, $this->ai($teacher, 'POST', '/ai/generate_glossary_terms', $missing)['status']);
    }

    public function testQuestionsAreGeneratedFromADocument(): void
    {
        [$course, $teacher] = $this->aiCourse('aiken_doc');
        $cid = (int) $course->getId();
        $text = $this->document($course, $teacher, 'planets.txt', 'text/plain', 'Venus is the hottest planet.');
        $pdf = $this->document($course, $teacher, 'planets.pdf', 'application/pdf', '%PDF-1.4 planets');
        $body = ['cid' => $cid, 'resource_file_id' => $text, 'nro_questions' => 1, 'quiz_name' => 'Planets'];
        $this->replies = [self::AIKEN];

        $result = $this->ai($teacher, 'POST', '/ai/generate_aiken_from_document', $body);
        $this->assertSame(200, $result['status'], $result['raw']);
        $this->assertStringContainsString('ANSWER: B', $result['data']['text']);
        $this->assertStringContainsString('Venus is the hottest planet.', $this->sent[0]['body']);

        $this->routes['/responses'] = [200, json_encode(['output_text' => self::AIKEN], JSON_THROW_ON_ERROR)];
        $result = $this->ai($teacher, 'POST', '/ai/generate_aiken_from_document', ['resource_file_id' => $pdf] + $body);
        $this->assertSame(200, $result['status'], $result['raw']);
        $this->assertStringContainsString('ANSWER: B', $result['data']['text']);

        $this->assertSame(400, $this->ai($teacher, 'POST', '/ai/generate_aiken_from_document', ['nro_questions' => 0] + $body)['status']);
        $this->routes['/chat/completions'] = [429, '{"error":{"message":"Rate limit reached"}}'];
        $this->assertSame(429, $this->ai($teacher, 'POST', '/ai/generate_aiken_from_document', $body)['status']);
    }

    public function testADocumentIsAnalysedAndTheAnswerKeptInTheInbox(): void
    {
        [$course, $teacher] = $this->aiCourse('feedback');
        $cid = (int) $course->getId();
        $text = $this->document($course, $teacher, 'essay.txt', 'text/plain', 'My essay about Venus.');
        $pdf = $this->document($course, $teacher, 'essay.pdf', 'application/pdf', '%PDF-1.4 essay');
        $image = $this->document($course, $teacher, 'planet.png', 'image/png', (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        $body = ['cid' => $cid, 'resource_file_id' => $text, 'prompt' => 'Is it clear?'];
        $this->replies = ['It is clear.'];

        $result = $this->ai($teacher, 'POST', '/ai/document_feedback', $body);
        $this->assertSame(200, $result['status'], $result['raw']);
        $this->assertStringContainsString('It is clear.', $result['data']['text']);
        $this->assertStringContainsString('My essay about Venus.', $this->sent[0]['body']);

        $result = $this->ai($teacher, 'POST', '/ai/document_feedback', ['resource_file_id' => $pdf] + $body);
        $this->assertSame(200, $result['status'], $result['raw']);
        $this->assertStringContainsString('Text read from the file.', $result['data']['text']);

        $this->assertSame(415, $this->ai($teacher, 'POST', '/ai/document_feedback', ['resource_file_id' => $image] + $body)['status']);
        $this->assertSame(400, $this->ai($teacher, 'POST', '/ai/document_feedback', ['prompt' => ''] + $body)['status']);
        [, $other] = $this->aiCourse('feedback_other');
        $this->assertSame(403, $this->ai($other, 'POST', '/ai/document_feedback', $body)['status']);

        $keep = ['cid' => $cid, 'document_title' => 'essay.txt', 'answer' => '<b>It is clear.</b>'];
        $this->assertSame(200, $this->ai($teacher, 'POST', '/ai/document_feedback/save_to_inbox', $keep)['status']);
        $content = (string) $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT content FROM message WHERE user_sender_id = ? ORDER BY id DESC',
            [(int) $teacher->getId()],
        );
        $this->assertStringContainsString('&lt;b&gt;It is clear.', $content, 'The answer is stored as text, not as markup.');
        $this->assertSame(400, $this->ai($teacher, 'POST', '/ai/document_feedback/save_to_inbox', ['answer' => ''] + $keep)['status']);
    }

    public function testALearningPathIsDraftedWithItsTests(): void
    {
        [$course, $teacher] = $this->aiCourse('lp');
        $body = [
            'cid' => $course->getId(),
            'lp_name' => 'The planets',
            'nro_items' => 1,
            'words_count' => 50,
            'add_tests' => true,
            'nro_questions' => 1,
        ];
        $this->replies = ['1. Venus', '<p>Venus is hot.</p>', self::AIKEN];

        $result = $this->ai($teacher, 'POST', '/ai/generate_learnpath', $body);

        $this->assertSame(200, $result['status'], $result['raw']);
        $this->assertSame(['1. Venus'], array_column($result['data']['data']['lp_items'], 'title'));
        $this->assertStringContainsString('Venus is hot.', $result['data']['data']['lp_items'][0]['content']);
        $this->assertSame(['Quiz: 1. Venus'], array_column($result['data']['data']['quiz_items'], 'title'));

        $this->assertSame(400, $this->ai($teacher, 'POST', '/ai/generate_learnpath', ['words_count' => 0] + $body)['status']);
        $this->routes['/chat/completions'] = [500, '{"error":{"message":"The model is overloaded"}}'];
        $failed = $this->ai($teacher, 'POST', '/ai/generate_learnpath', $body);
        $this->assertGreaterThanOrEqual(400, $failed['status']);
        $this->assertStringContainsString('overloaded', $failed['data']['text']);
    }

    public function testImagesAreGeneratedForDocumentsAndCourses(): void
    {
        [$course, $teacher] = $this->aiCourse('image');
        $cid = (int) $course->getId();
        $body = ['cid' => $cid, 'prompt' => 'A planet'];

        $result = $this->ai($teacher, 'POST', '/ai/generate_image', $body);
        $this->assertSame(200, $result['status'], $result['raw']);
        $this->assertSame('aW1hZ2U=', $result['data']['text']);

        $result = $this->ai($teacher, 'POST', '/ai/generate_course_picture', $body);
        $this->assertSame(200, $result['status'], $result['raw']);
        $this->assertSame('aW1hZ2U=', $result['data']['text']);
        $this->assertStringContainsString($course->getTitle(), end($this->sent)['body'], 'The course gives the context.');

        $this->assertSame(400, $this->ai($teacher, 'POST', '/ai/generate_image', ['prompt' => ''] + $body)['status']);
        $this->assertSame(400, $this->ai($teacher, 'POST', '/ai/generate_image', ['ai_provider' => 'grok'] + $body)['status']);
        [, $other] = $this->aiCourse('image_other');
        $this->assertSame(403, $this->ai($other, 'POST', '/ai/generate_course_picture', $body)['status']);
        $this->routes['/images/generations'] = [400, '{"error":{"message":"Rejected by the safety system"}}'];
        $this->assertSame(500, $this->ai($teacher, 'POST', '/ai/generate_image', $body)['status']);
        $this->assertSame(500, $this->ai($teacher, 'POST', '/ai/generate_course_picture', $body)['status']);
    }

    public function testAVideoJobIsStartedAndFollowed(): void
    {
        [$course, $teacher] = $this->aiCourse('video');
        $cid = (int) $course->getId();
        $body = ['cid' => $cid, 'prompt' => 'A planet turning', 'seconds' => 8, 'size' => '1280x720'];

        $result = $this->ai($teacher, 'POST', '/ai/generate_video', $body);
        $this->assertSame(200, $result['status'], $result['raw']);
        $this->assertSame('video_1', $result['data']['result']['id']);

        $job = $this->ai($teacher, 'GET', '/ai/video_job/video_1?cid='.$cid);
        $this->assertSame(200, $job['status'], $job['raw']);
        $this->assertSame('completed', $job['data']['result']['status']);
        $this->assertSame(base64_encode('the video'), $job['data']['result']['content']);

        $refused = $this->ai($teacher, 'POST', '/ai/generate_video', ['size' => '1x1'] + $body);
        $this->assertGreaterThanOrEqual(400, $refused['status']);
        $this->assertStringContainsString('Invalid value for size', $refused['data']['text']);
        $this->assertSame(400, $this->ai($teacher, 'POST', '/ai/generate_video', ['prompt' => ''] + $body)['status']);
        $this->assertSame(400, $this->ai($teacher, 'POST', '/ai/generate_video', ['ai_provider' => 'grok'] + $body)['status']);
    }

    public function testAnOpenAnswerIsGraded(): void
    {
        [$course, $teacher] = $this->aiCourse('grade');
        [$exeId, $questionId] = $this->openAnswer($course, 'ai_grade_learner', 'Venus, because of its clouds.');
        $body = ['exeId' => $exeId, 'questionId' => $questionId, 'courseId' => (int) $course->getId()];
        $this->replies = ["7.5\nGood, but explain the greenhouse effect."];

        $result = $this->grade($teacher, $body);

        $this->assertSame(200, $result['status'], $result['raw']);
        $this->assertSame(8.0, (float) $result['data']['score'], 'Decimal scores are off by default.');
        $this->assertStringContainsString('greenhouse', $result['data']['feedback']);
        $this->assertStringContainsString('because of its clouds', $this->sent[0]['body']);

        $this->replies = ['No score line here'];
        $this->assertSame('No score line here', $this->grade($teacher, $body)['data']['feedback']);
        foreach (['Incorrect API key' => 401, 'Rate limit reached' => 429, 'You exceeded your quota' => 402] as $error => $status) {
            $this->routes['/chat/completions'] = [400, json_encode(['error' => ['message' => $error]], JSON_THROW_ON_ERROR)];
            $this->assertSame($status, $this->grade($teacher, $body)['status'], $error);
        }
        $this->assertSame(400, $this->grade($teacher, ['exeId' => 0] + $body)['status']);
        $this->assertSame(404, $this->grade($teacher, ['questionId' => 999999999] + $body)['status']);
    }

    public function testALearnerIsHelpedWithALearningPathPage(): void
    {
        [$course, $teacher] = $this->aiCourse('helper');
        $cid = (int) $course->getId();
        $item = $this->learningPathItem($course, $teacher);
        $student = $this->createUser('ai_helper_student');
        $em = $this->getEntityManager();
        $em->find(Course::class, $cid)->addUserAsStudent($em->find(User::class, $student->getId()));
        // A new course is open to every account: close it to see the outsider refused.
        $em->find(Course::class, $cid)->setVisibility(Course::REGISTERED);
        $em->flush();
        $body = ['cid' => $cid, 'lp_item_id' => $item, 'method' => 'feynman', 'selected_text' => 'Venus is hot.'];
        $this->replies = ['Picture an oven.'];

        $result = $this->ai($student, 'POST', '/ai/lp_learning_helper?cid='.$cid, $body);

        $this->assertSame(200, $result['status'], $result['raw']);
        $this->assertSame('Picture an oven.', $result['data']['text']);
        $this->assertStringContainsString('Venus is hot.', $this->sent[0]['body']);

        $this->assertSame(400, $this->ai($student, 'POST', '/ai/lp_learning_helper?cid='.$cid, ['method' => 'guess'] + $body)['status']);
        $this->assertSame(400, $this->ai($student, 'POST', '/ai/lp_learning_helper?cid='.$cid, ['selected_text' => ''] + $body)['status']);
        $this->assertSame(404, $this->ai($student, 'POST', '/ai/lp_learning_helper?cid='.$cid, ['lp_item_id' => 999999999] + $body)['status']);
        $outsider = $this->createUser('ai_helper_outsider');
        $this->assertSame(403, $this->ai($outsider, 'POST', '/ai/lp_learning_helper?cid='.$cid, $body)['status']);
    }

    public function testACourseIsAnalysedFromItsPage(): void
    {
        [$course, $teacher] = $this->aiCourse('analyzer');
        $this->document($course, $teacher, 'planets.txt', 'text/plain', 'Venus is the hottest planet.');
        $url = '/ai/course/'.$course->getId().'/analyzer';
        $this->replies = [json_encode(['summary' => 'A short course about planets.'], JSON_THROW_ON_ERROR)];

        [$status, $page] = $this->page($teacher, $url);
        $this->assertSame(200, $status);
        $token = $this->field($page, '_token');

        [$status, $page] = $this->page($teacher, $url, ['_token' => $token, 'prompt' => 'Is it complete?', 'provider' => 'openai']);
        $this->assertSame(200, $status);
        $this->assertStringNotContainsString('could not be completed', $page);
        $this->assertStringContainsString('Is it complete?', $this->sent[0]['body']);

        [, $page] = $this->page($teacher, $url, ['_token' => $token, 'prompt' => '']);
        $this->assertStringContainsString('Please describe what kind of feedback you want.', $page);
        [, $page] = $this->page($teacher, $url, ['_token' => 'wrong', 'prompt' => 'x', 'provider' => 'openai']);
        $this->assertStringContainsString('Invalid security token', $page);
        [, $other] = $this->aiCourse('analyzer_other');
        $this->assertSame(403, $this->page($other, $url)[0]);
    }

    public function testSkillsAreSuggestedForACourseAndSaved(): void
    {
        self::getContainer()->get(SettingsManager::class)->updateSetting('skill.allow_skills_tool', 'true');
        [$course, $teacher] = $this->aiCourse('skills');
        $this->document($course, $teacher, 'planets.txt', 'text/plain', 'Venus is the hottest planet.');
        $url = '/ai/course/'.$course->getId().'/skills';
        $parent = (int) $this->getEntityManager()->getConnection()->fetchOne('SELECT id FROM skill ORDER BY id');
        $suggestion = ['kind' => 'new', 'parentId' => $parent, 'title' => 'Compare planets', 'shortCode' => 'CP', 'reason' => 'Lesson'];
        $this->replies = [json_encode(['suggestions' => [$suggestion]], JSON_THROW_ON_ERROR)];
        $admin = $this->getAdmin();

        $client = $this->browser($admin);
        $page = $client->request('GET', $url)->html();
        $token = $this->field($page, '_token');
        $page = $client->request('POST', $url, ['_token' => $token, 'action' => 'suggest', 'provider' => 'openai'])->html();
        $this->assertStringContainsString('Compare planets', $page);

        $approve = ['_token' => $token, 'action' => 'approve', 'selected' => ['0']];
        $page = $client->request('POST', $url, ['nonce' => 'wrong'] + $approve)->html();
        $this->assertStringContainsString('Suggestions expired', $page);
        $nonce = $this->field($client->request('GET', $url)->html(), 'nonce');
        $page = $client->request('POST', $url, ['nonce' => $nonce] + $approve)->html();
        $this->assertStringContainsString('Saved: 1 new skills', $page);
        $this->assertSame(
            1,
            (int) $this->getEntityManager()->getConnection()->fetchOne("SELECT COUNT(*) FROM skill WHERE title = 'Compare planets'"),
        );
    }

    private function configureProvider(array $options): void
    {
        $types = [];
        foreach (['text', 'image', 'video', 'document', 'document_process'] as $type) {
            $types[$type] = ['max_tokens' => 1000];
        }
        $types['video'] += ['model' => 'sora-2'];
        self::getContainer()->get(SettingsManager::class)->updateSetting(
            'ai_helpers.ai_providers',
            json_encode(['openai' => ['api_key' => 'test-key'] + $options + $types], JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return array{Course, User}
     */
    private function aiCourse(string $name): array
    {
        $course = $this->createCourse('AI course '.$name);
        $teacher = $this->createUser('ai_'.$name.'_teacher', '', '', 'ROLE_TEACHER');
        $course->addUserAsTeacher($teacher);
        self::getContainer()->get(CourseRepository::class)->update($course);

        $em = $this->getEntityManager();
        foreach (self::FEATURES as $feature) {
            $em->persist(
                (new CCourseSetting())
                    ->setCId((int) $course->getId())
                    ->setVariable($feature)
                    ->setValue('true')
                    ->setTitle($feature)
                    ->setCategory('ai_helpers')
            );
        }
        $em->flush();

        return [$course, $teacher];
    }

    private function document(Course $course, User $creator, string $title, string $mime, string $content): int
    {
        $em = $this->getEntityManager();
        $course = $em->find(Course::class, $course->getId());
        $creator = $em->find(User::class, $creator->getId());
        $document = (new CDocument())
            ->setFiletype('file')
            ->setTitle($title)
            ->setTemplate(false)
            ->setReadonly(false)
            ->setParent($course)
            ->setCreator($creator)
            ->addCourseLink($course)
        ;
        $repository = self::getContainer()->get(CDocumentRepository::class);
        $repository->create($document);
        $repository->addFileFromString($document, $title, $mime, $content, true);

        return (int) $document->getResourceNode()->getFirstResourceFile()->getId();
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @return array{status: int, data: mixed, raw: string}
     */
    private function ai(User $user, string $method, string $uri, ?array $body = []): array
    {
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($user));
        $client->getContainer()->set('http_client', new MockHttpClient($this->answer(...)));
        $options = 'GET' === $method ? [] : ['body' => null === $body ? 'not json' : json_encode($body, JSON_THROW_ON_ERROR)];
        $response = $client->request($method, $uri, $options + ['headers' => ['Content-Type' => 'application/json']]);
        $raw = $response->getContent(false);

        return ['status' => $response->getStatusCode(), 'data' => json_decode($raw, true), 'raw' => $raw];
    }

    /**
     * @param array<string, int> $body
     *
     * @return array{status: int, data: mixed, raw: string}
     */
    private function grade(User $user, array $body): array
    {
        $client = $this->createClientWithCredentials($this->getUserTokenFromUser($user));
        $client->getContainer()->set('http_client', new MockHttpClient($this->answer(...)));
        $response = $client->request('POST', '/ai/open_answer_grade', [
            'headers' => ['Content-Type' => 'multipart/form-data'],
            'extra' => ['parameters' => $body],
        ]);
        $raw = $response->getContent(false);

        return ['status' => $response->getStatusCode(), 'data' => json_decode($raw, true), 'raw' => $raw];
    }

    /**
     * The HTML pages use the browser session, not a token.
     */
    private function browser(User $user): KernelBrowser
    {
        self::ensureKernelShutdown();
        $client = self::createClient()->getKernelBrowser();
        // What a browser sends with a form of the same site, which the CSRF listener requires.
        $client->setServerParameter('HTTP_SEC_FETCH_SITE', 'same-origin');
        $client->disableReboot();
        $client->getContainer()->set('http_client', new MockHttpClient($this->answer(...)));
        $client->loginUser($client->getContainer()->get('doctrine')->getRepository(User::class)->find($user->getId()));

        return $client;
    }

    /**
     * @param array<string, mixed>|null $post
     *
     * @return array{int, string}
     */
    private function page(User $user, string $url, ?array $post = null): array
    {
        $client = $this->browser($user);
        if (null !== $post) {
            // The token belongs to the session that rendered the form.
            $post['_token'] = 'wrong' === $post['_token'] ? 'wrong' : $this->field($client->request('GET', $url)->html(), '_token');
        }
        $client->request(null === $post ? 'GET' : 'POST', $url, $post ?? []);

        return [$client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent()];
    }

    private function field(string $page, string $name): string
    {
        $this->assertSame(1, preg_match('/name="'.$name.'" value="([^"]*)"/', $page, $match), 'No field '.$name);

        return $match[1];
    }

    private function learningPathItem(Course $course, User $creator): int
    {
        $em = $this->getEntityManager();
        $course = $em->find(Course::class, $course->getId());
        $creator = $em->find(User::class, $creator->getId());
        $lp = (new CLp())
            ->setLpType(CLp::LP_TYPE)
            ->setTitle('Planets')
            ->setParent($course)
            ->setCreator($creator)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CLpRepository::class)->createLp($lp);
        $root = $em->getRepository(CLpItem::class)->findOneBy(['lp' => $lp, 'path' => 'root']);
        $item = (new CLpItem())
            ->setLp($lp)
            ->setTitle('Venus')
            ->setItemType('document')
            ->setPath('1')
            ->setRef('1')
            ->setParent($root)
        ;
        $em->persist($item);
        $em->flush();

        return (int) $item->getIid();
    }

    /**
     * @return array{int, int}
     */
    private function openAnswer(Course $course, string $learnerName, string $answer): array
    {
        $learner = $this->createUser($learnerName);
        $em = $this->getEntityManager();
        $course = $em->find(Course::class, $course->getId());
        $course->addUserAsStudent($learner);

        $quiz = (new CQuiz())
            ->setTitle('Planets quiz')
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CQuizRepository::class)->create($quiz);
        $question = (new CQuizQuestion())
            ->setQuestion('Which planet is the hottest?')
            ->setType(FREE_ANSWER)
            ->setLevel(1)
            ->setPosition(1)
            ->setExtra('')
            ->setPonderation(10.0)
            ->setCreator($this->getAdmin())
            ->setParent($course)
            ->addCourseLink($course)
        ;
        self::getContainer()->get(CQuizQuestionRepository::class)->create($question);

        $exercise = (new TrackEExercise())->setCourse($course)->setUser($learner)->setQuiz($quiz)->setMaxScore(10.0)->setUserIp('127.0.0.1');
        $exercise->setOrigLpId(0)->setOrigLpItemId(0)->setOrigLpItemViewId(0);
        $em->persist($exercise);
        $em->flush();
        $em->persist(
            (new TrackEAttempt())
                ->setTrackEExercise($exercise)
                ->setUser($learner)
                ->setQuestionId((int) $question->getIid())
                ->setAnswer($answer)
                ->setMarks(0)
                ->setTeacherComment('')
                ->setTms(new DateTime())
                ->setPosition(1)
        );
        $em->flush();

        return [(int) $exercise->getExeId(), (int) $question->getIid()];
    }

    private function answer(string $method, string $url, array $options): MockResponse
    {
        $body = $options['body'] ?? '';
        $this->sent[] = ['url' => $url, 'body' => \is_string($body) ? $body : ''];
        $path = substr((string) parse_url($url, PHP_URL_PATH), \strlen('/v1'));

        if (isset($this->routes[$path])) {
            return new MockResponse($this->routes[$path][1], ['http_code' => $this->routes[$path][0]]);
        }
        if ('/videos/video_1/content' === $path) {
            return new MockResponse('the video', ['response_headers' => ['content-type' => 'video/mp4']]);
        }
        $reply = \count($this->replies) > 1 ? array_shift($this->replies) : $this->replies[0];
        $data = match ($path) {
            '/chat/completions' => ['choices' => [['message' => ['content' => $reply], 'finish_reason' => 'stop']]],
            '/images/generations' => ['data' => [['b64_json' => 'aW1hZ2U=']]],
            '/videos' => ['id' => 'video_1', 'status' => 'queued'],
            '/videos/video_1' => ['id' => 'video_1', 'status' => 'completed'],
            '/files' => ['id' => 'file-1'],
            '/responses' => ['output_text' => 'Text read from the file.'],
            default => [],
        };

        return new MockResponse(json_encode($data, JSON_THROW_ON_ERROR));
    }

    /**
     * @return list<string>
     */
    private function sentPaths(): array
    {
        return array_map(
            fn (array $request): string => substr((string) parse_url($request['url'], PHP_URL_PATH), \strlen('/v1')),
            $this->sent,
        );
    }
}
