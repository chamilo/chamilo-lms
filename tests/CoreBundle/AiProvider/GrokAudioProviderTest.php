<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\AiProvider;

use Chamilo\CoreBundle\AiProvider\AiProviderFactory;
use Chamilo\CoreBundle\AiProvider\GrokAudioProvider;
use Chamilo\CoreBundle\Entity\AiRequests;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\ResourceNode;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Mcp\CourseDocumentCreator;
use Chamilo\CoreBundle\Mcp\Dto\CourseDocumentInput;
use Chamilo\CoreBundle\Repository\AiRequestsRepository;
use Chamilo\CoreBundle\Service\Ai\AiRequestQuotaGuard;
use Chamilo\CoreBundle\Service\Ai\LearningPathNarrationService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/** All HTTP requests in this suite are mocked. No API credentials or network are used. */
final class GrokAudioProviderTest extends TestCase
{
    private const array AUDIO = [
        'url' => 'https://api.grok.com/v1/tts',
        'voice' => 'eve',
        'language' => 'auto',
        'token_cost' => 2000,
    ];

    public function testFactoryEnablesAudioWithoutASpeechModelAndDoesNotCallTheNetwork(): void
    {
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects(self::never())->method('request');
        $repo = $this->createStub(AiRequestsRepository::class);
        $security = $this->security();
        foreach ([null, [], ['voice' => 'eve'], ['url' => 'https://example.org/tts'] + self::AUDIO, ['language' => ''] + self::AUDIO, self::AUDIO] as $audio) {
            $factory = new AiProviderFactory($http, $this->settings($audio), $repo, $security);
            self::assertSame(['grok'], $factory->getProvidersForType('text'));
            self::assertSame(self::AUDIO === $audio ? ['grok'] : [], $factory->getProvidersForType('audio'));
            if (self::AUDIO === $audio) {
                self::assertInstanceOf(GrokAudioProvider::class, $factory->getProvider('grok', 'audio'));
            }
        }
    }

    public function testRequestReturnsPlayableMp3AndRecordsEstimatedUsage(): void
    {
        $binary = $this->mp3();
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects(self::once())->method('request')->with('POST', self::AUDIO['url'], self::callback(static fn (array $options): bool => [
            'text' => 'Hello learners.',
            'voice_id' => 'eve',
            'language' => 'auto',
            'output_format' => ['codec' => 'mp3'],
            'with_timestamps' => false,
        ] === $options['json'] && 'Bearer offline-test-key' === $options['headers']['Authorization'] && 'audio/mpeg' === $options['headers']['Accept'] && 0 === $options['max_redirects']))->willReturn($this->response(200, $binary));
        $repo = $this->createMock(AiRequestsRepository::class);
        $repo->expects(self::once())->method('save')->with(self::callback(static fn (AiRequests $request): bool => 2000 === $request->getTotalTokens() && 7 === $request->getUserId() && 'grok' === $request->getAiProvider() && 'learnpath_audio' === $request->getToolName()));
        $provider = new GrokAudioProvider($http, $this->settings(self::AUDIO), $repo, $this->security());
        self::assertSame(['binary' => $binary, 'mimeType' => 'audio/mpeg', 'extension' => 'mp3'], $provider->synthesizeSpeech('Hello learners.'));
    }

