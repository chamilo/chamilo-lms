<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Repository\Node\IllustrationRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Service\GlobalReporting\GlobalReportingContextResolver;
use Chamilo\CoreBundle\Service\GlobalReporting\GlobalReportingSectionQueryService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use const COURSE_RELATION_TYPE_HRM;
use const DATE_ATOM;
use const SORT_FLAG_CASE;
use const SORT_NATURAL;

/**
 * The skills of the user or, for those who follow others, the skills of the learners they follow.
 */
#[IsGranted('IS_AUTHENTICATED_FULLY')]
class MySkillsController extends AbstractController
{
    private const string DEFAULT_BADGE = '/img/icons/32/badges-default.png';

    // The root of the tree of skills is not a skill.
    private const int ROOT_SKILL_ID = 1;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserRepository $userRepository,
        private readonly AssetRepository $assetRepository,
        private readonly IllustrationRepository $illustrationRepository,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly NameConventionHelper $nameConventionHelper,
        private readonly SettingsManager $settingsManager,
        private readonly GlobalReportingContextResolver $contextResolver,
        private readonly GlobalReportingSectionQueryService $reporting,
    ) {}

    #[Route('/skill/my-skills-data', name: 'my_skills_data', methods: ['GET'])]
    public function __invoke(Request $request): JsonResponse
    {
        $user = $this->getUser();
        if (!$user instanceof User || 'true' !== $this->settingsManager->getSetting('skill.allow_skills_tool', true)) {
            throw $this->createAccessDeniedException();
        }

        $data = match (true) {
            $user->isStudent() => $this->ownSkills($user),
            $user->isStudentBoss() => $this->skillsForStudentBoss($user, $request->query->getInt('learner')),
            $user->isHRM() => $this->skillsForHrm($user, $request->query->getInt('course'), $request->query->getInt('skill')),
            default => $this->ownSkills($user),
        };

        return $this->json($data, 200, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * @return array<string, mixed>
     */
    private function ownSkills(User $user): array
    {
        $rows = $this->rows($this->acquiredSkills()->andWhere('IDENTITY(sru.user) = :user')->setParameter('user', (int) $user->getId()));
        $acquired = [];
        foreach ($rows as $row) {
            $acquired[$row['skillId']] = ['id' => $row['skillId'], 'title' => $row['skill'], 'image' => $row['image']];
        }
        $acquired = array_values($acquired);

        return [
            'view' => 'own',
            'userId' => (int) $user->getId(),
            'skills' => $acquired,
            'skillTree' => $this->reporting->getLearnerSkillTree($this->contextResolver->resolve(), $acquired),
            'rows' => $rows,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function skillsForStudentBoss(User $boss, int $learnerId): array
    {
        $learners = [];
        $followed = $this->userRepository->getUsersFollowedByStudentBoss(
            (int) $boss->getId(),
            (int) $this->accessUrlHelper->getCurrentId(),
            $this->nameConventionHelper->isSortedByFirstName(),
        );
        foreach ($followed as $learner) {
            $learners[(int) $learner->getId()] = $this->nameConventionHelper->getCompleteName($learner);
        }
        if ($learnerId > 0 && !isset($learners[$learnerId])) {
            throw $this->createAccessDeniedException();
        }

        return [
            'view' => 'boss',
            'learners' => self::options($learners),
            'rows' => $learnerId > 0
                ? $this->rows($this->acquiredSkills()->andWhere('IDENTITY(sru.user) = :user')->setParameter('user', $learnerId))
                : [],
        ];
    }

    /**
     * An HR manager reads what was acquired in the courses they follow, and by the users they follow.
     *
     * @return array<string, mixed>
     */
    private function skillsForHrm(User $hrm, int $courseId, int $skillId): array
    {
        $hrmId = (int) $hrm->getId();
        $urlId = (int) $this->accessUrlHelper->getCurrentId();
        $courses = array_column($this->em->createQueryBuilder()
            ->select('c.id', 'c.title')
            ->from(CourseRelUser::class, 'cru')
            ->innerJoin('cru.course', 'c')
            ->innerJoin('c.urls', 'cu')
            ->where('IDENTITY(cru.user) = :hrm')
            ->andWhere('cru.relationType = :relation')
            ->andWhere('IDENTITY(cu.url) = :url')
            ->setParameter('hrm', $hrmId)
            ->setParameter('relation', COURSE_RELATION_TYPE_HRM)
            ->setParameter('url', $urlId)
            ->orderBy('c.title', 'ASC')
            ->getQuery()
            ->getArrayResult(), 'title', 'id');
        $skills = [];
        $enabled = $this->em->getRepository(Skill::class)->findBy(['status' => Skill::STATUS_ENABLED, 'accessUrlId' => [0, $urlId]]);
        foreach ($enabled as $skill) {
            if (self::ROOT_SKILL_ID !== $skill->getId()) {
                $skills[(int) $skill->getId()] = $skill->getTitle();
            }
        }
        asort($skills, SORT_NATURAL | SORT_FLAG_CASE);

        $query = null;
        if ($courseId > 0) {
            if (!isset($courses[$courseId])) {
                throw $this->createAccessDeniedException();
            }
            $query = $this->acquiredSkills()->andWhere('IDENTITY(sru.course) = :course')->setParameter('course', $courseId);
        } elseif ($skillId > 0) {
            $users = array_map(
                static fn (User $user): int => (int) $user->getId(),
                $this->userRepository->getUsersFollowedByHrm($hrmId, $urlId, $this->nameConventionHelper->isSortedByFirstName())
            );
            $query = $this->acquiredSkills()
                ->andWhere('IDENTITY(sru.skill) = :skill')
                ->andWhere('(IDENTITY(sru.course) IN (:courses) OR IDENTITY(sru.user) IN (:users))')
                ->setParameter('skill', $skillId)
                ->setParameter('courses', [0, ...array_keys($courses)], ArrayParameterType::INTEGER)
                ->setParameter('users', [0, ...$users], ArrayParameterType::INTEGER)
            ;
        }

        return [
            'view' => 'hrm',
            'courses' => self::options($courses),
            'skills' => self::options($skills),
            'rows' => null === $query ? [] : $this->rows($query),
        ];
    }

    private function acquiredSkills(): QueryBuilder
    {
        return $this->em->createQueryBuilder()
            ->select('sru', 's', 'u', 'c')
            ->from(SkillRelUser::class, 'sru')
            ->innerJoin('sru.skill', 's')
            ->innerJoin('sru.user', 'u')
            ->leftJoin('sru.course', 'c')
            ->where('sru.status = :acquired')
            ->andWhere('u.active <> :deleted')
            ->setParameter('acquired', SkillRelUser::STATUS_ACQUIRED)
            ->setParameter('deleted', User::SOFT_DELETED)
            ->orderBy('sru.acquiredSkillAt', 'DESC')
            ->addOrderBy('sru.id', 'DESC')
        ;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(QueryBuilder $query): array
    {
        $rows = [];

        /** @var SkillRelUser $acquired */
        foreach ($query->getQuery()->getResult() as $acquired) {
            $skill = $acquired->getSkill();
            $course = $acquired->getCourse();
            if (!$skill instanceof Skill) {
                continue;
            }
            $asset = $skill->getAsset();
            $rows[] = [
                'id' => (int) $acquired->getId(),
                'skillId' => (int) $skill->getId(),
                'skill' => $skill->getTitle(),
                'image' => null !== $asset && $this->assetRepository->assetFileExists($asset)
                    ? $this->assetRepository->getAssetUrl($asset)
                    : self::DEFAULT_BADGE,
                'learner' => $this->nameConventionHelper->getCompleteName($acquired->getUser()),
                'acquiredAt' => $acquired->getAcquiredSkillAt()->format(DATE_ATOM),
                'course' => $course instanceof Course ? $course->getTitle() : '',
                'courseImage' => $course instanceof Course ? $this->illustrationRepository->getIllustrationUrl($course) : '',
            ];
        }

        return $rows;
    }

    /**
     * @param array<int, string> $names by id
     *
     * @return list<array{label: string, value: int}>
     */
    private static function options(array $names): array
    {
        return array_map(
            static fn (int $id, string $name): array => ['label' => $name, 'value' => $id],
            array_keys($names),
            $names
        );
    }
}
