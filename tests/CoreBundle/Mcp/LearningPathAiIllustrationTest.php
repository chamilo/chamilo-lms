<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Mcp;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AiDisclosureHelper;
use Chamilo\CoreBundle\Mcp\ManageCourseLearningPathTool;
use Chamilo\CoreBundle\Service\Ai\GeneratedMediaStorageService;
use Chamilo\CoreBundle\Service\Document\CourseDocumentContentService;
use Chamilo\CoreBundle\Service\LearningPath\LearningPathIllustrationService;
use Chamilo\CoreBundle\Service\Mcp\McpAiImageGenerator;
use Chamilo\CourseBundle\Entity\CDocument;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Repository\CDocumentRepository;
use Chamilo\CourseBundle\Repository\CLpRepository;
use Chamilo\Tests\ChamiloTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The AI branch of the learning path picture. The provider is replaced by a stub returning a fixed image:
 * what matters here is what the service does with the generated result.
 */
final class LearningPathAiIllustrationTest extends KernelTestCase
{
    use ChamiloTestTrait;

    public function testAGeneratedImageBecomesTheSquarePictureWithoutBeingSavedAsADocument(): void
    {
        self::bootKernel();
        [$course, $user, $lp] = $this->courseUserAndLearningPath();
        $documentsBefore = $this->getEntityManager()->getRepository(CDocument::class)->count([]);
        $service = $this->service($this->generatorReturning($this->base64Png(1024, 768)));

        $cover = $service->prepare($course, $user, 'set_learning_path_illustration', topic: 'A lighthouse at dawn');
        $service->attach($lp, $cover, $user, (int) $course->getId());

        self::assertSame('generated', $cover['source']['type']);
        self::assertSame('stub', $cover['source']['provider_used']);
        self::assertSame('image/jpeg', $cover['mime']);
        $image = imagecreatefromstring($cover['content']);
        self::assertSame(600, imagesx($image));
        self::assertSame(600, imagesy($image));
        self::assertTrue($service->describe($lp)['has_illustration']);
        self::assertSame(
            $documentsBefore,
            $this->getEntityManager()->getRepository(CDocument::class)->count([]),
            'A directly generated picture must not leave a stray image in the course Documents tool.',
        );
    }

    public function testAnAiProviderAnswerThatIsNotAnImageIsRefused(): void
    {
        self::bootKernel();
        [$course, $user] = $this->courseUserAndLearningPath();
        $service = $this->service($this->generatorReturning(base64_encode('this is not an image')));

        $this->expectException(RuntimeException::class);
        $service->prepare($course, $user, 'set_learning_path_illustration', topic: 'Anything');
    }

    public function testExactlyOneImageSourceIsRequired(): void
    {
        self::bootKernel();
        [$course, $user] = $this->courseUserAndLearningPath();
        $service = $this->service($this->generatorReturning($this->base64Png(10, 10)));

        foreach ([[null, null], [123, 'A topic']] as [$documentId, $topic]) {
            try {
                $service->prepare($course, $user, 'op', documentId: $documentId, topic: $topic);
                self::fail('Neither or both sources must be refused.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('Provide either', $exception->getMessage());
            }
        }
    }

    /**
     * @return array{0: Course, 1: User, 2: CLp}
     */
    private function courseUserAndLearningPath(): array
    {
        $course = $this->createCourse('LPAI '.uniqid());
        $teacher = $this->createUser('lpai_teacher_'.uniqid('', true), '', '', 'ROLE_TEACHER');
        $em = $this->getEntityManager();
        $em->persist((new CourseRelUser())->setCourse($course)->setUser($teacher)->setStatus(CourseRelUser::TEACHER)->setRelationType(0));
        $em->flush();
        $em->refresh($course);

        $this->authenticate($teacher);
        $created = self::getContainer()->get(ManageCourseLearningPathTool::class)
            ->createEmptyLearningPath((int) $course->getId(), 'LPAI '.uniqid())
        ;
        $lp = self::getContainer()->get(CLpRepository::class)->find((int) $created['learning_path']['learning_path_id']);

        return [$course, $teacher, $lp];
    }

    private function authenticate(User $teacher): void
    {
        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($teacher, 'api', $teacher->getRoles())
        );
    }

    private function service(McpAiImageGenerator $generator): LearningPathIllustrationService
    {
        $container = self::getContainer();

        return new LearningPathIllustrationService(
            $container->get(CourseDocumentContentService::class),
            $container->get(CDocumentRepository::class),
            $generator,
            $container->get(GeneratedMediaStorageService::class),
            $container->get(CLpRepository::class),
            $container->get(EntityManagerInterface::class),
            $container->get(AiDisclosureHelper::class),
        );
    }

    private function generatorReturning(string $base64): McpAiImageGenerator
    {
        $generator = $this->createStub(McpAiImageGenerator::class);
        $generator->method('generate')->willReturn([
            'result' => ['is_base64' => true, 'content' => $base64, 'content_type' => 'image/png'],
            'features_enabled' => [],
            'topic' => 'A lighthouse at dawn',
            'prompt' => 'A lighthouse at dawn',
            'language' => 'en',
            'provider' => 'stub',
        ]);

        return $generator;
    }

    private function base64Png(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 10, 120, 200));
        ob_start();
        imagepng($image);

        return base64_encode((string) ob_get_clean());
    }
}
