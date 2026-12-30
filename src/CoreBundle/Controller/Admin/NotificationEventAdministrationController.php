<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\JustificationDocument;
use Chamilo\CoreBundle\Entity\NotificationEvent;
use Chamilo\CoreBundle\Helpers\NotificationEventAdministrationAccess;
use Chamilo\CoreBundle\Helpers\NotificationEventInput;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Security;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/notification-event-data')]
final class NotificationEventAdministrationController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em
    ) {}

    #[Route('', name: 'admin_notification_event_list', methods: ['GET'], priority: 10)]
    public function list(Request $request): JsonResponse
    {
        NotificationEventAdministrationAccess::requireAccess($request);
        $items = [];
        foreach ($this->em->getRepository(NotificationEvent::class)->findBy([], ['id' => 'ASC']) as $event) {
            $items[] = $this->definition($event);
        }

        return $this->reply(['items' => $items]);
    }

    #[Route('/{id}', name: 'admin_notification_event_detail', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    public function detail(int $id, Request $request): JsonResponse
    {
        NotificationEventAdministrationAccess::requireAccess($request);
        $item = $id ? $this->definition($this->event($id)) : [
            'id' => null, 'title' => '', 'content' => '', 'link' => '', 'persistent' => false,
            'dayDiff' => 0, 'eventType' => '', 'eventId' => null,
        ];
        $justifications = [];
        // The Justification plugin owns these tables and may drop them when uninstalled.
        if ((!$id || NotificationEventInput::JUSTIFICATION_EXPIRATION === $item['eventType']) && $this->hasJustificationDocuments()) {
            foreach ($this->em->getRepository(JustificationDocument::class)->findBy([], ['title' => 'ASC', 'id' => 'ASC']) as $document) {
                $justifications[] = ['value' => $document->getId(), 'label' => $document->getTitle() ?? (string) $document->getId()];
            }
        }

        return $this->reply(['item' => $item, 'justifications' => $justifications]);
    }

    #[Route('/{id}', name: 'admin_notification_event_save', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function save(int $id, Request $request): JsonResponse
    {
        NotificationEventAdministrationAccess::requireAccess($request);

        try {
            $data = $request->toArray();
        } catch (JsonException) {
            return $this->reply(['error' => 'Invalid data'], 400);
        }

        $event = $id ? $this->event($id) : new NotificationEvent();

        try {
            $values = NotificationEventInput::normalize($data);
        } catch (InvalidArgumentException) {
            return $this->reply(['error' => 'Invalid data'], 422);
        }

        if ($id) {
            // The legacy edit form freezes both the event type and justification type.
            if ($values['eventType'] !== $event->getEventType() || $values['eventId'] !== $event->getEventId()) {
                return $this->reply(['error' => 'Invalid data'], 422);
            }
        } else {
            if (NotificationEventInput::JUSTIFICATION_EXPIRATION === $values['eventType']) {
                if (!$values['eventId'] || !$this->hasJustificationDocuments() || !$this->em->find(JustificationDocument::class, $values['eventId'])) {
                    return $this->reply(['error' => 'Invalid data'], 422);
                }
            } elseif (null !== $values['eventId']) {
                return $this->reply(['error' => 'Invalid data'], 422);
            }
            $event->setEventType($values['eventType'])->setEventId($values['eventId']);
            $this->em->persist($event);
        }

        $event->setTitle($values['title'])
            ->setContent(Security::remove_XSS($values['content'], STUDENT))
            ->setLink($values['link'])
            ->setPersistent($values['persistent'] ? 1 : 0)
            ->setDayDiff($values['dayDiff'])
        ;
        $this->em->flush();

        return $this->reply($this->definition($event), $id ? 200 : 201);
    }

    #[Route('/{id}/delete', name: 'admin_notification_event_delete', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function delete(int $id, Request $request): JsonResponse
    {
        NotificationEventAdministrationAccess::requireAccess($request);
        // Existing notification_event_rel_user foreign keys cascade on deletion.
        $this->em->remove($this->event($id));
        $this->em->flush();

        return $this->reply(['deleted' => true]);
    }

    private function hasJustificationDocuments(): bool
    {
        return $this->em->getConnection()->createSchemaManager()->tablesExist(['justification_document']);
    }

    private function event(int $id): NotificationEvent
    {
        return $this->em->find(NotificationEvent::class, $id) ?? throw $this->createNotFoundException();
    }

    /**
     * @return array{id: ?int, title: string, content: string, link: string, persistent: bool, dayDiff: int, eventType: string, eventId: ?int}
     */
    private function definition(NotificationEvent $event): array
    {
        return [
            'id' => $event->getId(),
            'title' => $event->getTitle(),
            'content' => $event->getContent() ?? '',
            'link' => $event->getLink() ?? '',
            'persistent' => 1 === $event->getPersistent(),
            'dayDiff' => $event->getDayDiff() ?? 0,
            'eventType' => $event->getEventType(),
            'eventId' => $event->getEventId(),
        ];
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
