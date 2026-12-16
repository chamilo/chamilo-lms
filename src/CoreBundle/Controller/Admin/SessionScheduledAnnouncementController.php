<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Asset;
use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldValues;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\RowLock;
use Chamilo\CoreBundle\Helpers\ScheduledAnnouncementHelper;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Security\Upload\AntivirusGuard;
use Chamilo\CoreBundle\Service\Announcement\RelativeSessionAnnouncementService;
use Chamilo\CoreBundle\Settings\SettingsManager;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Security;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Validator\ValidatorInterface;

use const FILTER_VALIDATE_INT;

#[IsGranted(new Expression('is_granted("ROLE_ADMIN") or is_granted("ROLE_SESSION_MANAGER")'))]
#[Route('/admin/session-announcements-data/{sessionId}', requirements: ['sessionId' => '\d+'])]
final class SessionScheduledAnnouncementController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly AccessUrlRepository $accessUrlRepository,
        private readonly SettingsManager $settings,
        private readonly RelativeSessionAnnouncementService $relative,
        private readonly ScheduledAnnouncementHelper $fixed,
        private readonly AssetRepository $assets,
        private readonly ValidatorInterface $validator,
        private readonly AntivirusGuard $antivirus,
    ) {}

    #[Route('', name: 'admin_session_announcements_data', methods: ['GET'], priority: 10)]
    public function list(int $sessionId, Request $request): JsonResponse
    {
        [$session, $portal] = $this->context($sessionId, $request);
        $db = $this->em->getConnection();
        $rows = $db->fetchAllAssociative('SELECT a.id, a.subject, a.message, a.date, a.sent FROM scheduled_announcements a WHERE a.session_id = ? AND a.date IS NOT NULL AND NOT EXISTS (SELECT 1 FROM relative_scheduled_announcement r WHERE r.announcement_id = a.id) ORDER BY a.date, a.id', [$sessionId]);
        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->item($row, false);
        }
        foreach ($this->relative->listForSession($sessionId, $portal->getId()) as $row) {
            $items[] = $this->item($row, true);
        }

        $response = $this->json([
            'title' => $session->getTitle(),
            'duration' => (int) $session->getDuration(),
            'start' => $this->iso($session->getAccessStartDate()),
            'end' => $this->iso($session->getAccessEndDate()),
            'attachmentEnabled' => null !== $this->field('attachment'),
            'coachCopyEnabled' => null !== $this->field('send_to_coaches'),
            'tags' => ['((session_name))', '((session_start_date))', '((session_end_date))', '((general_tutor))', '((general_tutor_email))', '((user_complete_name))', '((user_first_name))', '((user_last_name))', '((lp_progress))'],
            'items' => $items,
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    #[Route('', name: 'admin_session_announcements_create', methods: ['POST'])]
    public function create(int $sessionId, Request $request): JsonResponse
    {
        return $this->save($sessionId, null, $request);
    }

    // POST is used for multipart edits so PHP can process uploaded files.
    #[Route('/{id}', name: 'admin_session_announcements_update', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function update(int $sessionId, int $id, Request $request): JsonResponse
    {
        return $this->save($sessionId, $id, $request);
    }

    #[Route('/{id}', name: 'admin_session_announcements_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function delete(int $sessionId, int $id, Request $request): JsonResponse
    {
        [, $portal] = $this->context($sessionId, $request);
        $db = $this->em->getConnection();
        $db->transactional(function () use ($db, $sessionId, $id, $portal): void {
            $this->lockSession($sessionId, $portal->getId());
            $this->owned($sessionId, $id, $portal->getId());
            $db->executeStatement('DELETE FROM extra_field_values WHERE item_id = ? AND field_id IN (SELECT id FROM extra_field WHERE item_type = ?)', [$id, ExtraField::SCHEDULED_ANNOUNCEMENT]);
            $db->delete('scheduled_announcements', ['id' => $id, 'session_id' => $sessionId]);
        });

        return $this->json(['success' => true]);
    }

    #[Route('/run', name: 'admin_session_announcements_run', methods: ['POST'])]
    public function run(int $sessionId, Request $request): JsonResponse
    {
        [, $portal] = $this->context($sessionId, $request);
        $fixed = $this->fixed->sendPendingMessages($portal->getId(), false, $sessionId);
        $relative = $this->relative->dispatch($portal->getId(), $sessionId);

        return $this->json(['fixed' => $fixed, 'relative' => $relative]);
    }

    private function context(int $sessionId, Request $request): array
    {
        $portal = $this->accessUrlHelper->getCurrent();
        $user = $this->getUser();
        $session = $this->em->find(Session::class, $sessionId);
        if (!$portal instanceof AccessUrl || !$user instanceof User || !$session instanceof Session
            || !$user->isActive() || !$this->accessUrlRepository->isUrlActiveForUser($portal, $user)
            || ($this->accessUrlHelper->isMultiple() && rtrim($portal->getUrl(), '/') !== $request->getSchemeAndHttpHost())
            || false === $this->em->getConnection()->fetchOne('SELECT 1 FROM access_url_rel_session WHERE session_id = ? AND access_url_id = ?', [$sessionId, $portal->getId()])) {
            throw $this->createAccessDeniedException();
        }
        $this->settings->setUrl($portal);
        if (!$this->isGranted('ROLE_ADMIN')) {
            // Match session administration: a session manager must manage this session unless the setting permits all.
            if (!$this->isGranted('ROLE_SESSION_MANAGER') || (!$session->hasUserAsSessionAdmin($user) && !\in_array($this->settings->getSetting('session.allow_session_admins_to_manage_all_sessions', true), ['true', true, '1', 1], true))) {
                throw $this->createAccessDeniedException();
            }
            if ($this->isGranted('ROLE_TEACHER') && \in_array($this->settings->getSetting('session.allow_teachers_to_create_sessions', true), ['true', true, '1', 1], true) && !$session->hasUserAsGeneralCoach($user)) {
                throw $this->createAccessDeniedException();
            }
        }
        if (!\in_array($this->settings->getSetting('announcement.allow_scheduled_announcements', true), ['true', true, '1', 1], true)) {
            throw $this->createAccessDeniedException();
        }

        return [$session, $portal];
    }

    private function lockSession(int $sessionId, int $portalId): void
    {
        if (false === $this->em->getConnection()->fetchOne('SELECT s.id FROM session s JOIN access_url_rel_session p ON p.session_id = s.id WHERE s.id = ? AND p.access_url_id = ?'.RowLock::forUpdate($this->em->getConnection()), [$sessionId, $portalId])) {
            throw $this->createAccessDeniedException();
        }
    }

    private function owned(int $sessionId, int $id, int $portalId): array
    {
        $row = $this->em->getConnection()->fetchAssociative('SELECT a.id, a.date, a.sent, r.id AS rule_id, r.access_url_id FROM scheduled_announcements a LEFT JOIN relative_scheduled_announcement r ON r.announcement_id = a.id WHERE a.id = ? AND a.session_id = ?'.RowLock::forUpdate($this->em->getConnection(), 'a'), [$id, $sessionId]);
        if (false === $row || (null !== $row['rule_id'] ? (int) $row['access_url_id'] !== $portalId : null === $row['date'])) {
            throw $this->createNotFoundException();
        }

        return $row;
    }

    private function save(int $sessionId, ?int $id, Request $request): JsonResponse
    {
        [$session, $portal] = $this->context($sessionId, $request);
        $data = $request->request;
        $subject = trim(strip_tags($data->getString('subject')));
        $message = trim((string) Security::remove_XSS($data->getString('message'), COURSEMANAGER));
        $mode = $data->getString('mode');
        $relative = 'enrollment' === $mode;
        $delay = 0;
        $date = null;
        if ('' === $subject || mb_strlen($subject) > 255 || preg_match('/[\r\n]/', $subject) || '' === $message || \strlen($message) > 1000000) {
            throw new BadRequestHttpException('Enter a valid subject and message.');
        }
        if ($relative) {
            $delay = filter_var($data->getString('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => min(36500, (int) $session->getDuration())]]);
            if (!RelativeSessionAnnouncementService::isDurationSession($session) || false === $delay) {
                throw new BadRequestHttpException('Invalid enrollment delay.');
            }
        } elseif ('fixed' === $mode) {
            $raw = $data->getString('date');
            $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $raw, new DateTimeZone('UTC'));
            if (false === $date || $date->format('Y-m-d\TH:i:s\Z') !== $raw) {
                throw new BadRequestHttpException('Invalid dispatch date.');
            }
        } elseif ('session' === $mode) {
            $base = match ($data->getString('reference')) {
                'start' => $session->getAccessStartDate(),
                'end' => $session->getAccessEndDate(),
                default => null,
            };
            $offset = filter_var($data->getString('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 36500]]);
            $direction = $data->getString('direction');
            if (null === $base || false === $offset || !\in_array($direction, ['before', 'after'], true)) {
                throw new BadRequestHttpException('Invalid session date or offset.');
            }
            $date = DateTimeImmutable::createFromInterface($base)->modify(('before' === $direction ? '-' : '+').$offset.' days');
        } else {
            throw new BadRequestHttpException('Invalid schedule type.');
        }
        $file = $request->files->get('attachment');
        $attachmentField = $this->field('attachment');
        if ('1' === $data->getString('removeAttachment') && null === $attachmentField) {
            throw new BadRequestHttpException('Attachment is not available.');
        }
        if (null !== $file && (!$file instanceof UploadedFile || !$file->isValid() || null === $attachmentField || \count($this->validator->validate($file, new File(maxSize: '20M', extensions: ['pdf', 'txt', 'png', 'jpg', 'jpeg', 'docx', 'xlsx', 'pptx']))) > 0)) {
            throw new BadRequestHttpException('Invalid attachment.');
        }
        if ($file instanceof UploadedFile) {
            $this->antivirus->assertPath($file->getPathname(), $file->getClientOriginalName(), 'session_scheduled_announcement');
        }
        $db = $this->em->getConnection();
        $savedId = $db->transactional(function () use ($db, $sessionId, $id, $portal, $subject, $message, $relative, $delay, $date, $data, $file, $attachmentField): int {
            $this->lockSession($sessionId, $portal->getId());
            if ($relative && false === $db->fetchOne('SELECT 1 FROM session WHERE id = ? AND duration > 0 AND duration >= ?', [$sessionId, $delay])) {
                throw new BadRequestHttpException('Invalid enrollment delay.');
            }
            $values = ['subject' => $subject, 'message' => $message, 'date' => $date?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'), 'sent' => !$relative && '1' === $data->getString('sent') ? 1 : 0];
            if (null === $id) {
                $db->insert('scheduled_announcements', $values + ['session_id' => $sessionId]);
                $id = (int) $db->lastInsertId();
                if ($relative) {
                    $db->insert('relative_scheduled_announcement', ['announcement_id' => $id, 'access_url_id' => $portal->getId(), 'delay_days' => $delay, 'created_at' => gmdate('Y-m-d H:i:s')]);
                }
            } else {
                $old = $this->owned($sessionId, $id, $portal->getId());
                if ($relative !== (null !== $old['rule_id'])) {
                    throw new BadRequestHttpException('Cannot change an existing announcement between enrollment and fixed scheduling.');
                }
                $db->update('scheduled_announcements', $values, ['id' => $id]);
                if ($relative) {
                    $db->update('relative_scheduled_announcement', ['delay_days' => $delay], ['id' => $old['rule_id']]);
                }
            }
            if (null !== $attachmentField && ($file instanceof UploadedFile || '1' === $data->getString('removeAttachment'))) {
                $db->delete('extra_field_values', ['item_id' => $id, 'field_id' => $attachmentField->getId()]);
                if ($file instanceof UploadedFile) {
                    $name = $this->attachmentName($file->getClientOriginalName());
                    // Vich uses the title as the physical filename. Never reuse another asset's path.
                    $asset = (new Asset())->setCategory(Asset::EXTRA_FIELD);
                    $asset->setTitle($asset->getId()->toRfc4122().'-'.$name)->setFile($file);
                    $value = (new ExtraFieldValues())->setField($attachmentField)->setItemId($id)->setFieldValue('1')->setAsset($asset);
                    $this->em->persist($asset);
                    $this->em->persist($value);
                    $this->em->flush();
                }
            }
            $coachField = $this->field('send_to_coaches');
            if (!$relative && null !== $coachField) {
                $db->delete('extra_field_values', ['item_id' => $id, 'field_id' => $coachField->getId()]);
                $value = (new ExtraFieldValues())->setField($coachField)->setItemId($id)->setFieldValue('1' === $data->getString('coachCopy') ? '1' : '0');
                $this->em->persist($value);
                $this->em->flush();
            }

            return $id;
        });

        return $this->json(['id' => $savedId], null === $id ? 201 : 200);
    }

    private function field(string $variable): ?ExtraField
    {
        $field = $this->em->getRepository(ExtraField::class)->findOneBy(['itemType' => ExtraField::SCHEDULED_ANNOUNCEMENT, 'variable' => $variable]);
        if (!$field instanceof ExtraField || $field->getValueType() !== ('attachment' === $variable ? ExtraField::FIELD_TYPE_FILE : ExtraField::FIELD_TYPE_CHECKBOX) || (!$this->isGranted('ROLE_ADMIN') && !$field->isVisibleToSelf())) {
            return null;
        }

        return $field;
    }

    private function item(array $row, bool $relative): array
    {
        $attachment = null;
        $field = $this->field('attachment');
        if (null !== $field) {
            $value = $this->em->getRepository(ExtraFieldValues::class)->findOneBy(['field' => $field, 'itemId' => (int) $row['id']], ['id' => 'ASC']);
            if (null !== $value?->getAsset()) {
                $asset = $value->getAsset();
                $url = $this->assets->getAssetUrl($asset);
                if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
                    $attachment = ['name' => $this->attachmentName($asset->getOriginalName() ?: ($asset->getTitle() ?? '')), 'url' => $url];
                }
            }
        }
        $coach = $this->field('send_to_coaches');
        $copy = null === $coach ? null : $this->em->getRepository(ExtraFieldValues::class)->findOneBy(['field' => $coach, 'itemId' => (int) $row['id']]);

        return ['id' => (int) $row['id'], 'subject' => $row['subject'], 'message' => (string) Security::remove_XSS($row['message'], COURSEMANAGER), 'mode' => $relative ? 'enrollment' : 'fixed', 'date' => $relative ? null : $this->iso(new DateTimeImmutable($row['date'], new DateTimeZone('UTC'))), 'days' => $relative ? (int) $row['delay_days'] : 0, 'sent' => !$relative && (bool) $row['sent'], 'delivered' => $relative ? (int) $row['delivered'] : null, 'unresolved' => $relative ? (int) $row['unresolved'] : null, 'attachment' => $attachment, 'coachCopy' => '1' === $copy?->getFieldValue()];
    }

    private function attachmentName(string $name): string
    {
        $name = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename($name));

        return substr($name ?: 'attachment', -180);
    }

    private function iso(?DateTimeInterface $date): ?string
    {
        return null === $date ? null : DateTimeImmutable::createFromInterface($date)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
