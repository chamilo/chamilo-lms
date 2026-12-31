<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CourseBundle\Entity\CToolIntro;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

use const COURSEMANAGERLOWSECURITY;

/**
 * Guards the introductions written through the API: the role check only looks at the course of the request, so
 * the course tool of the introduction has to belong to that course, and to the session for a session coach.
 *
 * @implements ProcessorInterface<CToolIntro, CToolIntro>
 */
final readonly class CToolIntroStateProcessor implements ProcessorInterface
{
    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.persist_processor')]
        private ProcessorInterface $persistProcessor,
        private CidReqHelper $cidReqHelper,
        private Security $security,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        \assert($data instanceof CToolIntro);

        // The entity already carries the requested course tool; the previous one is the introduction being changed.
        $this->assertToolOfCurrentContext($data);
        $previous = $context['previous_data'] ?? null;
        if ($previous instanceof CToolIntro) {
            $this->assertToolOfCurrentContext($previous);
        }

        $data->setIntroText((string) \Security::remove_XSS($data->getIntroText(), COURSEMANAGERLOWSECURITY));

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }

    private function assertToolOfCurrentContext(CToolIntro $intro): void
    {
        if ($this->security->isGranted('ROLE_ADMIN')) {
            return;
        }

        $tool = $intro->getCourseTool();
        $courseId = $this->cidReqHelper->getDoctrineCourseEntity()?->getId();

        if (null === $courseId || $tool->getCourse()->getId() !== $courseId
            || (!$this->security->isGranted('ROLE_CURRENT_COURSE_TEACHER')
                && $tool->getSession()?->getId() !== $this->cidReqHelper->getDoctrineSessionEntity()?->getId())
        ) {
            throw new AccessDeniedHttpException('This introduction does not belong to the current course.');
        }
    }
}
