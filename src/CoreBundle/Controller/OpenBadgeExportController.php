<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\OpenBadge3IssuedCredential;
use Chamilo\CoreBundle\Entity\OpenBadge3Issuer;
use Chamilo\CoreBundle\Entity\SkillRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Service\Badge\OpenBadgeExportPolicy;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final readonly class OpenBadgeExportController
{
    public function __construct(
        private EntityManagerInterface $em,
        private Security $security,
        private OpenBadgeExportPolicy $policy,
        private AccessUrlHelper $accessUrlHelper,
    ) {}

    #[Route('/open-badges/exports/{id}.{format}', name: 'chamilo_ob_version_download', requirements: ['id' => '[1-9][0-9]*', 'format' => 'png|jwt'], methods: ['GET', 'HEAD'])]
    #[IsGranted('ROLE_USER')]
    public function download(Request $request, int $id, string $format): Response
    {
        $version = $request->query->get('version', '3');
        $user = $this->security->getUser();
        if (!\in_array($version, ['1', '2', '3'], true) || ('jwt' === $format && '3' !== $version) || !$user instanceof User || !$user->isActive() || User::ANONYMOUS === $user->getStatus() || $this->security->isGranted('IS_IMPERSONATOR')) {
            throw new NotFoundHttpException();
        }
        $portalId = $this->accessUrlHelper->getCurrentId();
        $portal = $this->em->find(AccessUrl::class, $portalId);
        if (!$portal instanceof AccessUrl || 1 !== $portal->getActive() || $portal->isLoginOnly() || rtrim($portal->getUrl(), '/') !== $request->getSchemeAndHttpHost().$request->getBasePath()) {
            throw new NotFoundHttpException();
        }
        $issue = $this->em->find(SkillRelUser::class, $id);
        if (!$issue instanceof SkillRelUser || $issue->getUser()->getId() !== $user->getId() || (string) $issue->getUser()->getUuid() !== (string) $user->getUuid()
            || null === $this->em->getRepository(AccessUrlRelUser::class)->findOneBy(['user' => $user, 'url' => $portalId]) || !$this->policy->legacyAllowed($issue, $portalId)) {
            throw new NotFoundHttpException();
        }

        if ('3' === $version) {
            $issuer = $this->em->find(OpenBadge3Issuer::class, $portalId);
            if (!$request->isSecure() || '' !== $request->getBasePath() || !$issuer instanceof OpenBadge3Issuer || $issuer->getOrigin() !== $request->getSchemeAndHttpHost()) {
                throw new NotFoundHttpException();
            }
            $record = $this->em->getRepository(OpenBadge3IssuedCredential::class)->findOneBy(['issuer' => $issuer, 'assignmentId' => $id]);
            if (!$record instanceof OpenBadge3IssuedCredential || !$record->belongsTo($user) || null !== $record->getRevokedAt()) {
                throw new NotFoundHttpException();
            }

            return new RedirectResponse('/open-badges/credentials/'.$record->getToken().'.'.$format, 302, ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer']);
        }

        try {
            $png = $this->policy->bakeLegacy($issue, $portalId, (int) $version);
        } catch (InvalidArgumentException|RuntimeException $exception) {
            throw new ServiceUnavailableHttpException(null, 'The badge metadata or image is unavailable.', $exception);
        }

        return new Response($png, 200, [
            'Content-Type' => 'image/png',
            'Content-Disposition' => 'attachment; filename="open-badge-v'.$version.'-'.$id.'.png"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
