<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Language;
use Chamilo\CoreBundle\Entity\ResourceLink;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Event\AssignmentCreatedEvent;
use Chamilo\CoreBundle\Event\Events;
use Chamilo\CoreBundle\Service\Assignment\AssignmentExtraFields;
use Chamilo\CoreBundle\Service\Assignment\AssignmentGroupCategoryResolver;
use Chamilo\CoreBundle\Service\Assignment\AssignmentScoreLock;
use Chamilo\CoreBundle\Service\Assignment\AssignmentSkills;
use Chamilo\CoreBundle\Service\Gradebook\GradebookLinkManager;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CoreBundle\State\CourseGroup\CourseGroupManager;
use Chamilo\CoreBundle\State\Gradebook\GradebookLinkResourceResolver;
use Chamilo\CourseBundle\Entity\CAssignment;
use Chamilo\CourseBundle\Entity\CAssignmentSettings;
use Chamilo\CourseBundle\Entity\CCalendarEvent;
use Chamilo\CourseBundle\Entity\CGroup;
use Chamilo\CourseBundle\Repository\CAssignmentFollowRepository;
use Chamilo\CourseBundle\Settings\SettingsCourseManager;
use DateTime;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

use const COURSEMANAGERLOWSECURITY;

/**
 * @implements ProcessorInterface<CAssignment, CAssignment>
 */
final class CAssignmentPostStateProcessor implements ProcessorInterface
{
    public function __construct(
        private readonly ProcessorInterface $persistProcessor,
        private readonly EntityManagerInterface $entityManager,
        private readonly TranslatorInterface $translator,
        private readonly RouterInterface $router,
        private readonly Security $security,
        private readonly SettingsManager $settingsManager,
        private readonly GradebookLinkManager $gradebookLinkManager,
        private readonly CourseGroupManager $courseGroupManager,
        private readonly AssignmentGroupCategoryResolver $assignmentGroupCategoryResolver,
        private readonly RequestStack $requestStack,
        private readonly CAssignmentFollowRepository $followRepository,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly SettingsCourseManager $courseSettings,
        private readonly AssignmentScoreLock $scoreLock,
        private readonly AssignmentSkills $assignmentSkills,
        private readonly AssignmentExtraFields $extraFields,
    ) {}

