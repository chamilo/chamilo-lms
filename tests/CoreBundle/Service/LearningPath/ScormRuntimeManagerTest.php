<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Service\LearningPath;

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Repository\ExtraFieldRepository;
use Chamilo\CoreBundle\Repository\ExtraFieldValuesRepository;
use Chamilo\CoreBundle\Service\LearningPath\ArticulateRiseSuspendDataDecoder;
use Chamilo\CoreBundle\Service\LearningPath\ScormManifestParser;
use Chamilo\CoreBundle\Service\LearningPath\ScormRuntimeManager;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CourseBundle\Entity\CLp;
use Chamilo\CourseBundle\Entity\CLpItem;
use Chamilo\CourseBundle\Entity\CLpItemView;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class ScormRuntimeManagerTest extends TestCase
{
    public function testToolboxItemUsesScorm12CompatibleRuntimeInRegularLearningPath(): void
    {
        $manager = new ScormRuntimeManager(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(AssetRepository::class),
            new ScormManifestParser(),
            new ArticulateRiseSuspendDataDecoder(),
            $this->createStub(SettingsManager::class),
            $this->createStub(UrlGeneratorInterface::class),
            $this->createStub(ExtraFieldRepository::class),
            $this->createStub(ExtraFieldValuesRepository::class),
        );
        $lp = (new CLp())->setLpType(CLp::LP_TYPE);
        $toolboxItem = (new CLpItem())->setItemType('toolbox');
        $documentItem = (new CLpItem())->setItemType('document');

        self::assertFalse($manager->isScormLearningPath($lp));
        self::assertTrue($manager->isToolboxRuntimeItem($toolboxItem));
        self::assertTrue($manager->supportsRuntimeItem($lp, $toolboxItem));
        self::assertFalse($manager->supportsRuntimeItem($lp, $documentItem));
    }

    public function testScorm12TerminateKeepsIncompleteStatusWhenCompleteOnLeaveIsDisabled(): void
    {
        $itemView = (new CLpItemView())->setStatus('incomplete');

        $this->applyScorm12Values(
            $itemView,
            [
                'cmi.core.lesson_status' => 'incomplete',
                'cmi.core.exit' => 'suspend',
                'cmi.suspend_data' => '{"v":3,"d":[]}',
            ],
            ['cmi.core.exit', 'cmi.suspend_data'],
            true,
            'terminate',
            false,
        );

        self::assertSame('incomplete', $itemView->getStatus());
        self::assertSame('suspend', $itemView->getCoreExit());
    }

    public function testScorm12TerminateCompletesIncompleteStatusWhenCompleteOnLeaveIsEnabled(): void
    {
        $itemView = (new CLpItemView())->setStatus('incomplete');

        $this->applyScorm12Values(
            $itemView,
            [
                'cmi.core.lesson_status' => 'incomplete',
                'cmi.core.exit' => 'suspend',
                'cmi.suspend_data' => '{"v":3,"d":[]}',
            ],
            ['cmi.core.exit', 'cmi.suspend_data'],
            true,
            'terminate',
            true,
        );

        self::assertSame('completed', $itemView->getStatus());
    }

    public function testScorm12TerminateKeepsPartialRiseProgressIncompleteWhenCompleteOnLeaveIsEnabled(): void
    {
        $itemView = (new CLpItemView())->setStatus('incomplete');

        $this->applyScorm12Values(
            $itemView,
            [
                'cmi.core.lesson_status' => 'incomplete',
                'cmi.core.exit' => 'suspend',
                'cmi.suspend_data' => '{"cpv":"3","progress":{"percentComplete":47,"lessons":{}}}',
            ],
            ['cmi.core.exit', 'cmi.suspend_data'],
            true,
            'terminate',
            true,
            ArticulateRiseSuspendDataDecoder::CONTENT_MAKER,
        );

        self::assertSame('incomplete', $itemView->getStatus());
    }

    public function testScorm12TerminateCanCompleteRiseWhenSuspendProgressIsFull(): void
    {
        $itemView = (new CLpItemView())->setStatus('incomplete');

        $this->applyScorm12Values(
            $itemView,
            [
                'cmi.core.lesson_status' => 'incomplete',
                'cmi.core.exit' => 'suspend',
                'cmi.suspend_data' => '{"cpv":"3","progress":{"percentComplete":100,"lessons":{}}}',
            ],
            ['cmi.core.exit', 'cmi.suspend_data'],
            true,
            'terminate',
            true,
            ArticulateRiseSuspendDataDecoder::CONTENT_MAKER,
        );

        self::assertSame('completed', $itemView->getStatus());
    }

    public function testScorm12ExplicitIncompleteSignalIsNotOverriddenEvenWhenCompleteOnLeaveIsEnabled(): void
    {
        $itemView = (new CLpItemView())->setStatus('incomplete');

        $this->applyScorm12Values(
            $itemView,
            [
                'cmi.core.lesson_status' => 'incomplete',
                'cmi.core.exit' => 'suspend',
            ],
            ['cmi.core.lesson_status', 'cmi.core.exit'],
            true,
            'terminate',
            true,
        );

        self::assertSame('incomplete', $itemView->getStatus());
    }

    public function testToolboxTerminateKeepsIncompleteStatusWhenCompleteOnLeaveIsEnabled(): void
    {
        $itemView = (new CLpItemView())->setStatus('incomplete');

        $this->applyScorm12Values(
            $itemView,
            [
                'cmi.core.lesson_status' => 'incomplete',
                'cmi.core.score.raw' => '40',
                'cmi.core.lesson_location' => '1',
                'cmi.suspend_data' => '{"answers":["Manzana","Casa",null,null,null],"finished":false}',
            ],
            ['cmi.core.session_time'],
            true,
            'terminate',
            true,
            '',
            'toolbox',
        );

        self::assertSame('incomplete', $itemView->getStatus());
        self::assertSame(40.0, $itemView->getScore());
        self::assertSame('1', $itemView->getLessonLocation());
        self::assertSame(
            '{"answers":["Manzana","Casa",null,null,null],"finished":false}',
            $itemView->getSuspendData(),
        );
    }

    public function testToolboxInternalScormTerminateKeepsIncompleteStatusWhenCompleteOnLeaveIsEnabled(): void
    {
        $itemView = (new CLpItemView())->setStatus('incomplete');

        $this->applyScorm12Values(
            $itemView,
            [
                'cmi.core.lesson_status' => 'incomplete',
                'cmi.core.score.raw' => '40',
                'cmi.core.lesson_location' => '1',
                'cmi.suspend_data' => '{"answers":["Manzana","Casa",null,null,null],"finished":false}',
            ],
            ['cmi.core.session_time'],
            true,
            'terminate',
            true,
            'Toolbox',
        );

        self::assertSame('incomplete', $itemView->getStatus());
    }

    public function testScorm12ExplicitCompletedStatusStillCompletes(): void
    {
        $itemView = (new CLpItemView())->setStatus('incomplete');

        $this->applyScorm12Values(
            $itemView,
            [
                'cmi.core.lesson_status' => 'completed',
                'cmi.core.exit' => '',
            ],
            ['cmi.core.lesson_status'],
            true,
            'terminate',
            false,
        );

        self::assertSame('completed', $itemView->getStatus());
    }

    public function testScorm12TerminateWithoutAnyStatusStillUsesLegacyCompletionFallback(): void
    {
        $itemView = new CLpItemView();

        $this->applyScorm12Values(
            $itemView,
            [],
            [],
            true,
            'terminate',
            false,
        );

        self::assertSame('completed', $itemView->getStatus());
    }

    /**
     * Many SCOs set "incomplete" again as soon as they start. With a single attempt allowed, reopening
     * a finished SCO resumes that attempt: it must stay completed, or the learning path progress falls
     * back to 0% as soon as the learner looks at it again.
     */
    public function testReopeningAFinishedScoDoesNotMakeItIncompleteAgain(): void
    {
        $itemView = (new CLpItemView())->setStatus('completed')->setTotalTime(600);

        $this->applyScorm12Values(
            $itemView,
            [
                'cmi.core.lesson_status' => 'incomplete',
                'cmi.core.session_time' => '00:00:30',
            ],
            ['cmi.core.lesson_status', 'cmi.core.session_time'],
            false,
            'commit',
            false,
        );

        self::assertSame('completed', $itemView->getStatus());
        self::assertSame(600, $itemView->getTotalTime());
    }

    public function testAFinishedScoStillMovesBetweenFinishedStatuses(): void
    {
        $itemView = (new CLpItemView())->setStatus('completed');

        $this->applyScorm12Values(
            $itemView,
            ['cmi.core.lesson_status' => 'passed'],
            ['cmi.core.lesson_status'],
            false,
            'commit',
            false,
        );

        self::assertSame('passed', $itemView->getStatus());
    }

    /**
     * When the learning path allows several attempts, the SCO's own status is followed.
     */
    public function testAFinishedScoCanBecomeIncompleteWhenSeveralAttemptsAreAllowed(): void
    {
        $itemView = (new CLpItemView())->setStatus('completed');

        $this->applyScorm12Values(
            $itemView,
            ['cmi.core.lesson_status' => 'incomplete'],
            ['cmi.core.lesson_status'],
            false,
            'commit',
            false,
            preventReinit: false,
        );

        self::assertSame('incomplete', $itemView->getStatus());
    }

    /**
     * @param array<string, string> $values
     * @param array<int, string>    $changedKeys
     */
    private function applyScorm12Values(
        CLpItemView $itemView,
        array $values,
        array $changedKeys,
        bool $terminated,
        string $reason,
        bool $completeOnLeaveWhenIncomplete,
        string $contentMaker = '',
        string $itemType = '',
        bool $preventReinit = true,
    ): void {
        $settingsManager = $this->createStub(SettingsManager::class);
        $settingsManager
            ->method('getSetting')
            ->willReturn($completeOnLeaveWhenIncomplete ? 'true' : 'false')
        ;

        $manager = new ScormRuntimeManager(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(AssetRepository::class),
            new ScormManifestParser(),
            new ArticulateRiseSuspendDataDecoder(),
            $settingsManager,
            $this->createStub(UrlGeneratorInterface::class),
            $this->createStub(ExtraFieldRepository::class),
            $this->createStub(ExtraFieldValuesRepository::class),
        );
        $user = (new ReflectionClass(User::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod(ScormRuntimeManager::class, 'applyCommonValues');

        $method->invoke(
            $manager,
            (new CLp())->setContentMaker($contentMaker)->setPreventReinit($preventReinit),
            (new CLpItem())->setItemType($itemType),
            $itemView,
            $user,
            ScormRuntimeManager::VERSION_12,
            $values,
            $changedKeys,
            $terminated,
            $reason,
        );
    }
}
