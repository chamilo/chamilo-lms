<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\Gradebook;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Chamilo\CoreBundle\ApiResource\Gradebook\GradebookLearnerSummary;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\Gradebook\GradebookLearnerGradesHelper;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Reads the scores of the whole group, so the page asks for it after its own list.
 *
 * @implements ProviderInterface<GradebookLearnerSummary>
 */
final readonly class GradebookLearnerSummaryProvider implements ProviderInterface
{
    public function __construct(
        private RequestStack $requestStack,
        private GradebookContextResolver $contextResolver,
        private GradebookLearnerGradesHelper $learnerGradesHelper,
    ) {}

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): GradebookLearnerSummary
    {
        $request = $this->requestStack->getCurrentRequest();
        if (!$request instanceof Request) {
            throw new BadRequestHttpException('The current request is required.');
        }

        $summary = new GradebookLearnerSummary();
        $resolved = $this->contextResolver->resolve($request);
        $userId = (int) $resolved->user->getId();
        $studentIds = array_map(
            static fn (User $student): int => (int) $student->getId(),
            $this->contextResolver->getStudents($resolved->course, $resolved->session),
        );
        $hideGraph = $this->contextResolver->isSettingEnabled('gradebook.gradebook_hide_graph');
        if ($resolved->canManage
            || !$resolved->rootCategory instanceof GradebookCategory
            || !\in_array($userId, $studentIds, true)
            || $this->contextResolver->isSettingEnabled('gradebook.gradebook_hide_table')
            || ($hideGraph && !$this->contextResolver->isSettingEnabled('gradebook.gradebook_detailed_admin_view'))
        ) {
            return $summary;
        }

        $grades = $this->learnerGradesHelper->build($resolved, $request->query->getInt('categoryId'), [$userId])[0];
        $summary->chart = $hideGraph ? null : $grades->chart;
        $summary->totalStats = $grades->total['stats'];

        return $summary;
    }
}
