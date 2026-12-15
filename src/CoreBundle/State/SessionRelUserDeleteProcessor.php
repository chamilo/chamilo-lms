<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Removes a coach from a session.
 *
 * Only the coach relations can be removed here: a learner's subscription also counts in the courses of the
 * session and an HR manager or session administrator has their own pages, so those keep their dedicated
 * tools. A course coach loses the courses they coach in this session as well, so that no course coaching is
 * left without the session relation it goes with (SessionRepository::addUserInCourse() creates both).
 *
 * In a multi-URL installation the session must belong to the current URL, as for the learner enrollment
 * endpoints (SessionStudentsController): an administrator of one portal does not change another's sessions.
 *
 * @implements ProcessorInterface<SessionRelUser, mixed>
 */
final readonly class SessionRelUserDeleteProcessor implements ProcessorInterface
{
    private const array REMOVABLE_RELATION_TYPES = [Session::COURSE_COACH, Session::GENERAL_COACH];

    public function __construct(
        #[Autowire(service: 'api_platform.doctrine.orm.state.remove_processor')]
        private ProcessorInterface $removeProcessor,
        private EntityManagerInterface $entityManager,
        private AccessUrlHelper $accessUrlHelper,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if (!$data instanceof SessionRelUser) {
            return $this->removeProcessor->process($data, $operation, $uriVariables, $context);
        }

        $session = $data->getSession();

        if (null === $session || !$this->sessionBelongsToCurrentUrl($session)) {
            throw new NotFoundHttpException('Not found');
        }

        if (!\in_array($data->getRelationType(), self::REMOVABLE_RELATION_TYPES, true)) {
            throw new UnprocessableEntityHttpException('Only a course coach or a general coach can be removed from a session here.');
        }

        if (Session::COURSE_COACH === $data->getRelationType()) {
            $this->entityManager
                ->createQuery(
                    'DELETE FROM '.SessionRelCourseRelUser::class.' srcru
                    WHERE srcru.session = :session AND srcru.user = :user AND srcru.status = :status'
                )
                ->setParameter('session', (int) $session->getId())
                ->setParameter('user', (int) $data->getUser()->getId())
                ->setParameter('status', Session::COURSE_COACH)
                ->execute()
            ;
        }

        return $this->removeProcessor->process($data, $operation, $uriVariables, $context);
    }

    private function sessionBelongsToCurrentUrl(Session $session): bool
    {
        if (!$this->accessUrlHelper->isMultiple()) {
            return true;
        }

        $currentUrlId = (int) $this->accessUrlHelper->getCurrent()->getId();

        foreach ($session->getUrls() as $relation) {
            if ((int) $relation->getUrl()->getId() === $currentUrlId) {
                return true;
            }
        }

        return false;
    }
}
