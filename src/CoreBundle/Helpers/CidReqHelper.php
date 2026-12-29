<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\EventListener\CidReqListener;
use Chamilo\CourseBundle\Entity\CGroup;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * @see CidReqListener::onKernelRequest()
 */
class CidReqHelper
{
    /**
     * Request attribute holding the id of the course CidReqListener resolved for THIS request.
     *
     * The session copy of the course id is not reliable inside the request that set it: the session is not locked, so a
     * concurrent request that loaded the session earlier can overwrite it after this request saved it, and this request
     * then reloads that stale copy when it reads the session again (session_write_close() followed by a later access).
     * Readers of the course of the current request must therefore take it from the request first.
     */
    public const COURSE_ID_ATTRIBUTE = '_chamilo_course_id';

    /**
     * Request attributes holding the session/group id CidReqListener authorized for THIS request,
     * 0 when there is none. Same reliability reasoning as COURSE_ID_ATTRIBUTE: the PHP session is
     * not locked, so getSessionId()/getGroupId() must prefer these over the session-stored 'sid'/
     * 'gid', which a concurrent request can overwrite between this request setting them and a
     * later read reloading a stale copy.
     */
    public const SESSION_ID_ATTRIBUTE = '_chamilo_session_id';
    public const GROUP_ID_ATTRIBUTE = '_chamilo_group_id';

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly EntityManagerInterface $em,
    ) {}

    private function getRequest(): ?Request
    {
        return $this->requestStack->getCurrentRequest();
    }

    private function getSessionHandler(): ?SessionInterface
    {
        $request = $this->getRequest();

        return true === $request?->hasSession() ? $request->getSession() : null;
    }

    /**
     * Whether the request works in a course, a session or a group.
     */
    public function hasContext(): bool
    {
        return (int) $this->getCourseId() > 0 || (int) $this->getSessionId() > 0 || (int) $this->getGroupId() > 0;
    }

    public function getSessionId(): ?int
    {
        $fromRequest = $this->getRequest()?->attributes->get(self::SESSION_ID_ATTRIBUTE);
        if (null !== $fromRequest) {
            return (int) $fromRequest;
        }

        $session = $this->getSessionHandler();

        return $session?->get('sid');
    }

    public function getSessionEntity(): ?Session
    {
        $session = $this->getSessionHandler();

        return $session?->get('session');
    }

    public function getCourseId(): mixed
    {
        $fromRequest = $this->getRequest()?->attributes->get(self::COURSE_ID_ATTRIBUTE);
        if (null !== $fromRequest) {
            return $fromRequest;
        }

        $session = $this->getSessionHandler();

        return $session?->get('cid');
    }

    public function getCourseEntity(): ?Course
    {
        $session = $this->getSessionHandler();

        return $session?->get('course');
    }

    public function getGroupId(): ?int
    {
        $fromRequest = $this->getRequest()?->attributes->get(self::GROUP_ID_ATTRIBUTE);
        if (null !== $fromRequest) {
            return (int) $fromRequest;
        }

        $session = $this->getSessionHandler();

        return $session?->get('gid');
    }

    public function getGroupEntity(): ?CGroup
    {
        return $this->getSessionHandler()?->get('group');
    }

    public function getDoctrineCourseEntity(): ?Course
    {
        $courseId = $this->getCourseId();
        if (empty($courseId)) {
            return null;
        }

        return $this->em->getRepository(Course::class)->find((int) $courseId);
    }

    /**
     * Same as getDoctrineCourseEntity() for the callers that cannot work without a course.
     *
     * The listener resolved the course from the incoming cid, answered 404 when it did not
     * exist and denied the request when the user may not view it, so the only case left
     * here is a request that carried no course context at all.
     */
    public function requireDoctrineCourseEntity(): Course
    {
        return $this->getDoctrineCourseEntity()
            ?? throw new BadRequestHttpException('A valid course id is required.');
    }

    public function getDoctrineGroupEntity(): ?CGroup
    {
        $groupId = $this->getGroupId();
        if (empty($groupId)) {
            return null;
        }

        return $this->em->getRepository(CGroup::class)->find((int) $groupId);
    }

    public function getDoctrineSessionEntity(): ?Session
    {
        $sessionId = $this->getSessionId();
        if (empty($sessionId)) {
            return null;
        }

        return $this->em->getRepository(Session::class)->find((int) $sessionId);
    }
}
