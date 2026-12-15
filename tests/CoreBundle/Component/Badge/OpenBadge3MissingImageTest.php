<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\Tests\CoreBundle\Component\Badge;

use Chamilo\CoreBundle\Entity\Asset;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Service\Badge\OpenBadge3IssuerService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class OpenBadge3MissingImageTest extends TestCase
{
    public function testMissingCustomImageIsNotSilentlyReplaced(): void
    {
        $asset = new Asset();
        $skill = $this->createStub(Skill::class);
        $skill->method('hasAsset')->willReturn(true);
        $skill->method('getAsset')->willReturn($asset);
        $user = $this->createStub(User::class);
        $user->method('getEmail')->willReturn('learner@example.org');
        $assignment = $this->createStub(SkillRelUser::class);
        $assignment->method('getSkill')->willReturn($skill);
        $assignment->method('getUser')->willReturn($user);
        $assets = $this->createMock(AssetRepository::class);
        $assets->expects(self::once())->method('getAssetContent')->with($asset)->willReturn('');
        $service = new OpenBadge3IssuerService($this->createStub(EntityManagerInterface::class), $assets, '/tmp/project');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The badge image is unavailable. Restore the skill image before issuing a credential.');
        $service->approval($assignment);
    }
}
