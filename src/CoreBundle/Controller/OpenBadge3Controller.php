<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Component\Badge\OpenBadge3Credential;
use Chamilo\CoreBundle\Component\Badge\OpenBadge3Png;
use Chamilo\CoreBundle\Component\Badge\OpenBadge3StatusList;
use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\OpenBadge3IssuedCredential;
use Chamilo\CoreBundle\Entity\OpenBadge3Issuer;
use Chamilo\CoreBundle\Entity\OpenBadge3SigningKey;
use Chamilo\CoreBundle\Entity\SkillRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Service\Badge\OpenBadgeExportPolicy;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use const DATE_ATOM;

/** Public documents contain no credential owner data. Signed credentials remain owner-only. */
final readonly class OpenBadge3Controller
{
    private const int PAGE_SIZE = 20;

    private const array HEADERS = [
        'Cache-Control' => 'private, no-store',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private Security $security
    ) {}

    #[Route('/.well-known/open-badges/issuer', name: 'chamilo_ob3_issuer', methods: ['GET', 'HEAD'])]
    public function issuer(Request $request): JsonResponse
    {
        $issuer = $this->resolveIssuer($request);

        return new JsonResponse([
            '@context' => OpenBadge3Credential::CONTEXT,
            'id' => $issuer->getIssuerId(),
            'type' => ['Profile'],
            'name' => $issuer->getName(),
            'url' => $issuer->getOrigin().'/',
        ], 200, self::HEADERS + ['Content-Type' => 'application/ld+json']);
    }

    #[Route('/.well-known/jwks.json', name: 'chamilo_ob3_jwks', methods: ['GET', 'HEAD'])]
    public function jwks(Request $request): JsonResponse
    {
        $issuer = $this->resolveIssuer($request);

        $keys = [$issuer->getPublicJwk() + ['iss' => $issuer->getIssuerId()]];
        foreach ($this->em->getRepository(OpenBadge3SigningKey::class)->findBy(['portalId' => $issuer->getPortalId()]) as $historical) {
            $jwk = $historical->getPublicJwk();
            if ($jwk['kid'] !== $issuer->getKeyId()) {
                $keys[] = $jwk + ['iss' => $issuer->getIssuerId()];
            }
        }

        return new JsonResponse(['keys' => $keys], 200, self::HEADERS + ['Content-Type' => 'application/jwk-set+json']);
    }

    #[Route('/.well-known/open-badges/keys/{fingerprint}', name: 'chamilo_ob3_key', requirements: ['fingerprint' => '[a-f0-9]{64}'], methods: ['GET', 'HEAD'])]
    public function key(Request $request, string $fingerprint): JsonResponse
    {
        $issuer = $this->resolveIssuer($request);
        $jwk = $issuer->getPublicJwk();
        if (!hash_equals(OpenBadge3Issuer::fingerprint($jwk), $fingerprint)) {
            $historical = $this->em->find(OpenBadge3SigningKey::class, $fingerprint);
            if (!$historical instanceof OpenBadge3SigningKey || $historical->getPortalId() !== $issuer->getPortalId()) {
                throw new NotFoundHttpException();
            }
            $jwk = $historical->getPublicJwk();
        }

        return new JsonResponse($jwk + ['iss' => $issuer->getIssuerId()], 200, self::HEADERS + ['Content-Type' => 'application/jwk+json']);
    }

    #[Route('/.well-known/open-badges/status/1', name: 'chamilo_ob3_status', methods: ['GET', 'HEAD'])]
    public function status(Request $request): Response
    {
        $issuer = $this->resolveIssuer($request);
        if (!$issuer->hasFreshStatus(new DateTimeImmutable())) {
            return new Response('Status list is unavailable or expired.', 503, self::HEADERS + ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        return new Response($issuer->getStatusJwt(), 200, self::HEADERS + ['Content-Type' => 'application/vc+jwt']);
    }

    #[Route('/.well-known/open-badges/achievements/{key}', name: 'chamilo_ob3_achievement', requirements: ['key' => '[a-f0-9]{64}'], methods: ['GET', 'HEAD'])]
    public function achievement(Request $request, string $key): JsonResponse
    {
        $row = $this->publicSnapshot($request, $key, false);

        return new JsonResponse(['@context' => OpenBadge3Credential::CONTEXT] + $row['achievement'], 200, self::HEADERS + ['Content-Type' => 'application/ld+json']);
    }

    #[Route('/.well-known/open-badges/achievements/{key}.png', name: 'chamilo_ob3_image', requirements: ['key' => '[a-f0-9]{64}'], methods: ['GET', 'HEAD'])]
    public function image(Request $request, string $key): Response
    {
        $row = $this->publicSnapshot($request, $key, true);
        $png = base64_decode($row['imageBase64'], true);
        if (false === $png) {
            throw new NotFoundHttpException();
        }

        return new Response($png, 200, self::HEADERS + ['Content-Type' => 'image/png']);
    }

    #[Route('/open-badges/credentials', name: 'chamilo_ob3_mine', methods: ['GET', 'HEAD'])]
    #[IsGranted('ROLE_USER')]
    public function mine(Request $request): JsonResponse
    {
        $user = $this->requireActiveOwner();
        $page = $request->query->getInt('page', 1);
        $courseId = $request->query->getInt('courseId');
        $sessionId = $request->query->getInt('sessionId');
        if ($page < 1 || $page > intdiv(OpenBadge3StatusList::SIZE + self::PAGE_SIZE - 1, self::PAGE_SIZE) || $courseId < 0 || $sessionId < 0 || (0 === $courseId && 0 !== $sessionId)) {
            throw new BadRequestHttpException('Invalid badge listing parameters.');
        }

        try {
            $issuer = $this->resolveIssuer($request);
        } catch (NotFoundHttpException) {
            // An unconfigured portal must not change the existing OB2 interface.
            return new JsonResponse(['available' => false, 'items' => [], 'page' => 1, 'hasMore' => false], 200, self::HEADERS);
        }
        $this->requirePortalMembership($user, $issuer);

        // Read only the owner's immutable public achievement snapshot and ledger metadata.
        // The listing query excludes credential blobs; compatibility checks read ledger records server-side.
        $dql = 'SELECT c.token AS token, c.assignmentId AS assignmentId, c.achievementKey AS achievementKey, c.achievement AS achievement, c.issuedAt AS issuedAt, c.revokedAt AS revokedAt'
            .' FROM '.OpenBadge3IssuedCredential::class.' c WHERE c.issuer = :issuer AND c.ownerId = :owner AND c.ownerUuid = :uuid';
        if ($courseId > 0) {
            // Course filtering is a convenience for Gradebook, not a grant of access.
            // A removed source award remains visible in the owner's unfiltered history.
            $dql .= ' AND c.assignmentId IN (SELECT s.id FROM '.SkillRelUser::class.' s WHERE s.user = :owner AND s.course = :course'
                .($sessionId > 0 ? ' AND s.session = :session)' : ' AND s.session IS NULL)');
        }
        $query = $this->em->createQuery($dql.' ORDER BY c.issuedAt DESC, c.token DESC')
            ->setParameter('issuer', $issuer->getPortalId())
            ->setParameter('owner', (int) $user->getId())
            ->setParameter('uuid', (string) $user->getUuid())
            ->setFirstResult(($page - 1) * self::PAGE_SIZE)
            ->setMaxResults(self::PAGE_SIZE + 1)
        ;
        if ($courseId > 0) {
            $query->setParameter('course', $courseId);
            if ($sessionId > 0) {
                $query->setParameter('session', $sessionId);
            }
        }
        $rows = $query->getArrayResult();
        $freshStatus = $issuer->hasFreshStatus(new DateTimeImmutable());
        $items = [];
        foreach (\array_slice($rows, 0, self::PAGE_SIZE) as $row) {
            $token = $row['token'];
            $legacyLinks = [];
            if (null === $row['revokedAt']) {
                $issue = $this->em->find(SkillRelUser::class, $row['assignmentId']);
                if ($issue instanceof SkillRelUser && $issue->getUser()->getId() === $user->getId() && (string) $issue->getUser()->getUuid() === (string) $user->getUuid()
                    && (new OpenBadgeExportPolicy($this->em))->legacyAllowed($issue, $issuer->getPortalId())) {
                    $base = '/open-badges/exports/'.$issue->getId().'.png';
                    $legacyLinks = ['v1' => $base.'?version=1', 'v2' => $base.'?version=2'];
                }
            }
            $items[] = [
                'token' => $token,
                'assignmentId' => (int) $row['assignmentId'],
                'title' => $row['achievement']['name'],
                'imageUrl' => '/.well-known/open-badges/achievements/'.$row['achievementKey'].'.png',
                'issuedAt' => $row['issuedAt']->format(DATE_ATOM),
                'revokedAt' => $row['revokedAt']?->format(DATE_ATOM),
                'status' => null !== $row['revokedAt'] ? 'revoked' : ($freshStatus ? 'not_revoked' : 'unavailable'),
                'jwtUrl' => '/open-badges/credentials/'.$token.'.jwt',
                'pngUrl' => '/open-badges/credentials/'.$token.'.png',
                'legacyLinks' => $legacyLinks,
            ];
        }

        return new JsonResponse([
            'available' => true,
            'issuerName' => $issuer->getName(),
            'items' => $items,
            'page' => $page,
            'hasMore' => \count($rows) > self::PAGE_SIZE,
        ], 200, self::HEADERS);
    }

    #[Route('/open-badges/credentials/{token}.{format}', name: 'chamilo_ob3_download', requirements: ['token' => '[a-f0-9]{64}', 'format' => 'jwt|png'], methods: ['GET', 'HEAD'])]
    #[IsGranted('ROLE_USER')]
    public function download(Request $request, string $token, string $format): Response
    {
        $issuer = $this->resolveIssuer($request);
        $user = $this->requireActiveOwner();
        $this->requirePortalMembership($user, $issuer);
        $record = $this->em->find(OpenBadge3IssuedCredential::class, $token);
        if (!$record instanceof OpenBadge3IssuedCredential || $record->getIssuer()->getPortalId() !== $issuer->getPortalId() || !$record->belongsTo($user)) {
            throw new NotFoundHttpException();
        }
        $content = 'jwt' === $format ? $record->getJwt() : OpenBadge3Png::bake($record->getImage(), $record->getJwt());

        return new Response($content, 200, self::HEADERS + [
            'Content-Type' => 'jwt' === $format ? 'application/vc+jwt' : 'image/png',
            'Content-Disposition' => 'attachment; filename="'.$record->getDownloadFilename($format).'"',
        ]);
    }

    private function requireActiveOwner(): User
    {
        $user = $this->security->getUser();
        if (!$user instanceof User || !$user->isActive() || User::ANONYMOUS === $user->getStatus() || $this->security->isGranted('IS_IMPERSONATOR')) {
            throw new NotFoundHttpException();
        }

        return $user;
    }

    private function requirePortalMembership(User $user, OpenBadge3Issuer $issuer): void
    {
        if (null === $this->em->getRepository(AccessUrlRelUser::class)->findOneBy(['user' => $user, 'url' => $issuer->getPortalId()])) {
            throw new NotFoundHttpException();
        }
    }

    private function resolveIssuer(Request $request): OpenBadge3Issuer
    {
        // Never use AccessUrlHelper's fallback or an unregistered origin.
        if (!$request->isSecure() || '' !== $request->getBasePath()) {
            throw new NotFoundHttpException();
        }
        $origin = $request->getSchemeAndHttpHost();
        $issuer = $this->em->getRepository(OpenBadge3Issuer::class)->findOneBy(['origin' => $origin]);
        if (!$issuer instanceof OpenBadge3Issuer || $issuer->getOrigin() !== $origin) {
            throw new NotFoundHttpException();
        }
        $portal = $this->em->find(AccessUrl::class, $issuer->getPortalId());
        if (!$portal instanceof AccessUrl || 1 !== $portal->getActive() || $portal->isLoginOnly() || $origin !== rtrim($portal->getUrl(), '/')) {
            throw new NotFoundHttpException();
        }

        return $issuer;
    }

    private function publicSnapshot(Request $request, string $key, bool $image): array
    {
        $issuer = $this->resolveIssuer($request);
        // Project only the public achievement or image field, never the credential itself.
        $field = $image ? 'imageBase64' : 'achievement';
        $row = $this->em->createQuery('SELECT c.'.$field.' AS '.$field.' FROM '.OpenBadge3IssuedCredential::class.' c WHERE c.issuer = :issuer AND c.achievementKey = :key')
            ->setParameter('issuer', $issuer)->setParameter('key', $key)->setMaxResults(1)->getOneOrNullResult()
        ;
        if (!\is_array($row)) {
            throw new NotFoundHttpException();
        }

        return $row;
    }
}
