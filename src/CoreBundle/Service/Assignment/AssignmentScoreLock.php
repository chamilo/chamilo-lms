<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Assignment;

use Chamilo\CoreBundle\Settings\SettingsManager;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * With work.block_assignment_score_edition, only an administrator changes the score or the correction of a submission
 * that already has a score.
 */
final readonly class AssignmentScoreLock
{
    public function __construct(
        private SettingsManager $settingsManager,
        private Security $security,
    ) {}

    /**
     * @param float $currentScore the score of the submission before the change
     */
    public function isLocked(float $currentScore): bool
    {
        return 0.0 !== $currentScore
            && 'true' === $this->settingsManager->getSetting('work.block_assignment_score_edition', true)
            && !$this->security->isGranted('ROLE_ADMIN');
    }
}
