<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\Session;

use Chamilo\CoreBundle\Entity\Asset;
use Chamilo\CoreBundle\Entity\SequenceResource;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\SessionCategory;
use Chamilo\CoreBundle\Event\AbstractEvent;
use Chamilo\CoreBundle\Event\Events;
use Chamilo\CoreBundle\Event\SessionDeletedEvent;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Repository\SequenceResourceRepository;
use Chamilo\CoreBundle\Repository\SessionRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Event;
use ExtraFieldValue;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Creates and deletes the sessions, and changes what does not depend on their users.
 *
 * It does not check who asks for it: that is up to the caller.
 */
final class SessionWriter
{
    private const array DATE_FORMATS = ['Y-m-d H:i', 'Y-m-d H:i:s'];

    /**
     * What is not deleted with the session because nothing relates it to its table.
     */
    private const array SESSION_TABLES = [
        'track_e_lastaccess',
        'track_e_default',
        'track_e_exercise_confirmation',
        'track_e_links',
        'track_e_online',
        'track_e_attempt_qualify',
        'track_e_access_complete',
        'track_e_uploads',
        'track_e_course_access',
        'track_e_access',
        'c_dropbox_file',
        'c_forum_thread_qualify_log',
        'c_dropbox_post',
        'c_survey_answer',
        'c_wiki_mailcue',
        'c_dropbox_category',
        'skill_rel_item',
        'scheduled_announcements',
        'sequence_row_entity',
        'usergroup_rel_session',
        'session_rel_course',
        'session_rel_course_rel_user',
        'session_rel_user',
        'access_url_rel_session',
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SessionRepository $sessionRepository,
        private readonly UserRepository $userRepository,
        private readonly AssetRepository $assetRepository,
        private readonly SequenceResourceRepository $sequenceResourceRepository,
        private readonly UserHelper $userHelper,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly SettingsManager $settingsManager,
        private readonly TranslatorInterface $translator,
        private readonly EventDispatcherInterface $eventDispatcher,
    ) {}

    /**
     * Creates the session in the current URL.
     *
     * @throws SessionRefusedException when the platform does not accept the session
     */
    public function create(NewSession $data): Session
    {
        $this->checkHostingLimit();
        $title = trim($data->title);
        if ('' === $title) {
            throw $this->refuse('A title is required');
        }
        $this->checkDates($data);

        $session = (new Session())
            ->setTitle($this->getFreeTitle($title, $data->renumber))
            ->setVisibility($data->visibility)
            ->setStatus($data->status)
            ->setShowDescription($data->showDescription)
            ->setSendSubscriptionNotification($data->sendSubscriptionNotification)
            ->setNotifyBoss($data->notifyBoss)
            ->setParentId($data->parentId)
            ->setDaysToReinscription($data->daysToReinscription)
            ->setLastRepetition($data->lastRepetition)
            ->setDaysToNewRepetition($data->daysToNewRepetition)
            ->setValidityInDays($data->validityInDays)
        ;
        if (null !== $data->description) {
            $session->setDescription($data->description);
        }
        if ($data->categoryId > 0) {
            $session->setCategory($this->entityManager->find(SessionCategory::class, $data->categoryId));
        }
        $this->setDates($session, $data);
        foreach ($data->coachIds as $coachId) {
            $coach = $this->userRepository->find($coachId);
            if (null !== $coach) {
                $session->addGeneralCoach($coach);
            }
        }
        $administrator = $this->userRepository->find($data->adminId ?: $this->userHelper->getCurrentId());
        if (null !== $administrator) {
            $session->addSessionAdmin($administrator);
        }
        $this->entityManager->persist($session);
        $this->entityManager->flush();

        $sessionId = (int) $session->getId();
        (new ExtraFieldValue('session'))->saveFieldValues(['item_id' => $sessionId] + $data->extraFields);
        Event::addEvent(LOG_SESSION_CREATE, LOG_SESSION_ID, $sessionId, null, $this->userHelper->getCurrentId());

        return $session;
    }

    /**
     * @param array{name: string, tmp_name: string} $file uploaded file, as PHP describes it
     */
    public function setPicture(Session $session, array $file, string $crop = ''): void
    {
        $asset = (new Asset())->setCategory(Asset::SESSION)->setTitle($file['name']);
        if ('' !== $crop) {
            $asset->setCrop($crop);
        }
        $session->setImage($this->assetRepository->createFromRequest($asset, $file));
        $this->sessionRepository->update($session);
    }

    public function deletePicture(Session $session): void
    {
        $picture = $session->getImage();
        if (null !== $picture) {
            $this->entityManager->remove($picture);
            $this->entityManager->flush();
        }
    }

    /**
     * Deletes the session with what its users did in it.
     *
     * @throws SessionRefusedException when a sequence needs the session
     */
    public function delete(Session $session): void
    {
        $sessionId = (int) $session->getId();
        if (null !== $this->sequenceResourceRepository->findRequirementForResource($sessionId, SequenceResource::SESSION_TYPE)) {
            throw $this->refuse('There is a sequence resource linked to this session. You must delete this link first.');
        }

        $this->eventDispatcher->dispatch(
            new SessionDeletedEvent(['session' => $session], AbstractEvent::TYPE_PRE),
            Events::SESSION_DELETED
        );

        $title = $session->getTitle();
        $this->deletePicture($session);
        $this->entityManager->remove($session);
        $this->entityManager->flush();

        $connection = $this->entityManager->getConnection();
        foreach (self::SESSION_TABLES as $table) {
            $connection->delete($table, ['session_id' => $sessionId]);
        }
        $connection->update('ticket_ticket', ['session_id' => null], ['session_id' => $sessionId]);
        (new ExtraFieldValue('session'))->deleteValuesByItem($sessionId);

        Event::addEvent(LOG_SESSION_DELETE, LOG_SESSION_ID, $title.' - id:'.$sessionId, null, $this->userHelper->getCurrentId());
    }

