<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\Exercise;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Chamilo\CoreBundle\ApiResource\Exercise\ExerciseGlobalReport;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Read-only data provider for the migrated exercise global report selector.
 *
 * The legacy report is course-scoped but is launched from the global reports
 * catalog. The Vue screen therefore lets the platform admin choose a course
 * before downloading the CSV.
 *
 * @implements ProviderInterface<ExerciseGlobalReport>
 */
final readonly class ExerciseGlobalReportProvider implements ProviderInterface
{
    public function __construct(
        private CidReqHelper $cidReqHelper,
        private Connection $connection,
        private Security $security,
        private UserHelper $userHelper,
    ) {}

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ExerciseGlobalReport
    {
        $this->assertAccessAllowed();

        // API Platform gives a ParameterNotFound object when the parameter is not in the URL.
        $legacyCourseId = $operation->getParameters()?->get('courseId')?->getValue();
        $selectedCourseId = max(
            0,
            (int) ($this->cidReqHelper->getCourseId() ?? (is_numeric($legacyCourseId) ? $legacyCourseId : 0))
        );
        $data = new ExerciseGlobalReport();
        $data->courseOptions = $this->getCourseOptions();
        $data->selectedCourseId = $selectedCourseId;
        $data->canExport = true;
        $data->actionUrls = [
            'exportCsv' => $selectedCourseId > 0
                ? '/api/exercise/global-report/export.csv?cid='.$selectedCourseId
                : '',
        ];

        return $data;
    }

    private function assertAccessAllowed(): void
    {
        if ($this->security->isGranted('ROLE_ADMIN')) {
            return;
        }

        if ($this->userHelper->isPlatformAdmin()) {
            return;
        }

        throw new AccessDeniedHttpException('You are not allowed to access the exercise global report.');
    }

    /**
     * @return array<int, array<string, int|string>>
     */
    private function getCourseOptions(): array
    {
        $rows = $this->connection->executeQuery(
            'SELECT id, code, title FROM course ORDER BY title ASC, code ASC'
        )->fetchAllAssociative();

        $options = [];
        foreach ($rows as $row) {
            $courseId = (int) ($row['id'] ?? 0);
            if ($courseId <= 0) {
                continue;
            }

            $title = trim((string) ($row['title'] ?? ''));
            $code = trim((string) ($row['code'] ?? ''));
            $label = $title;
            if ('' !== $code) {
                $label = '' !== $label ? \sprintf('%s (%s)', $label, $code) : $code;
            }

            $options[] = [
                'label' => $label,
                'value' => $courseId,
            ];
        }

        return $options;
    }
}
