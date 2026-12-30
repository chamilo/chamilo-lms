<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelUser;
use Chamilo\CoreBundle\Entity\SkillRelUserComment;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Service\Badge\OpenBadgeExportPolicy;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Chamilo\CoreBundle\State\Skill\SkillAssignmentAccessChecker;
use Chamilo\CoreBundle\State\Skill\SkillAssignmentLevelResolver;
use DateTime;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

use const DATE_ATOM;

/**
 * The badges that a user has been issued: the public page of one of them, and the ones of a skill.
 */
class BadgeController extends AbstractController
{
    private const string DEFAULT_BADGE = '/img/icons/32/badges-default.png';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SettingsManager $settingsManager,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly NameConventionHelper $nameConventionHelper,
        private readonly AssetRepository $assetRepository,
        private readonly OpenBadgeExportPolicy $exportPolicy,
        private readonly SkillAssignmentAccessChecker $accessChecker,
        private readonly SkillAssignmentLevelResolver $levelResolver,
    ) {}

    /**
     * Public: the learner shares this address.
     */
    #[Route('/badge/{id}', name: 'badge_issued', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function issued(int $id, TranslatorInterface $translator): Response
    {
        $skill = $this->findIssue($id)->getSkill();

        return $this->render('@ChamiloCore/Layout/no_layout.html.twig', [
            'content' => '',
            'page_meta' => [
                'title' => \sprintf(
                    $translator->trans('I have achieved skill %s on %s'),
                    $skill->getTitle(),
                    (string) $this->settingsManager->getSetting('platform.site_name', true)
                ),
                'description' => trim(strip_tags($skill->getDescription())),
                'image' => $this->badgeImage($skill),
            ],
        ]);
    }

    #[Route('/badge/{skillId}/user/{userId}', requirements: ['skillId' => '\d+', 'userId' => '\d+'], methods: ['GET'])]
    #[Route('/skill/{skillId}/user/{userId}', name: 'badge_issued_all', requirements: ['skillId' => '\d+', 'userId' => '\d+'], methods: ['GET'])]
    public function issuedAll(): Response
    {
        return $this->render('@ChamiloCore/Layout/no_layout.html.twig', ['content' => '']);
    }

    #[Route('/badge/{id}/data', name: 'badge_issued_data', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function issuedData(int $id): JsonResponse
    {
        $issue = $this->findIssue($id);

        return $this->badges($issue->getSkill(), $issue->getUser(), [$issue]);
    }

    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[Route('/badge/{skillId}/user/{userId}/data', name: 'badge_issued_all_data', requirements: ['skillId' => '\d+', 'userId' => '\d+'], methods: ['GET'])]
    public function issuedAllData(int $skillId, int $userId): JsonResponse
    {
        $this->assertToolEnabled();
        $skill = $this->em->find(Skill::class, $skillId);
        $user = $this->em->find(User::class, $userId);
        if (!$skill instanceof Skill || !$user instanceof User) {
            throw $this->createNotFoundException();
        }
        if (!$this->canRead($user)) {
            throw $this->createAccessDeniedException();
        }

        return $this->badges($skill, $user, $this->em->getRepository(SkillRelUser::class)->findBy(
            ['user' => $user, 'skill' => $skill, 'status' => SkillRelUser::STATUS_ACQUIRED],
            ['id' => 'ASC']
        ));
    }

    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[Route('/badge/{id}/level', name: 'badge_level', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function level(int $id, Request $request): JsonResponse
    {
        $issue = $this->findIssue($id);
        $this->accessChecker->assertCanManage($issue->getUser());
        $level = $this->showLevels()
            ? $this->levelResolver->resolve($issue->getSkill(), (int) ($request->toArray()['level'] ?? 0))
            : null;
        if (null === $level) {
            throw new UnprocessableEntityHttpException('The selected skill level is invalid.');
        }
        $issue->setAcquiredLevel($level);
        $this->em->flush();

        return $this->json(['success' => true]);
    }

    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    #[Route('/badge/{id}/comment', name: 'badge_comment', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function comment(int $id, Request $request): JsonResponse
    {
        $issue = $this->findIssue($id);
        $actor = $this->accessChecker->assertCanManage($issue->getUser());
        $payload = $request->toArray();
        $text = trim((string) ($payload['text'] ?? ''));
        $value = (int) ($payload['value'] ?? 0);
        if ('' === $text || $value < 0 || $value > 10) {
            throw new UnprocessableEntityHttpException('The comment is invalid.');
        }
        $comment = (new SkillRelUserComment())
            ->setSkillRelUser($issue)
            ->setFeedbackGiver($actor)
            ->setFeedbackText($text)
            ->setFeedbackValue($value ?: null)
            ->setFeedbackDateTime(new DateTime('now', new DateTimeZone('UTC')))
        ;
        $this->em->persist($comment);
        $this->em->flush();

        return $this->json(['success' => true]);
    }

    private function findIssue(int $id): SkillRelUser
    {
        $this->assertToolEnabled();
        $issue = $this->em->find(SkillRelUser::class, $id);
        if (!$issue instanceof SkillRelUser || !$issue->isAcquired() || null === $issue->getSkill()
            || User::SOFT_DELETED === $issue->getUser()->getActive()
        ) {
            throw $this->createNotFoundException();
        }

        return $issue;
    }

    /**
     * @param SkillRelUser[] $issues
     */
    private function badges(Skill $skill, User $user, array $issues): JsonResponse
    {
        $actor = $this->getUser();
        $isOwner = $actor instanceof User && $actor->getId() === $user->getId();
        $canExport = $isOwner || $this->isGranted('ROLE_ADMIN');
        $canManage = $actor instanceof User && $this->canManage($user);
        $showLevels = $this->showLevels();

        return $this->json([
            'skill' => [
                'id' => (int) $skill->getId(),
                'title' => $skill->getTitle(),
                'shortCode' => $skill->getShortCode(),
                'description' => $skill->getDescription(),
                'criteria' => (string) $skill->getCriteria(),
                'image' => $this->badgeImage($skill),
            ],
            'user' => ['id' => (int) $user->getId(), 'fullName' => $this->nameConventionHelper->getCompleteName($user)],
            'canManage' => $canManage,
            'canShare' => $canExport && 'false' === $this->settingsManager->getSetting('display.hide_social_media_links', true),
            'showLevels' => $showLevels,
            'levels' => $canManage && $showLevels ? $this->levelResolver->getOptions($skill) : [],
            'badges' => array_map(
                fn (SkillRelUser $issue): array => $this->badge($issue, $isOwner, $canExport, $canManage || $isOwner || ($actor instanceof User && $this->canRead($user)), $canManage),
                array_values($issues)
            ),
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * @return array<string, mixed>
     */
    private function badge(SkillRelUser $issue, bool $isOwner, bool $canExport, bool $withComments, bool $canManage): array
    {
        $id = (int) $issue->getId();
        $author = $this->em->find(User::class, $issue->getArgumentationAuthorId());
        $links = $canExport
            ? $this->exportPolicy->links($issue, $this->accessUrlHelper->getCurrentId(), $isOwner, '/main/skills/issued.php?issue='.$id.'&export=1')
            : [];

        return [
            'id' => $id,
            'acquiredAt' => $issue->getAcquiredSkillAt()->format(DATE_ATOM),
            'source' => trim($issue->getSourceName()),
            'levelId' => (int) ($issue->getAcquiredLevel()?->getId() ?? 0),
            'level' => (string) $issue->getAcquiredLevel()?->getTitle(),
            'argumentation' => $issue->getArgumentation(),
            'argumentationAuthor' => $author instanceof User ? $this->nameConventionHelper->getCompleteName($author) : '',
            'average' => $issue->getAverage(),
            'commentsCount' => $issue->getComments()->count(),
            'comments' => $withComments ? array_map(
                fn (SkillRelUserComment $comment): array => [
                    'id' => (int) $comment->getId(),
                    'author' => null === $comment->getFeedbackGiver() ? '' : $this->nameConventionHelper->getCompleteName($comment->getFeedbackGiver()),
                    'text' => $comment->getFeedbackText(),
                    'value' => $comment->getFeedbackValue(),
                    'date' => $comment->getFeedbackDateTime()->format(DATE_ATOM),
                ],
                array_values($issue->getComments(true)->toArray())
            ) : [],
            'exportLinks' => (object) $links,
            'assertionUrl' => isset($links['v2']) ? $issue->getAssertionUrl() : '',
            'canRemove' => $canManage && $issue->isManualAssignment(),
        ];
    }

    private function assertToolEnabled(): void
    {
        if ('true' !== $this->settingsManager->getSetting('skill.allow_skills_tool', true)) {
            throw $this->createAccessDeniedException();
        }
    }

    private function showLevels(): bool
    {
        return 'false' === $this->settingsManager->getSetting('skill.hide_skill_levels', true);
    }

    private function canManage(User $user): bool
    {
        try {
            $this->accessChecker->assertCanManage($user);
        } catch (AccessDeniedHttpException) {
            return false;
        }

        return true;
    }

    private function canRead(User $user): bool
    {
        $actor = $this->getUser();
        if (!$actor instanceof User) {
            return false;
        }

        return $actor->getId() === $user->getId()
            || $this->isGranted('ROLE_ADMIN')
            || ($actor->isHRM() && 'true' === $this->settingsManager->getSetting('skill.allow_hr_skills_management', true))
            || $this->canManage($user)
            || ($actor->isTeacher() && 'true' === $this->settingsManager->getSetting('skill.allow_private_skills', true) && $this->teaches($actor, $user));
    }

    private function teaches(User $teacher, User $learner): bool
    {
        return (int) $this->em->createQueryBuilder()
            ->select('COUNT(teacher.id)')
            ->from(CourseRelUser::class, 'teacher')
            ->innerJoin(CourseRelUser::class, 'learner', 'WITH', 'learner.course = teacher.course')
            ->where('IDENTITY(teacher.user) = :teacher')
            ->andWhere('teacher.status = :teacherStatus')
            ->andWhere('IDENTITY(learner.user) = :learner')
            ->setParameter('teacher', (int) $teacher->getId())
            ->setParameter('teacherStatus', CourseRelUser::TEACHER)
            ->setParameter('learner', (int) $learner->getId())
            ->getQuery()
            ->getSingleScalarResult() > 0
        ;
    }

    private function badgeImage(Skill $skill): string
    {
        $asset = $skill->getAsset();

        return null !== $asset && $this->assetRepository->assetFileExists($asset)
            ? $this->assetRepository->getAssetUrl($asset)
            : self::DEFAULT_BADGE;
    }
}
