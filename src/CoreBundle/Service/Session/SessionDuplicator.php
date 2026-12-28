<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Session;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Repository\SessionRelCourseRelUserRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Service\Enrollment\SessionSubscriptionWriter;
use Chamilo\CourseBundle\Component\CourseCopy\CourseBuilder;
use Chamilo\CourseBundle\Component\CourseCopy\CourseRestorer;
use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use ExtraFieldValue;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

/**
 * Copies a session. Its students are not copied.
 *
 * It does not check who asks for it: that is up to the caller.
 */
final readonly class SessionDuplicator
{
    private const string DATE_FORMAT = 'Y-m-d H:i:s';
    private const int DEFAULT_LENGTH = 30 * 24 * 3600;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private SessionRepository $sessionRepository,
        private SessionRelCourseRelUserRepository $courseUserRepository,
        private SessionWriter $sessionWriter,
        private SessionCourseAdder $courseAdder,
        private SessionSubscriptionWriter $subscriptions,
        private AccessUrlHelper $accessUrlHelper,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {}

    /**
     * Copies the session with its general coaches and its courses.
     *
     * With $withStaff or $withContent it can clear the entity manager: load again the entities needed after it.
     *
     * @param bool $withStaff   true to copy the tutors of the courses and the human resources managers too
     * @param bool $withContent true to copy what the courses only have in the session
     *
     * @return int id of the copy
     *
     * @throws SessionRefusedException when the platform does not accept the copy
     */
    public function duplicate(Session $session, bool $withStaff = false, bool $withContent = false): int
    {
        $sessionId = (int) $session->getId();
        $courseCodes = $this->getCourseCodes($sessionId);
        $copyId = (int) $this->createEmptyCopy($session)->getId();
        $this->courseAdder->add($copyId, array_keys($courseCodes));

        if ($withContent) {
            foreach ($courseCodes as $courseId => $courseCode) {
                $this->copyContent($courseId, $courseCode, $sessionId, $copyId);
            }
        }
        if ($withStaff) {
            foreach (array_keys($courseCodes) as $courseId) {
                foreach ($this->courseUserRepository->getUserIds($sessionId, $courseId, Session::COURSE_COACH) as $coachId) {
                    $this->subscriptions->assignCourseCoach($coachId, $courseId, $copyId);
                }
            }
            $this->copyHumanResourcesManagers($sessionId, $copyId);
        }

        return $copyId;
    }

    /**
     * Copies the session with its general coaches, without courses. The dates that are in the past start now, and
     * end one month later.
     *
     * @throws SessionRefusedException when the platform does not accept the copy
     */
    public function createEmptyCopy(Session $session): Session
    {
        [$startDate, $endDate] = $this->getDates($session->getAccessStartDate(), $session->getAccessEndDate());
        [$displayStartDate, $displayEndDate] = $this->getDates($session->getDisplayStartDate(), $session->getDisplayEndDate());
        [$coachStartDate, $coachEndDate] = $this->getDates($session->getCoachAccessStartDate(), $session->getCoachAccessEndDate());

        $extraFields = [];
        foreach ((new ExtraFieldValue('session'))->getAllValuesByItem($session->getId()) ?: [] as $value) {
            $name = 'extra_'.$value['variable'];
            $extraFields[$name][$name] = $value['value'];
        }

        $copy = $this->sessionWriter->create(new NewSession(
            $session->getTitle().' '.$this->translator->trans('Copy'),
            $startDate,
            $endDate,
            $displayStartDate,
            $displayEndDate,
            $coachStartDate,
            $coachEndDate,
            duration: (int) $session->getDuration(),
            renumber: true,
            coachIds: $session->getGeneralCoaches()->map(static fn (User $coach): int => (int) $coach->getId())->getValues(),
            categoryId: (int) $session->getCategory()?->getId(),
            visibility: $session->getVisibility(),
            description: $session->getDescription(),
            showDescription: (bool) $session->getShowDescription(),
            extraFields: $extraFields,
        ));

        $copy
            ->setSubscriptionRequestMode($session->getSubscriptionRequestMode())
            ->setSeats($session->getSeats())
            ->setTeachingHours($session->getTeachingHours())
            ->setCost($session->getCost())
            ->setSubscriptionTerms($session->getSubscriptionTerms())
            ->setInductionSession($session->getInductionSession())
        ;
        $this->entityManager->flush();

        return $copy;
    }

    public function copyHumanResourcesManagers(int $sessionId, int $copyId): void
    {
        $session = $this->sessionRepository->find($sessionId);
        $copy = $this->sessionRepository->find($copyId);
        $url = $this->accessUrlHelper->getCurrent();
        if (null === $session || null === $copy || null === $url) {
            return;
        }

        $managers = array_filter(
            $this->sessionRepository->getUsersByAccessUrl($session, $url, [Session::HRM]),
            static fn (SessionRelUser $relation): bool => User::SOFT_DELETED !== $relation->getUser()->getActive()
        );
        if ([] === $managers) {
            return;
        }

        foreach ($managers as $relation) {
            $copy->addUserInSession(Session::HRM, $relation->getUser());
        }
        $copy->setNbrUsers($copy->getUsers()->count());
        $this->entityManager->flush();
    }

    /**
     * @return array{string, string} in the time zone of the current user, as NewSession wants them
     */
    private function getDates(?DateTimeInterface $start, ?DateTimeInterface $end): array
    {
        // The dates of the sessions are in UTC.
        $now = gmdate(self::DATE_FORMAT);
        $startDate = max($now, (string) $start?->format(self::DATE_FORMAT));
        $endDate = (string) $end?->format(self::DATE_FORMAT);
        if ($endDate < $now) {
            $endDate = gmdate(self::DATE_FORMAT, strtotime($startDate.' UTC') + self::DEFAULT_LENGTH);
        }

        return [DateTimeHelper::localTimeYmdHis($startDate), DateTimeHelper::localTimeYmdHis($endDate)];
    }

    /**
     * @return array<int, string> by id of the course
     */
    private function getCourseCodes(int $sessionId): array
    {
        $rows = $this->entityManager->createQueryBuilder()
            ->select('c.id', 'c.code')
            ->from(SessionRelCourse::class, 'sc')
            ->innerJoin(Course::class, 'c', 'WITH', 'sc.course = c')
            ->where('sc.session = :session')
            ->setParameter('session', $sessionId)
            ->orderBy('sc.position')
            ->addOrderBy('sc.id')
            ->getQuery()
            ->getArrayResult()
        ;

        return array_column($rows, 'code', 'id');
    }

    /**
     * An error is only logged: the copy of the session already exists.
     */
    private function copyContent(int $courseId, string $courseCode, int $sessionId, int $copyId): void
    {
        try {
            $snapshot = (new CourseBuilder('', api_get_course_info_by_id($courseId)))->build($sessionId, $courseCode);
            $restorer = new CourseRestorer($snapshot);
            $restorer->isCopy = true;
            $restorer->copySessionContent = true;
            $restorer->restore($courseCode, $copyId, true);
        } catch (Throwable $exception) {
            $this->logger->error('Unable to copy the content of the course into the copy of the session.', [
                'courseId' => $courseId,
                'sessionId' => $sessionId,
                'copyId' => $copyId,
                'exception' => $exception,
            ]);
        }
    }
}
