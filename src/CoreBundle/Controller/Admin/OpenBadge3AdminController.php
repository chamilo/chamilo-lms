<?php

/* For licensing terms, see /license.txt */
declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\OpenBadge3IssuedCredential;
use Chamilo\CoreBundle\Entity\OpenBadge3Issuer;
use Chamilo\CoreBundle\Entity\OpenBadge3Operation;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Entity\SkillRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Service\Badge\OpenBadge3IssuerService;
use Chamilo\CoreBundle\Service\Badge\OpenBadge3OperationService;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use const DATE_ATOM;

#[IsGranted('ROLE_ADMIN')]
final readonly class OpenBadge3AdminController
{
    private const int PAGE_SIZE = 20;

    private const array HEADERS = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer'];

    public function __construct(
        private EntityManagerInterface $em,
        private Security $security,
        private OpenBadge3IssuerService $issuerService,
        private OpenBadge3OperationService $operations
    ) {}

    #[Route('/admin/open-badges3-data', name: 'admin_ob3_data', methods: ['GET'], priority: 10)]
    public function list(Request $request): JsonResponse
    {
        [$portal, $issuer] = $this->scope($request);
        if (null === $issuer) {
            return new JsonResponse(['available' => false, 'portalId' => $portal->getId()], 200, self::HEADERS);
        }
        $page = $request->query->getInt('page', 1);
        $operationPage = $request->query->getInt('operationPage', 1);
        $size = min(100, max(1, $request->query->getInt('size', self::PAGE_SIZE)));
        $operationSize = min(100, max(1, $request->query->getInt('operationSize', self::PAGE_SIZE)));
        $ownerId = $request->query->getInt('ownerId');
        $status = $request->query->getString('status');
        if ($page < 1 || $page > 10000 || $operationPage < 1 || $operationPage > 10000 || $ownerId < 0 || !\in_array($status, ['', 'revoked', 'not_revoked'], true)) {
            throw new BadRequestHttpException('Invalid credential filters.');
        }
        $query = $this->em->createQueryBuilder()->select('c.token, c.assignmentId, c.ownerId, c.achievement, c.issuedAt, c.revokedAt')->from(OpenBadge3IssuedCredential::class, 'c')
            ->where('c.issuer = :issuer')->setParameter('issuer', $issuer->getPortalId())
        ;
        if ($ownerId > 0) {
            $query->andWhere('c.ownerId = :owner')->setParameter('owner', $ownerId);
        }
        if ('' !== $status) {
            $query->andWhere('c.revokedAt '.('revoked' === $status ? 'IS NOT NULL' : 'IS NULL'));
        }
        $total = (int) (clone $query)->select('COUNT(c.token)')->getQuery()->getSingleScalarResult();
        $rows = $query->orderBy('c.issuedAt', 'DESC')->addOrderBy('c.token', 'DESC')->setFirstResult(($page - 1) * $size)->setMaxResults($size)->getQuery()->getArrayResult();
        $items = [];
        foreach ($rows as $row) {
            $items[] = ['token' => $row['token'], 'assignmentId' => $row['assignmentId'], 'ownerId' => $row['ownerId'], 'title' => $row['achievement']['name'], 'issuedAt' => $row['issuedAt']->format(DATE_ATOM), 'revokedAt' => $row['revokedAt']?->format(DATE_ATOM)];
        }
        $jobs = $this->em->createQuery('SELECT o.id, o.actorId, o.action, o.target, o.state, o.requestedAt, o.completedAt, o.cancelledById FROM '.OpenBadge3Operation::class.' o WHERE o.portalId = :portal ORDER BY o.requestedAt DESC, o.id DESC')
            ->setParameter('portal', $portal->getId())->setFirstResult(($operationPage - 1) * $operationSize)->setMaxResults($operationSize)->getArrayResult()
        ;
        $operationsTotal = $this->em->getRepository(OpenBadge3Operation::class)->count(['portalId' => $portal->getId()]);
        $history = [];
        foreach ($jobs as $job) {
            $job['requestedAt'] = $job['requestedAt']->format(DATE_ATOM);
            $job['completedAt'] = $job['completedAt']?->format(DATE_ATOM);
            $history[] = $job;
        }

        return new JsonResponse(['available' => true, 'portalId' => $portal->getId(), 'issuerName' => $issuer->getName(), 'issuerId' => $issuer->getIssuerId(), 'keyId' => $issuer->getKeyId(), 'statusValidUntil' => $issuer->getStatusValidUntil()->format(DATE_ATOM), 'statusFresh' => $issuer->hasFreshStatus(new DateTimeImmutable()), 'items' => $items, 'page' => $page, 'total' => $total, 'operations' => $history, 'operationPage' => $operationPage, 'operationsTotal' => $operationsTotal], 200, self::HEADERS);
    }

    #[Route('/admin/open-badges3-assignments', name: 'admin_ob3_assignments', methods: ['GET'], priority: 10)]
    public function assignments(Request $request): JsonResponse
    {
        [$portal, $issuer] = $this->scope($request);
        if (null === $issuer) {
            throw new NotFoundHttpException();
        }
        $page = $request->query->getInt('page', 1);
        $size = min(100, max(1, $request->query->getInt('size', self::PAGE_SIZE)));
        $ownerId = $request->query->getInt('ownerId');
        if ($page < 1 || $page > 10000 || $ownerId < 0) {
            throw new BadRequestHttpException('Invalid assignment filters.');
        }
        // The final preview and issuance re-check all eligibility rules. No email is returned.
        $query = $this->em->createQueryBuilder()->from(SkillRelUser::class, 's')->join('s.skill', 'sk')->join('s.user', 'u')
            ->where('s.status = :acquired AND sk.status = :enabled AND sk.acquirable = true AND sk.accessUrlId = :portalId AND u.active = 1 AND u.status <> :anonymous')
            ->andWhere('((s.course IS NULL AND s.session IS NULL) OR s.validationStatus = 1)')
            ->andWhere('EXISTS (SELECT m.id FROM '.AccessUrlRelUser::class.' m WHERE IDENTITY(m.user) = u.id AND m.url = :portal)')
            ->andWhere('(s.course IS NULL OR EXISTS (SELECT mc.id FROM '.AccessUrlRelCourse::class.' mc WHERE IDENTITY(mc.course) = IDENTITY(s.course) AND mc.url = :portal))')
            ->andWhere('(s.session IS NULL OR EXISTS (SELECT ms.id FROM '.AccessUrlRelSession::class.' ms WHERE IDENTITY(ms.session) = IDENTITY(s.session) AND ms.url = :portal))')
            ->andWhere('NOT EXISTS (SELECT c.token FROM '.OpenBadge3IssuedCredential::class.' c WHERE c.issuer = :issuer AND c.assignmentId = s.id)')
            ->andWhere('NOT EXISTS (SELECT c2.token FROM '.OpenBadge3IssuedCredential::class.' c2 WHERE c2.issuer = :issuer AND c2.ownerId = u.id AND c2.sourceSkillId = sk.id AND c2.sourceCourseId = COALESCE(IDENTITY(s.course), 0) AND c2.sourceSessionId = COALESCE(IDENTITY(s.session), 0))')
            ->andWhere('NOT EXISTS (SELECT c3.token FROM '.OpenBadge3IssuedCredential::class.' c3 JOIN '.SkillRelUser::class.' oldAward WITH oldAward.id = c3.assignmentId WHERE c3.issuer = :issuer AND c3.ownerId = u.id AND c3.sourceSkillId IS NULL AND IDENTITY(oldAward.skill) = sk.id)')
            ->setParameter('acquired', SkillRelUser::STATUS_ACQUIRED)->setParameter('enabled', Skill::STATUS_ENABLED)->setParameter('anonymous', User::ANONYMOUS)
            ->setParameter('portalId', $portal->getId())->setParameter('portal', (int) $portal->getId())->setParameter('issuer', $issuer->getPortalId())
        ;
        if ($ownerId > 0) {
            $query->andWhere('u.id = :owner')->setParameter('owner', $ownerId);
        }
        $total = (int) (clone $query)->select('COUNT(s.id)')->getQuery()->getSingleScalarResult();
        $rows = $query->select('s.id AS assignmentId, u.id AS ownerId, u.username AS username, sk.title AS title, IDENTITY(s.course) AS courseId, IDENTITY(s.session) AS sessionId')
            ->orderBy('s.id', 'DESC')->setFirstResult(($page - 1) * $size)->setMaxResults($size)->getQuery()->getArrayResult()
        ;

        return new JsonResponse(['items' => $rows, 'total' => $total], 200, self::HEADERS);
    }

    #[Route('/admin/open-badges3-preview/{assignmentId}', name: 'admin_ob3_preview', requirements: ['assignmentId' => '[1-9][0-9]{0,9}'], methods: ['GET'], priority: 10)]
    public function preview(Request $request, int $assignmentId): JsonResponse
    {
        [$portal, $issuer] = $this->scope($request);
        if (null === $issuer) {
            throw new NotFoundHttpException();
        }

        try {
            $assignment = $this->issuerService->eligibleAssignment($portal, $assignmentId);
            if (null !== $this->em->getRepository(OpenBadge3IssuedCredential::class)->findOneBy(['issuer' => $issuer, 'assignmentId' => $assignmentId])) {
                return new JsonResponse(['error' => 'already_issued'], 409, self::HEADERS);
            }
            $this->issuerService->assertNewAcademicAward($issuer, $assignment);
            $preview = $this->issuerService->approval($assignment, true);
            // Only normalized PNG pixels; no existing signed credential or private data.
            $preview['imageBase64'] = base64_encode($preview['png']);
            unset($preview['png']);

            return new JsonResponse($preview, 200, self::HEADERS);
        } catch (InvalidArgumentException|RuntimeException) {
            throw new NotFoundHttpException('The assignment is not eligible.');
        }
    }

    #[Route('/admin/open-badges3-request', name: 'admin_ob3_request', methods: ['POST'], priority: 10)]
    public function submit(Request $request): JsonResponse
    {
        [$portal, $issuer, $actor] = $this->scope($request);
        if (null === $issuer) {
            throw new NotFoundHttpException();
        }
        if (\strlen($request->getContent()) > 4096) {
            throw new BadRequestHttpException('Request too large.');
        }
        $data = $request->toArray();
        $action = $data['action'] ?? null;
        $target = $data['target'] ?? null;
        $hash = $data['approvalHash'] ?? null;
        if (true !== ($data['confirmed'] ?? null) || !\is_string($target) || !\in_array($action, ['issue', 'revoke', 'cancel'], true)
            || ('issue' === $action && (!preg_match('/\A[1-9][0-9]{0,9}\z/D', $target) || !\is_string($hash) || !preg_match('/\A[a-f0-9]{64}\z/D', $hash)))
            || ('revoke' === $action && (!preg_match('/\A[a-f0-9]{64}\z/D', $target) || null !== $hash))
            || ('cancel' === $action && (!preg_match('/\A[a-f0-9]{32}\z/D', $target) || null !== $hash))) {
            throw new BadRequestHttpException('Invalid or unconfirmed credential operation.');
        }

        try {
            if ('cancel' === $action) {
                $this->operations->cancel((int) $portal->getId(), $actor, $target);

                return new JsonResponse(['id' => $target, 'state' => 'cancelled'], 200, self::HEADERS);
            }
            $id = $this->operations->enqueue((int) $portal->getId(), $actor, $action, $target, $hash);

            return new JsonResponse(['id' => $id, 'state' => 'pending'], 202, self::HEADERS);
        } catch (InvalidArgumentException|RuntimeException) {
            return new JsonResponse(['error' => 'operation_unavailable'], 409, self::HEADERS);
        }
    }

    /**
     * @return array{AccessUrl, ?OpenBadge3Issuer, User}
     */
    private function scope(Request $request): array
    {
        $actor = $this->security->getUser();
        if (!$actor instanceof User || !$actor->isActive() || !$this->security->isGranted('ROLE_ADMIN') || !$this->security->isGranted('IS_AUTHENTICATED_FULLY') || $this->security->isGranted('IS_IMPERSONATOR') || !$request->isSecure() || '' !== $request->getBasePath()) {
            throw new AccessDeniedHttpException();
        }
        // Require a registered exact origin, not the AccessUrlHelper fallback.
        $origin = $request->getSchemeAndHttpHost();
        $portals = $this->em->getRepository(AccessUrl::class)->findBy(['url' => [$origin, $origin.'/']]);
        $portal = 1 === \count($portals) ? $portals[0] : null;
        if (!$portal instanceof AccessUrl || rtrim($portal->getUrl(), '/') !== $origin || 1 !== $portal->getActive() || $portal->isLoginOnly() || !$this->operations->canOperate($actor, $portal)) {
            throw new AccessDeniedHttpException();
        }
        $issuer = $this->em->find(OpenBadge3Issuer::class, $portal->getId());
        if (null !== $issuer && (!$issuer instanceof OpenBadge3Issuer || $issuer->getOrigin() !== $origin)) {
            throw new NotFoundHttpException();
        }

        return [$portal, $issuer, $actor];
    }
}
