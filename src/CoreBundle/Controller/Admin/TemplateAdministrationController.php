<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Asset;
use Chamilo\CoreBundle\Entity\MailTemplate;
use Chamilo\CoreBundle\Entity\SystemTemplate;
use Chamilo\CoreBundle\Entity\SystemTemplatePortal;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Helpers\SystemTemplatePortalContext;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\SystemTemplateRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Event;
use MailTemplateManager;
use Security;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

use const ENT_QUOTES;

#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/template-administration-data/{kind}', requirements: ['kind' => 'system|mail'])]
final class TemplateAdministrationController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SystemTemplateRepository $templates,
        private readonly SystemTemplatePortalContext $portalContext,
        private readonly SettingsManager $settingsManager,
        private readonly TranslatorInterface $translator,
        private readonly UserHelper $userHelper,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        private readonly CidReqHelper $cidReqHelper,
        private readonly AccessUrlHelper $accessUrlHelper,
        private readonly StudentViewHelper $studentView,
    ) {}

    #[Route('', name: 'admin_template_administration_list', methods: ['GET'], priority: 10)]
    public function list(string $kind): JsonResponse
    {
        $portal = $this->scope();
        $items = [];
        if ('system' === $kind) {
            $manageable = array_map('intval', $this->templates->createManageableQueryBuilder()->select('template.id')->getQuery()->getSingleColumnResult());
            foreach ($this->templates->createVisibleQueryBuilder()->orderBy('template.title', 'ASC')->getQuery()->getResult() as $template) {
                $items[] = [
                    'id' => $template->getId(),
                    'title' => $this->translator->trans($template->getTitle()),
                    'imageUrl' => $this->templates->getImageUrl($template),
                    'manageable' => \in_array((int) $template->getId(), $manageable, true),
                ];
            }
        } else {
            foreach ($this->em->getRepository(MailTemplate::class)->findBy(['url' => $portal], ['title' => 'ASC', 'id' => 'ASC']) as $template) {
                $items[] = [
                    'id' => $template->getId(),
                    'title' => $template->getTitle(),
                    'type' => $template->getType(),
                    'defaultTemplate' => $template->isDefaultTemplate(),
                    'manageable' => true,
                ];
            }
        }

        return $this->reply(['items' => $items]);
    }

    #[Route('/{id}', name: 'admin_template_administration_detail', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    public function detail(string $kind, int $id): JsonResponse
    {
        $portal = $this->scope();
        if ('system' === $kind) {
            $template = $id ? $this->templates->requireManageable($id) : null;

            return $this->reply([
                'title' => $template?->getTitle() ?? '',
                'comment' => $template?->getComment() ?? '',
                'content' => $template?->getContent() ?? '',
                'imageUrl' => $template ? $this->templates->getImageUrl($template) : null,
                'hasImage' => $template?->hasImage() ?? false,
            ]);
        }
        $template = $id ? $this->mail($id, $portal) : null;
        $types = $this->mailTypes();
        // Keep an existing type editable even if its original file has been removed.
        if ($template && !\in_array($template->getType(), $types, true)) {
            $types[] = $template->getType();
        }

        return $this->reply([
            'title' => $template?->getTitle() ?? '',
            'content' => $template?->getTemplate() ?? '',
            'type' => $template?->getType() ?? ($types[0] ?? ''),
            'types' => $types,
            'createdAt' => $template?->getCreatedAt()?->format('Y-m-d H:i:s'),
            'updatedAt' => $template?->getUpdatedAt()?->format('Y-m-d H:i:s'),
            'syntax' => [
                'tags' => MailTemplateManager::ALLOWED_TAGS,
                'filters' => MailTemplateManager::ALLOWED_FILTERS,
                'functions' => MailTemplateManager::ALLOWED_FUNCTIONS,
            ],
        ]);
    }

    #[Route('/{id}', name: 'admin_template_administration_save', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function save(string $kind, int $id, Request $request): JsonResponse
    {
        $portal = $this->scope();
        if ('system' === $kind) {
            return $this->saveSystem($id, $portal, $request);
        }

        try {
            $data = $request->toArray();
        } catch (JsonException) {
            return $this->reply(['error' => 'Invalid data'], 400);
        }
        $title = $data['title'] ?? null;
        $type = $data['type'] ?? null;
        $content = $data['content'] ?? null;
        if (!\is_string($title) || '' === trim($title) || !\is_string($type) || !\is_string($content)) {
            return $this->reply(['error' => 'Required field'], 422);
        }
        if (mb_strlen($title) > 255 || \strlen($content) > 2000000) {
            return $this->reply(['error' => 'Invalid data'], 422);
        }
        $actor = $this->getUser();
        if (!$actor instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $this->em->wrapInTransaction(function () use ($portal, $id, $actor, $title, $type, $content): void {
            // Serialize default-template changes within one portal.
            $this->em->lock($portal, LockMode::PESSIMISTIC_WRITE);
            $template = $id ? $this->mail($id, $portal) : (new MailTemplate())->initialize($actor, $portal);
            if (!\in_array($type, $this->mailTypes(), true) && (!$id || $template->getType() !== $type)) {
                throw $this->createNotFoundException('Invalid template type.');
            }
            $template->updateContent(trim($title), $type, $content);
            $this->em->persist($template);
        });

        return $this->reply(['saved' => true]);
    }

    #[Route('/{id}/delete', name: 'admin_template_administration_delete', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function delete(string $kind, int $id): JsonResponse
    {
        $portal = $this->scope();
        if ('system' === $kind) {
            $this->em->remove($this->templates->requireManageable($id));
            $this->em->flush();
            $this->logSystemChange();
        } else {
            $this->em->wrapInTransaction(function () use ($portal, $id): void {
                $this->em->lock($portal, LockMode::PESSIMISTIC_WRITE);
                $this->em->remove($this->mail($id, $portal));
            });
        }

        return $this->reply(['deleted' => true]);
    }

    #[Route('/{id}/default', name: 'admin_template_administration_default', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function setDefault(string $kind, int $id): JsonResponse
    {
        $portal = $this->scope();
        if ('mail' !== $kind) {
            throw $this->createNotFoundException();
        }
        $this->em->wrapInTransaction(function () use ($portal, $id): void {
            $this->em->lock($portal, LockMode::PESSIMISTIC_WRITE);
            $template = $this->mail($id, $portal);
            foreach ($this->em->getRepository(MailTemplate::class)->findBy(['url' => $portal, 'type' => $template->getType()]) as $item) {
                $item->setDefaultTemplate($item === $template);
            }
        });

        return $this->reply(['saved' => true]);
    }

    private function saveSystem(int $id, AccessUrl $portal, Request $request): JsonResponse
    {
        $template = $id ? $this->templates->requireManageable($id) : (new SystemTemplate())->setLanguage('');
        $data = $request->request->all();
        $title = $data['title'] ?? null;
        $comment = $data['comment'] ?? null;
        $content = $data['content'] ?? null;
        if (!\is_string($title) || '' === trim($title) || !\is_string($comment) || !\is_string($content) || '' === trim($content)) {
            return $this->reply(['error' => 'Required field'], 422);
        }
        if (\strlen($title) > 2000 || \strlen($comment) > 60000 || \strlen($content) > 2000000) {
            return $this->reply(['error' => 'Invalid data'], 422);
        }
        $file = $request->files->get('template_image');
        $deletePicture = $data['deletePicture'] ?? '0';
        if (!\in_array($deletePicture, ['0', '1'], true) || ($file && '1' === $deletePicture)) {
            return $this->reply(['error' => 'Invalid data'], 422);
        }
        if (null !== $file) {
            if (!$file instanceof UploadedFile || !$file->isValid() || $file->getSize() > 10 * 1024 * 1024
                || !\in_array(strtolower($file->getClientOriginalExtension()), ['jpg', 'jpeg', 'jpe', 'jfif', 'jif', 'png', 'gif', 'webp'], true)
                || !\in_array($file->getMimeType(), ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
                return $this->reply(['error' => 'Invalid format'], 422);
            }
            $dimensions = @getimagesize($file->getPathname());
            if (false === $dimensions || $dimensions[0] * $dimensions[1] > 40000000) {
                return $this->reply(['error' => 'Invalid format'], 422);
            }
        }
        // Retain the document template's stylesheet and viewport metadata, without nesting heads on edits.
        $stylesheet = $this->accessUrlHelper->getRequestBaseUrl().'build/css/bootstrap.css';
        $link = '<link href="'.$stylesheet.'" rel="stylesheet" type="text/css" />'."\n";
        $head = '<meta name="viewport" content="width=device-width, initial-scale=1.0"><title>'
            .htmlspecialchars($title, ENT_QUOTES, 'UTF-8').'</title>'.$link;
        if (!preg_match('/<head(?:\s|>)/i', $content)) {
            $content = '<head>'.$head.'</head>'.$content;
        } elseif (!str_contains($content, $stylesheet)) {
            $content = preg_replace_callback('/<\/head\s*>/i', static fn (): string => $link.'</head>', $content, 1) ?? $content;
        }
        $template->setTitle(trim($title))
            ->setComment(Security::remove_XSS($comment))
            ->setContent(Security::remove_XSS($content, COURSEMANAGERLOWSECURITY))
        ;
        if ($file instanceof UploadedFile) {
            $asset = (new Asset())->setCategory(Asset::SYSTEM_TEMPLATE)->setTitle($file->getClientOriginalName())->setFile($file);
            $template->setImage($asset);
        } elseif ('1' === $deletePicture) {
            // The asset may be shared by other templates; only detach it.
            $template->setImage(null);
        }
        $this->em->persist($template);
        if (!$id) {
            $this->em->persist(new SystemTemplatePortal($template, $portal));
        }
        $this->em->flush();
        $this->logSystemChange();

        return $this->reply(['saved' => true]);
    }

    private function scope(): AccessUrl
    {
        $actor = $this->getUser();
        if (!$actor instanceof User || !$actor->isActive() || !$this->userHelper->isPlatformAdmin() || $this->studentView->isActive()
            || ($this->userHelper->hasRole('ROLE_SESSION_MANAGER') && 'true' === $this->settingsManager->getSetting('limit_session_admin_role', true))
            || $this->cidReqHelper->hasContext()) {
            throw $this->createAccessDeniedException();
        }

        $portal = $this->portalContext->requireCurrent();
        if (1 !== $portal->getActive() || $portal->isLoginOnly()) {
            throw $this->createAccessDeniedException();
        }

        return $portal;
    }

    private function mail(int $id, AccessUrl $portal): MailTemplate
    {
        return $this->em->getRepository(MailTemplate::class)->findOneBy(['id' => $id, 'url' => $portal])
            ?? throw $this->createNotFoundException();
    }

    /**
     * @return list<string>
     */
    private function mailTypes(): array
    {
        $types = [];
        foreach ((new Finder())->files()->in($this->projectDir.'/public/main/template/default/mail')->sortByName() as $file) {
            $types[] = $file->getFilename();
        }

        return array_values(array_unique($types));
    }

    private function logSystemChange(): void
    {
        Event::addEvent(LOG_CONFIGURATION_SETTINGS_CHANGE, LOG_CONFIGURATION_SETTINGS_CATEGORY, 'Templates', DateTimeHelper::nowUtc(), $this->userHelper->getCurrentId());
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