    /**
     * Exchanges the course with the previous one of the session, or with the next one.
     *
     * @return bool false when the course is not in the session or has no other one on that side
     */
    public function moveCourse(int $sessionId, int $courseId, bool $up): bool
    {
        $connection = $this->entityManager->getConnection();
        $courseIds = array_map('intval', $connection->createQueryBuilder()
            ->select('c_id')
            ->from('session_rel_course')
            ->where('session_id = :session')
            ->setParameter('session', $sessionId)
            ->orderBy('position')
            ->addOrderBy('id')
            ->executeQuery()
            ->fetchFirstColumn());

        $position = array_search($courseId, $courseIds, true);
        $newPosition = false === $position ? -1 : $position + ($up ? -1 : 1);
        $isMoved = isset($courseIds[$newPosition]);
        if ($isMoved) {
            [$courseIds[$position], $courseIds[$newPosition]] = [$courseIds[$newPosition], $courseId];
        }
        // All of them: the positions may be repeated, for instance when the courses have never been sorted.
        foreach ($courseIds as $index => $id) {
            $connection->update('session_rel_course', ['position' => $index], ['session_id' => $sessionId, 'c_id' => $id]);
        }

        return $isMoved;
    }

    /**
     * @return bool false when the value was not saved, for instance when there is no such field
     */
    public function saveExtraField(int $sessionId, string $variable, mixed $value): bool
    {
        return (bool) (new ExtraFieldValue('session'))->save([
            'item_id' => $sessionId,
            'variable' => $variable,
            'field_value' => $value,
        ]);
    }

    private function refuse(string $message): SessionRefusedException
    {
        return new SessionRefusedException($this->translator->trans($message));
    }

    private function checkHostingLimit(): void
    {
        $maxSessions = (int) get_hosting_limit($this->accessUrlHelper->getCurrentId(), 'sessions');
        if ($maxSessions > 0 && $this->sessionRepository->count([]) >= $maxSessions) {
            api_warn_hosting_contact('hosting_limit_sessions');

            throw $this->refuse('The number of sessions limit for this portal has been reached');
        }
    }

    private function checkDates(NewSession $data): void
    {
        if (!$this->isValidDate($data->startDate)) {
            throw $this->refuse('Invalid start date was given.');
        }
        if (!$this->isValidDate($data->endDate)) {
            throw $this->refuse('Invalid end date was given.');
        }
        if (!empty($data->startDate) && !empty($data->endDate) && $data->startDate >= $data->endDate) {
            throw $this->refuse('The first date should be before the end date');
        }
    }

    private function isValidDate(?string $date): bool
    {
        if (empty($date)) {
            return true;
        }
        foreach (self::DATE_FORMATS as $format) {
            $parsed = DateTimeImmutable::createFromFormat($format, $date);
            if (false !== $parsed && $parsed->format($format) === $date) {
                return true;
            }
        }

        return false;
    }

    private function getFreeTitle(string $title, bool $renumber): string
    {
        if (0 === $this->sessionRepository->count(['title' => $title])) {
            return $title;
        }
        if ($renumber) {
            $similar = (int) $this->sessionRepository->createQueryBuilder('s')
                ->select('COUNT(s.id)')
                ->where('s.title LIKE :prefix')
                ->setParameter('prefix', $title.'%')
                ->getQuery()
                ->getSingleScalarResult()
            ;
            $title .= '_'.($similar + 1);
            if (0 === $this->sessionRepository->count(['title' => $title])) {
                return $title;
            }
        }

        throw $this->refuse('Session title already exists');
    }

    private function setDates(Session $session, NewSession $data): void
    {
        if ($data->duration > 0) {
            // The first access of each user says his dates.
            $session
                ->setDuration($data->duration)
                ->setAccessStartDate(null)
                ->setAccessEndDate(null)
                ->setDisplayStartDate(null)
                ->setDisplayEndDate(null)
                ->setCoachAccessStartDate(null)
                ->setCoachAccessEndDate(null)
            ;

            return;
        }

        $toUtc = static fn (?string $date) => DateTimeHelper::localToUtc($date);
        $session
            ->setAccessStartDate($toUtc($data->startDate))
            ->setAccessEndDate($toUtc($data->endDate))
            ->setDisplayStartDate($toUtc($data->displayStartDate))
            ->setDisplayEndDate($toUtc($data->displayEndDate))
            ->setCoachAccessStartDate($toUtc(
                $data->coachStartDate ?: $this->shift($data->startDate, 'session.session_days_before_coach_access', '-')
            ))
            ->setCoachAccessEndDate($toUtc(
                $data->coachEndDate ?: $this->shift($data->endDate, 'session.session_days_after_coach_access', '+')
            ))
        ;
    }

    /**
     * The date moved by the days of the setting, or null without a date or without days.
     */
    private function shift(?string $date, string $setting, string $sign): ?string
    {
        $days = (int) $this->settingsManager->getSetting($setting, true);
        if (empty($date) || $days <= 0) {
            return null;
        }

        return (new DateTimeImmutable($date))->modify($sign.$days.' days')->format('Y-m-d H:i:s');
    }
}