    public function testDeprecatedHostIsNotRedirectedAndTheLogTellsAdministratorsWhatToChange(): void
    {
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects(self::never())->method('request');

        try {
            new GrokAudioProvider($http, $this->settings(['url' => 'https://api.x.ai/v1/tts'] + self::AUDIO), $this->createStub(AiRequestsRepository::class), $this->security());
            self::fail('The deprecated endpoint must be refused.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('is deprecated', $e->getMessage());
            self::assertStringContainsString('https://api.grok.com/v1/tts', $e->getMessage());
            self::assertStringContainsString('AI Helpers configuration', $e->getMessage());
        }
    }

    public function testInvalidAudioIsRejected(): void
    {
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects(self::once())->method('request')->willReturn($this->response(200, '{"error":"not audio"}'));
        $repo = $this->createMock(AiRequestsRepository::class);
        $repo->expects(self::once())->method('save');
        $provider = new GrokAudioProvider($http, $this->settings(self::AUDIO), $repo, $this->security());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unsupported or invalid file');
        $provider->synthesizeSpeech('Hello learners.');
    }

    public function testOversizedInputNeverMakesARequest(): void
    {
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects(self::never())->method('request');
        $repo = $this->createMock(AiRequestsRepository::class);
        $repo->expects(self::never())->method('save');
        $provider = new GrokAudioProvider($http, $this->settings(self::AUDIO), $repo, $this->security());
        $this->expectException(RuntimeException::class);
        $provider->synthesizeSpeech(str_repeat('a', 4097));
    }

    public function testNarrationAttachesToTheCorrectItemAndPassesTheCourseContext(): void
    {
        $binary = $this->mp3();
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects(self::once())->method('request')->with('POST', self::AUDIO['url'], self::callback(static fn (array $options): bool => 'Hello learners.' === $options['json']['text']))->willReturn($this->response(200, $binary));
        $repo = $this->createMock(AiRequestsRepository::class);
        $repo->expects(self::once())->method('save');
        $settings = $this->settings(self::AUDIO);
        $security = $this->security();
        $factory = new AiProviderFactory($http, $settings, $repo, $security);
        $lp = $this->createStub(CLp::class);
        $lp->method('getIid')->willReturn(41);
        $item = $this->item($lp, 101);
        $course = $this->createStub(Course::class);
        $node = $this->createStub(ResourceNode::class);
        $node->method('getId')->willReturn(692);
        $course->method('getResourceNode')->willReturn($node);
        $session = $this->createStub(Session::class);
        $group = $this->createStub(CGroup::class);
        $documentNode = $this->createStub(ResourceNode::class);
        $path = 'Course-692/ai-narration-lp-41-item-101-test.mp3-999/';
        $documentNode->method('getPath')->willReturn($path);
        $document = $this->createStub(CDocument::class);
        $document->method('getResourceNode')->willReturn($documentNode);
        $temporaryPath = null;
        $creator = $this->createMock(CourseDocumentCreator::class);
        $creator->expects(self::once())->method('create')->willReturnCallback(static function (CourseDocumentInput $input, Course $actualCourse, ?Session $actualSession, ?CGroup $actualGroup) use ($binary, $course, $session, $group, $document, &$temporaryPath): CDocument {
            self::assertSame($course, $actualCourse);
            self::assertSame($session, $actualSession);
            self::assertSame($group, $actualGroup);
            self::assertSame(692, $input->parentResourceNodeId);
            self::assertSame(ResourceLink::VISIBILITY_PUBLISHED, $input->visibility);
            self::assertTrue($input->aiAssisted);
            self::assertNotNull($input->uploadFile);
            self::assertSame('audio/mpeg', $input->uploadFile->getClientMimeType());
            self::assertStringStartsWith('ai-narration-lp-41-item-101-', $input->uploadFile->getClientOriginalName());
            $temporaryPath = $input->uploadFile->getPathname();
            self::assertSame($binary, file_get_contents($temporaryPath));

            return $document;
        });
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('find')->with(CLpItem::class, 101)->willReturn($item);
        $em->expects(self::once())->method('wrapInTransaction')->willReturnCallback(static fn (callable $callback) => $callback($em));
        $em->expects(self::once())->method('persist')->with($item);
        $service = new LearningPathNarrationService($factory, new AiRequestQuotaGuard($settings, $em), $creator, $em, $security);
        $narration = $service->prepare('grok', [2 => ['title' => 'Page', 'content' => '<p>Hello learners.</p>']]);
        self::assertSame([1, 0], $service->attach($lp, $course, $session, $group, 'grok', $narration, [2 => 101]));
        self::assertSame($path, $item->getAudio());
        self::assertNotNull($temporaryPath);
        self::assertFileDoesNotExist($temporaryPath);
    }

    public function testProviderFailureStopsRemainingPagesWithoutStorageOrRetry(): void
    {
        $http = $this->createMock(HttpClientInterface::class);
        $http->expects(self::once())->method('request')->willReturn($this->response(429, '{"error":"rate limited"}'));
        $repo = $this->createMock(AiRequestsRepository::class);
        $repo->expects(self::never())->method('save');
        $settings = $this->settings(self::AUDIO);
        $security = $this->security();
        $factory = new AiProviderFactory($http, $settings, $repo, $security);
        $lp = $this->createStub(CLp::class);
        $lp->method('getIid')->willReturn(41);
        $item = $this->item($lp, 101);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('find')->with(CLpItem::class, 101)->willReturn($item);
        $em->expects(self::never())->method('persist');
        $creator = $this->createMock(CourseDocumentCreator::class);
        $creator->expects(self::never())->method('create');
        $service = new LearningPathNarrationService($factory, new AiRequestQuotaGuard($settings, $em), $creator, $em, $security);
        $narration = $service->prepare('grok', [
            ['title' => 'First', 'content' => '<p>Hello.</p>'],
            ['title' => 'Second', 'content' => '<p>Goodbye.</p>'],
        ]);
        self::assertSame([0, 2], $service->attach($lp, $this->createStub(Course::class), null, null, 'grok', $narration, [101, 102]));
        self::assertSame('', $item->getAudio());
    }

    private function settings(?array $audio): SettingsManager
    {
        $config = ['grok' => ['api_key' => 'offline-test-key', 'monthly_token_limit' => 0, 'text' => ['model' => 'test-text-model']]];
        if (null !== $audio) {
            $config['grok']['audio'] = $audio;
        }
        $settings = $this->createMock(SettingsManager::class);
        $settings->method('getSetting')->with('ai_helpers.ai_providers', true)->willReturn($config);

        return $settings;
    }

    private function security(): Security
    {
        $user = $this->createStub(User::class);
        $user->method('getId')->willReturn(7);
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);

        return $security;
    }

    private function response(int $status, string $body): ResponseInterface
    {
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getStatusCode')->willReturn($status);
        $response->method('getContent')->with(false)->willReturn($body);

        return $response;
    }

    private function item(CLp $lp, int $id): CLpItem
    {
        $item = new CLpItem();
        (new ReflectionProperty(CLpItem::class, 'iid'))->setValue($item, $id);
        $item->setLp($lp)->setItemType('document')->setAudio('');

        return $item;
    }

    private function mp3(): string
    {
        $binary = file_get_contents(__DIR__.'/Fixtures/narration-test.mp3');
        self::assertIsString($binary);

        return $binary;
    }
}