    public function process(
        $data,
        Operation $operation,
        array $uriVariables = [],
        array $context = []
    ): CAssignment {
        /** @var CAssignment $publication */
        $publication = $data;
        $publication->setDescription((string) \Security::remove_XSS((string) $publication->getDescription(), COURSEMANAGERLOWSECURITY));
        $isUpdate = null !== $publication->getIid();
        $previous = $context['previous_data'] ?? null;
        $originalUser = $previous instanceof CAssignment ? $previous->getUser() : null;

        if ($isUpdate
            && 'folder' === $publication->getFiletype()
            && 'true' === $this->settingsManager->getSetting('work.block_assignment_edition', true)
            && !$this->security->isGranted('ROLE_ADMIN')
        ) {
            throw new AccessDeniedHttpException('The assignments can no longer be edited.');
        }

        /** @var User|null $currentUser */
        $currentUser = $this->security->getUser();
        if (!$currentUser instanceof User) {
            $currentUser = null;
        }

        // Ensure we always assign a managed User reference BEFORE any persist/flush happens.
        // This prevents Doctrine from treating the User as a new/unknown entity.
        $targetUserId = null;
        if ($isUpdate && $originalUser instanceof User && null !== $originalUser->getId()) {
            $targetUserId = $originalUser->getId();
        } elseif (!$isUpdate && $currentUser instanceof User && null !== $currentUser->getId()) {
            $targetUserId = $currentUser->getId();
        }

        if (null !== $targetUserId) {
            $publication->setUser($this->entityManager->getReference(User::class, $targetUserId));
        }

        $this->entityManager->beginTransaction();

        try {
            // Persist/flush (ApiPlatform default processor). Keep the assignment and
            // its Gradebook relation atomic so an invalid Gradebook context cannot
            // leave a partially updated assignment behind.
            $result = $this->persistProcessor->process($publication, $operation, $uriVariables, $context);

            $assignment = $publication->getAssignment();
            $courseLink = $publication->getFirstResourceLink();
            $course = $courseLink->getCourse();
            $session = $courseLink->getSession();
            $group = $courseLink->getGroup();

            if (!$assignment) {
                $assignment = new CAssignmentSettings();
                $assignment->setPublication($publication);
                $publication->setAssignment($assignment);
                $this->entityManager->persist($assignment);
            }

            $payload = [];
            $request = $this->requestStack->getCurrentRequest();
            if (null !== $request) {
                try {
                    $payload = $request->toArray();
                } catch (Throwable) {
                    // Non-fatal: keep processing without request-only fields.
                    $payload = [];
                }
            }

            $requestGroup = $group;
            $request = $this->requestStack->getCurrentRequest();
            if (null !== $request && $request->hasSession()) {
                $requestSession = $request->getSession();
                $sessionGroupId = (int) $requestSession->get('gid', 0);
                $sessionGroup = $requestSession->get('group');
                if (
                    $sessionGroupId > 0
                    && $sessionGroup instanceof CGroup
                    && (int) $sessionGroup->getIid() === $sessionGroupId
                ) {
                    $requestGroup = $sessionGroup;
                }
            }

            if ('folder' === $publication->getFiletype()) {
                if (\array_key_exists('allowMultipleFiles', $payload)) {
                    if (!\is_bool($payload['allowMultipleFiles'])) {
                        throw new BadRequestHttpException('Invalid multiple file setting.');
                    }
                    $assignment->setAllowMultipleFiles($payload['allowMultipleFiles']);
                }
                if (\array_key_exists('maxSubmissions', $payload)) {
                    $limit = $payload['maxSubmissions'];
                    if (!\is_int($limit) || $limit < 0 || $limit > 1000) {
                        throw new BadRequestHttpException('The submission limit must be between 0 and 1000.');
                    }
                    $assignment->setMaxSubmissions($limit);
                }
                if (\is_array($payload['skillIds'] ?? null) && null !== $course && null !== $currentUser) {
                    $this->assignmentSkills->save($publication, array_map(intval(...), $payload['skillIds']), $course, $session, $currentUser);
                }
                if (\is_array($payload['extraFields'] ?? null)) {
                    $this->extraFields->saveValues((int) $publication->getIid(), $payload['extraFields']);
                }
            }

            $this->applyGroupAssignmentConfig($publication, $course, $session, $requestGroup, $payload);
            $this->applyResourceLanguage($publication, $payload);

            if (\array_key_exists('qualification', $payload)) {
                if ('file' === $publication->getFiletype()
                    && $previous instanceof CAssignment
                    && (float) $payload['qualification'] !== $previous->getQualification()
                    && $this->scoreLock->isLocked($previous->getQualification())
                ) {
                    throw new AccessDeniedHttpException('The score of this submission can no longer be changed.');
                }
                $publication->setQualification((float) $payload['qualification']);

                // Store who graded (qualificator) and when.
                if ($currentUser instanceof User) {
                    $publication->setQualificatorId($currentUser->getId());
                    $publication->setDateOfQualification(new DateTime());
                }
            }

            if (isset($payload['expiresOn'])) {
                $assignment->setExpiresOn(new DateTime($payload['expiresOn']));
            }
            if (isset($payload['endsOn'])) {
                $assignment->setEndsOn(new DateTime($payload['endsOn']));
            }

            if (!$isUpdate || $publication->getQualification() > 0) {
                $assignment->setEnableQualification(true);
            }

            if ($publication->addToCalendar) {
                $event = $this->saveCalendarEvent($publication, $assignment, $courseLink, $course, $session, $group);
                $assignment->setEventCalendarId($event->getIid());
            } elseif (!$isUpdate) {
                $assignment->setEventCalendarId(0);
            }

            if (null !== $assignment->getIid()) {
                $publication->setHasProperties($assignment->getIid());
            }

            $publication->setViewProperties(true);
            $this->entityManager->flush();

            $this->saveGradebookConfig($publication, $course, $session, $payload);
            $this->entityManager->flush();

            // The creator follows the new assignment, so learner comments reach them by e-mail.
            if (!$isUpdate
                && null !== $targetUserId
                && 'folder' === $publication->getFiletype()
                && null === $publication->getPublicationParent()
            ) {
                $this->followRepository->follow(
                    $publication,
                    $this->entityManager->getReference(User::class, $targetUserId)
                );
            }

            $this->entityManager->commit();
        } catch (Throwable $exception) {
            $this->entityManager->rollback();

            throw $exception;
        }

        if (!$isUpdate) {
            $this->sendEmailAlertStudentsOnNewHomework($publication, $course, $session);

            if ('folder' === $publication->getFiletype() && null === $publication->getPublicationParent()) {
                $this->eventDispatcher->dispatch(
                    new AssignmentCreatedEvent([
                        'assignment' => $publication,
                        'course' => $course,
                        'session' => $session,
                        'group' => $group,
                    ]),
                    Events::ASSIGNMENT_CREATED
                );
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function applyGroupAssignmentConfig(
        CAssignment $publication,
        Course $course,
        ?Session $session,
        ?CGroup $group,
        array $payload
    ): void {
        if (!\array_key_exists('groupCategoryWorkId', $payload)) {
            return;
        }

        $groupCategoryWorkId = (int) $payload['groupCategoryWorkId'];
        if (0 === $groupCategoryWorkId) {
            $publication->setGroupCategoryWorkId(0);

            return;
        }

        // The shared assignment must be created from the normal Assignment tool.
        // A gid context already represents one concrete group assignment.
        if ($group instanceof CGroup) {
            throw new BadRequestHttpException('A group assignment for all groups must be created from the course Assignment tool.');
        }

        if (AssignmentGroupCategoryResolver::ALL_GROUPS === $groupCategoryWorkId) {
            if (!$this->assignmentGroupCategoryResolver->courseHasGroups($course, $session)) {
                throw new BadRequestHttpException('The current course context does not contain any groups.');
            }

            $publication->setGroupCategoryWorkId(AssignmentGroupCategoryResolver::ALL_GROUPS);

            return;
        }

        if ($groupCategoryWorkId < 0) {
            throw new BadRequestHttpException('Invalid group assignment scope.');
        }

        $category = $this->courseGroupManager->findCategory($groupCategoryWorkId, $course, $session);
        $categoryId = (int) $category->getIid();

        if (!$this->assignmentGroupCategoryResolver->categoryHasGroups($categoryId, $course, $session)) {
            throw new BadRequestHttpException('The selected group category does not contain any groups.');
        }

        $publication->setGroupCategoryWorkId($categoryId);
    }

    private function applyResourceLanguage(CAssignment $publication, array $payload): void
    {
        if (!\array_key_exists('language', $payload)) {
            return;
        }

        $resourceNode = $publication->getResourceNode();
        if (null === $resourceNode) {
            return;
        }

        $resourceNode->setLanguage($this->findLanguage($payload['language']));
    }

    private function findLanguage(mixed $rawLanguage): ?Language
    {
        if (null === $rawLanguage) {
            return null;
        }

        if (\is_array($rawLanguage)) {
            if (isset($rawLanguage['@id'])) {
                $rawLanguage = $rawLanguage['@id'];
            } elseif (isset($rawLanguage['isocode'])) {
                $rawLanguage = $rawLanguage['isocode'];
            } elseif (isset($rawLanguage['id'])) {
                $rawLanguage = $rawLanguage['id'];
            }
        }

        $languageCode = trim((string) $rawLanguage);
        if ('' === $languageCode) {
            return null;
        }

        if (preg_match('#/api/languages/(\d+)$#', $languageCode, $matches) || ctype_digit($languageCode)) {
            $languageId = isset($matches[1]) ? (int) $matches[1] : (int) $languageCode;
            $language = $this->entityManager->getRepository(Language::class)->find($languageId);

            if ($language instanceof Language) {
                return $language;
            }

            throw new BadRequestHttpException('Invalid resource language.');
        }

        if (!preg_match('/^[a-zA-Z0-9_-]{1,8}$/', $languageCode)) {
            throw new BadRequestHttpException('Invalid resource language.');
        }

        $language = $this->entityManager->getRepository(Language::class)->findOneBy([
            'isocode' => $languageCode,
            'available' => true,
        ]);

        if ($language instanceof Language) {
            return $language;
        }

        throw new BadRequestHttpException('Invalid resource language.');
    }

    private function saveCalendarEvent(
        CAssignment $publication,
        CAssignmentSettings $assignment,
        ResourceLink $courseLink,
        Course $course,
        ?Session $session,
        ?CGroup $group,
    ): CCalendarEvent {
        $eventTitle = \sprintf(
            $this->translator->trans('Handing over of task %s'),
            $publication->getTitle()
        );

        $publicationUrl = '/resources/assignment/'.(int) $publication->getResourceNode()?->getId()
            .'/submission/'.$publication->getIid().'?'.http_build_query([
                'cid' => $course->getId(),
                'sid' => $session?->getId(),
                'gid' => $group?->getIid(),
            ]);

        $content = \sprintf(
            '<div><a href="%s">%s</a></div> %s',
            $publicationUrl,
            $publication->getTitle(),
            $publication->getDescription()
        );

        $startDate = new DateTime('now', new DateTimeZone('UTC'));
        $endDate = new DateTime('now', new DateTimeZone('UTC'));

        if ($expiresOn = $assignment->getExpiresOn()) {
            $startDate = clone $expiresOn;
            $endDate = clone $expiresOn;
        }

        $color = CCalendarEvent::COLOR_ASSIGNMENT;

        if ($agendaColors = $this->settingsManager->getSetting('agenda.agenda_colors')) {
            $color = $agendaColors['assignment'];
        }

        $creator = $publication->getCreator();
        if ($creator instanceof User && null !== $creator->getId()) {
            $creator = $this->entityManager->getReference(User::class, $creator->getId());
        }

        $event = (new CCalendarEvent())
            ->setTitle($eventTitle)
            ->setContent($content)
            ->setParent($course)
            ->setCreator($creator)
            ->addLink(clone $courseLink)
            ->setStartDate($startDate)
            ->setEndDate($endDate)
            ->setColor($color)
        ;

        $this->entityManager->persist($event);
        $this->entityManager->flush();

        return $event;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function saveGradebookConfig(
        CAssignment $publication,
        Course $course,
        ?Session $session,
        array $payload,
    ): void {
        if (!\array_key_exists('addToGradebook', $payload)
            && !\array_key_exists('gradebookCategoryId', $payload)
        ) {
            return;
        }

        $publicationId = (int) ($publication->getIid() ?? 0);
        if ($publicationId <= 0) {
            return;
        }

        if (!$publication->addToGradebook) {
            $this->gradebookLinkManager->removeLinks(
                $course,
                $session,
                GradebookLinkResourceResolver::LINK_ASSIGNMENT,
                $publicationId,
            );

            return;
        }

        if ($publication->gradebookCategoryId <= 0) {
            throw new BadRequestHttpException('A Gradebook category is required.');
        }

        $this->gradebookLinkManager->upsertLink(
            $course,
            $session,
            GradebookLinkResourceResolver::LINK_ASSIGNMENT,
            $publicationId,
            $publication->gradebookCategoryId,
            max(0.0, (float) $publication->getWeight()),
            true,
            0.0,
        );
    }

    private function sendEmailAlertStudentsOnNewHomework(
        CAssignment $publication,
        Course $course,
        ?Session $session
    ): void {
        $sendEmailAlert = $this->courseSettings->getSettingOfCourse((int) $course->getId(), 'email_alert_students_on_new_homework');

        switch ($sendEmailAlert) {
            case 1:
                sendEmailToStudentsOnHomeworkCreation(
                    $publication->getIid(),
                    $course->getId(),
                    $session?->getId()
                );

                // no break
            case 2:
                sendEmailToDrhOnHomeworkCreation(
                    $publication->getIid(),
                    $course->getId(),
                    $session?->getId()
                );

                break;
        }
    }
}
