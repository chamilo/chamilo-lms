<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\EventSubscriber;

use Chamilo\CoreBundle\Entity\AbstractResource;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Security\CourseToolAccess\CourseToolAccessPolicy;
use Chamilo\CourseBundle\Entity\CForum;
use Chamilo\CourseBundle\Entity\CForumAttachment;
use Chamilo\CourseBundle\Entity\CForumCategory;
use Chamilo\CourseBundle\Entity\CForumPost;
use Chamilo\CourseBundle\Entity\CForumThread;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class CourseToolAccessSubscriber implements EventSubscriberInterface
{
    public const string BLOCKED_HEADER = 'X-Chamilo-Course-Tool-Blocked';

    private const array FORUM_RESOURCES = [
        'forums' => CForum::class,
        'forum_categories' => CForumCategory::class,
        'forum_threads' => CForumThread::class,
        'forum_posts' => CForumPost::class,
        'forum_attachments' => CForumAttachment::class,
    ];

    public function __construct(
        private Security $security,
        private CourseToolAccessPolicy $policy,
        private EntityManagerInterface $entityManager,
        private TranslatorInterface $translator,
    ) {}

    public static function getSubscribedEvents(): array
    {
        // CidReqListener (6) resolves the context; API Platform reads at 4.
        return [KernelEvents::REQUEST => ['onRequest', 5]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || $event->hasResponse()) {
            return;
        }
        $request = $event->getRequest();
        $path = $request->getPathInfo();
        $legacy = $request->request->getBoolean('load_legacy');
        $api = 1 === preg_match('#^/api/(?:forums|forum(?:_[a-z_]+)?)(?:/|\.|$)#D', $path);
        if ('GET' === $request->getMethod() && '/api/forum/action-token' === $path) {
            return;
        }
        $web = str_starts_with($path, '/resources/forum/');
        $legacyForum = $legacy && (str_starts_with($path, '/main/forum/') || str_contains($request->getScriptName(), '/main/forum/'));
        if ((!$api && !$web && !$legacyForum) || $this->security->isGranted('ROLE_ADMIN')) {
            return;
        }
        $user = $this->security->getUser();
        $user = $user instanceof User ? $user : null;
        $denied = $this->policy->deniedForumCourseIds($user);
        if ([] === $denied) {
            return;
        }

        // Never trust the cid query string or a stale PHP session directly.
        $courseId = (int) $request->attributes->get(CidReqHelper::COURSE_ID_ATTRIBUTE, 0);
        $blocked = !$this->policy->canAccessForum($courseId, $user);
        if (!$blocked && $api && preg_match('#^/api/([a-z_]+)/(\d+)(?:/|\.|$)#D', $path, $matches) && isset(self::FORUM_RESOURCES[$matches[1]])) {
            $resource = $this->entityManager->getRepository(self::FORUM_RESOURCES[$matches[1]])->find((int) $matches[2]);
            if ($resource instanceof AbstractResource && null !== $resource->getResourceNode()) {
                $blocked = !$this->policy->canAccessNode($resource->getResourceNode(), $user);
            }
        }
        if (!$blocked) {
            return;
        }

        $message = $this->translator->trans('You are not allowed to access this course tool.');
        $response = $api || $request->isXmlHttpRequest()
            ? new JsonResponse(['error' => 'course_tool_access_denied', 'message' => $message], 403)
            : new Response($message, 403, ['Content-Type' => 'text/plain; charset=UTF-8']);
        $response->headers->set(self::BLOCKED_HEADER, '1');
        $response->headers->set('Cache-Control', 'private, no-store');
        $event->setResponse($response);
    }
}
