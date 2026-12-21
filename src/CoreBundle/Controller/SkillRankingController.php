<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SkillRelGradebook;
use Chamilo\CoreBundle\Entity\SkillRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlScopeHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('IS_AUTHENTICATED_FULLY')]
#[Route('/skill/ranking-data')]
class SkillRankingController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserRepository $userRepository,
        private readonly AccessUrlRepository $urls,
        private readonly AccessUrlScopeHelper $scope,
    ) {}

    #[Route('', name: 'skill_ranking_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $portal = $this->rankingPortal($request);
        $query = $this->em->createQueryBuilder()
            ->select('u.id AS userId, u.firstname, u.lastname, COUNT(sru.id) AS skillsAcquired')
            ->from(SkillRelUser::class, 'sru')
            ->join('sru.user', 'u')
            ->andWhere('sru.status = :acquiredStatus')
            ->andWhere('u.active != :softDeleted')
            ->setParameter('acquiredStatus', SkillRelUser::STATUS_ACQUIRED)
            ->setParameter('softDeleted', -2)
            ->groupBy('u.id, u.firstname, u.lastname')
            ->orderBy('COUNT(sru.id)', 'DESC')
        ;
        if (null !== $portal) {
            $query->join('sru.skill', 's')
                ->andWhere('EXISTS (SELECT pu.id FROM '.AccessUrlRelUser::class.' pu WHERE IDENTITY(pu.user) = u.id AND IDENTITY(pu.url) = :rankingPortal)')
                // Contextless awards follow the defining skill's portal. Contextual awards follow their course/session.
                ->andWhere('(sru.course IS NOT NULL OR (sru.session IS NOT NULL AND IDENTITY(sru.session) <> 0) OR s.accessUrlId = :rankingPortal)')
            ;
            self::restrictContext($query, 'sru', $portal, true, true);
        }
        $rows = $query->getQuery()->getArrayResult();

        $currentlyLearningByUser = $this->fetchCurrentlyLearningMap(array_column($rows, 'userId'), $portal);

        $rank = 1;
        $result = [];
        foreach ($rows as $row) {
            $userId = (int) $row['userId'];
            $result[] = [
                'rank' => $rank++,
                'firstname' => $row['firstname'],
                'lastname' => $row['lastname'],
                'avatarUrl' => $this->userRepository->getUserPicture($userId),
                'skillsAcquired' => (int) $row['skillsAcquired'],
                'currentlyLearning' => $currentlyLearningByUser[$userId] ?? 0,
            ];
        }

        return $this->json($result, 200, ['Cache-Control' => 'private, no-store']);
    }

    private function rankingPortal(Request $request): ?int
    {
        if ($this->urls->count([]) <= 1) {
            return null;
        }
        // Unlike the installation helper, never fall back to an unrelated URL for a private ranking.
        $portal = $this->urls->findOneBy(['url' => $request->getSchemeAndHttpHost().'/', 'active' => 1, 'isLoginOnly' => false]);
        $actor = $this->getUser();
        if (null === $portal || !$actor instanceof User || !$actor->isActive()) {
            throw $this->createAccessDeniedException();
        }
        $id = (int) $portal->getId();
        $member = $this->em->getRepository(AccessUrlRelUser::class)->count(['user' => $actor->getId(), 'url' => $id]) > 0;
        if (!$member && !($actor->isSuperAdmin() && $this->scope->isUrlManaged($actor, $id))) {
            throw $this->createAccessDeniedException();
        }

        return $id;
    }

    /**
     * Restrict courses and sessions to the same portal; legacy null/zero session IDs have no session.
     */
    private static function restrictContext(QueryBuilder $qb, string $alias, int $portal, bool $optionalCourse, bool $hasSession): void
    {
        $course = 'EXISTS (SELECT pc.id FROM '.AccessUrlRelCourse::class.' pc WHERE IDENTITY(pc.course) = IDENTITY('.$alias.'.course) AND IDENTITY(pc.url) = :rankingPortal)';
        $qb->andWhere($optionalCourse ? '('.$alias.'.course IS NULL OR '.$course.')' : $course);
        if ($hasSession) {
            $session = 'EXISTS (SELECT ps.id FROM '.AccessUrlRelSession::class.' ps WHERE IDENTITY(ps.session) = IDENTITY('.$alias.'.session) AND IDENTITY(ps.url) = :rankingPortal)';
            $qb->andWhere('('.$alias.'.session IS NULL OR IDENTITY('.$alias.'.session) = 0 OR '.$session.')');
        }
        $qb->setParameter('rankingPortal', $portal);
    }

    /**
     * Returns a map of userId => currently_learning count.
     *
     * "currently_learning" = total number of skills attached (via gradebook)
     * to all courses the user is enrolled in (directly or via a session).
     *
     * @param int[] $userIds
     *
     * @return array<int, int>
     */
    private function fetchCurrentlyLearningMap(array $userIds, ?int $portal): array
    {
        if (empty($userIds)) {
            return [];
        }

        $directQuery = $this->em->createQueryBuilder()
            ->select('IDENTITY(cru.user) AS userId, IDENTITY(cru.course) AS courseId')
            ->from(CourseRelUser::class, 'cru')
            ->where('IDENTITY(cru.user) IN (:userIds)')
            ->setParameter('userIds', $userIds)
            ->distinct()
        ;
        if (null !== $portal) {
            self::restrictContext($directQuery, 'cru', $portal, false, false);
        }
        $direct = $directQuery->getQuery()->getArrayResult();

        $sessionQuery = $this->em->createQueryBuilder()
            ->select('IDENTITY(srcru.user) AS userId, IDENTITY(srcru.course) AS courseId')
            ->from(SessionRelCourseRelUser::class, 'srcru')
            ->where('IDENTITY(srcru.user) IN (:userIds)')
            ->setParameter('userIds', $userIds)
            ->distinct()
        ;
        if (null !== $portal) {
            self::restrictContext($sessionQuery, 'srcru', $portal, false, true);
        }
        $viaSession = $sessionQuery->getQuery()->getArrayResult();

        $enrolmentRows = array_merge($direct, $viaSession);

        if (empty($enrolmentRows)) {
            return [];
        }

        $courseIds = array_values(array_unique(array_column($enrolmentRows, 'courseId')));

        $countQuery = $this->em->createQueryBuilder()
            ->select('IDENTITY(gc.course) AS courseId, COUNT(srg.id) AS cnt')
            ->from(SkillRelGradebook::class, 'srg')
            ->join('srg.gradeBookCategory', 'gc')
            ->where('IDENTITY(gc.course) IN (:courseIds)')
            ->setParameter('courseIds', $courseIds)
            ->groupBy('gc.course')
        ;
        if (null !== $portal) {
            self::restrictContext($countQuery, 'gc', $portal, false, true);
        }
        $skillCountRows = $countQuery->getQuery()->getArrayResult();

        $skillsPerCourse = [];
        foreach ($skillCountRows as $row) {
            $skillsPerCourse[(int) $row['courseId']] = (int) $row['cnt'];
        }

        // A course the user follows both directly and through a session counts once.
        $coursesByUser = [];
        foreach ($enrolmentRows as $row) {
            $coursesByUser[(int) $row['userId']][(int) $row['courseId']] = true;
        }

        $map = [];
        foreach ($coursesByUser as $uid => $courses) {
            $map[$uid] = 0;
            foreach (array_keys($courses) as $cid) {
                $map[$uid] += $skillsPerCourse[$cid] ?? 0;
            }
        }

        return $map;
    }
}
