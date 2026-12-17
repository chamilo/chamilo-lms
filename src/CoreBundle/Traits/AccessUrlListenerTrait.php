<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Traits;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

trait AccessUrlListenerTrait
{
    protected ?AccessUrl $accessUrl = null;

    public function getAccessUrl(EntityManagerInterface $em, RequestStack $request): ?AccessUrl
    {
        // Resolve the portal in the current identity map, not a previous request's entity.
        $this->accessUrl = null;
        $currentRequest = $request->getCurrentRequest();
        if (null === $currentRequest || !$currentRequest->hasSession()) {
            return null;
        }

        $id = (int) $currentRequest->getSession()->get('access_url_id');
        if (0 === $id) {
            return null;
        }

        $this->accessUrl = $em->getRepository(AccessUrl::class)->find($id);

        return $this->accessUrl;
    }
}
