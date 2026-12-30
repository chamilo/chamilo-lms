<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\Asset;
use Chamilo\CoreBundle\Entity\Skill;
use Chamilo\CoreBundle\Helpers\CreateUploadedFileHelper;
use Chamilo\CoreBundle\Repository\AssetRepository;
use Chamilo\CoreBundle\Security\Authorization\Voter\SkillAdministrationVoter as Permission;
use Chamilo\CoreBundle\Service\Admin\SkillAdministrationGraph;
use Chamilo\CoreBundle\Service\Admin\SkillBadgeImage;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

final class SkillBadgeAdministrationController extends AbstractController
{
    private const string STUDIO_PATH = '/main/inc/lib/javascript/badge-studio/media/';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AssetRepository $assets,
        private readonly SettingsManager $settings,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
    ) {}

    #[Route('/admin/skill-badge-data/info', name: 'admin_skill_badge_info', methods: ['GET'], priority: 10)]
    public function info(): JsonResponse
    {
        $this->denyAccessUnlessGranted(Permission::VIEW);
        $backpack = trim((string) $this->settings->getSetting('skill.openbadges_backpack', true));
        if ('' === $backpack) {
            $backpack = 'https://backpack.openbadges.org/';
        }

        return $this->reply([
            'institution' => (string) $this->settings->getSetting('platform.institution'),
            'backpack' => $backpack,
            'platformUrl' => $this->generateUrl('index', [], UrlGeneratorInterface::ABSOLUTE_URL),
        ]);
    }

    #[Route('/admin/skill-badge-data/{id}', name: 'admin_skill_badge_detail', requirements: ['id' => '[1-9]\d*'], methods: ['GET'], priority: 10)]
    public function detail(int $id): JsonResponse
    {
        return $this->reply($this->data($this->skill($id)));
    }

    #[Route('/admin/skill-badge-data/{id}', name: 'admin_skill_badge_save', requirements: ['id' => '[1-9]\d*'], methods: ['POST'], priority: 10)]
    public function save(int $id, Request $request): JsonResponse
    {
        $skill = $this->skill($id);

        try {
            $this->replace($skill, $request, false);
        } catch (InvalidArgumentException $e) {
            return $this->reply(['error' => $e->getMessage()], 422);
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->logger->error('Skill badge image replacement failed.', ['skill_id' => $id, 'exception_class' => $e::class]);

            return $this->reply(['error' => 'An error occurred. Please try again.'], 500);
        }

        return $this->reply($this->data($skill));
    }

    #[Route('/admin/skill-badge-studio/{id}', name: 'admin_skill_badge_studio', requirements: ['id' => '[1-9]\d*'], methods: ['GET', 'POST'], priority: 10)]
    public function studio(int $id, Request $request): Response
    {
        $skill = $this->skill($id);
        if ($request->isMethod('POST')) {
            try {
                $this->replace($skill, $request, true);
                $this->addFlash('success', $this->translator->trans('Update successful'));

                return $this->redirect('/admin/skill-badges/'.$id.'/edit', Response::HTTP_SEE_OTHER);
            } catch (InvalidArgumentException $e) {
                $this->addFlash('error', $this->translator->trans($e->getMessage()));
            } catch (HttpExceptionInterface $e) {
                throw $e;
            } catch (Throwable $e) {
                $this->logger->error('Skill badge studio replacement failed.', ['skill_id' => $id, 'exception_class' => $e::class]);
                $this->addFlash('error', $this->translator->trans('An error occurred. Please try again.'));
            }

            return $this->redirectToRoute('admin_skill_badge_studio', ['id' => $id], Response::HTTP_SEE_OTHER);
        }

        $data = $this->data($skill);
        $response = $this->render('@ChamiloCore/Admin/skill_badge_studio.html.twig', [
            'skill' => $skill,
            'badge_url' => $data['asset'],
            'current_url' => $this->generateUrl('admin_skill_badge_studio', ['id' => $id]),
            'badge_studio' => [
                'templates' => self::STUDIO_PATH.'images/templates/',
                'masks' => self::STUDIO_PATH.'images/masks/',
                'script' => self::STUDIO_PATH.'js/studio.js',
                'css' => self::STUDIO_PATH.'css/core.css',
            ],
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    private function skill(int $id): Skill
    {
        $this->denyAccessUnlessGranted(Permission::VIEW);
        $skill = $this->em->find(Skill::class, $id);
        if (null === $skill) {
            throw $this->createNotFoundException('Skill not found');
        }
        $this->denyAccessUnlessGranted(Permission::WRITE, $skill);

        return $skill;
    }

    private function replace(Skill $skill, Request $request, bool $allowStudio): void
    {
        $raw = $request->request->all()['badge_studio_image'] ?? '';
        if (!\is_string($raw) || (!$allowStudio && '' !== $raw)) {
            throw new InvalidArgumentException('Invalid badge image');
        }
        $file = $request->files->get('image');
        if ('' !== $raw) {
            // A studio selection supersedes the file input, as in the original designer.
            $png = SkillBadgeImage::fromStudio($raw);
        } elseif ($file instanceof UploadedFile && $file->isValid()) {
            $png = SkillBadgeImage::fromFile($file->getPathname());
        } else {
            throw new InvalidArgumentException('Invalid badge image');
        }
        $asset = (new Asset())->setCategory(Asset::SKILL)->setTitle('skill-badge-'.bin2hex(random_bytes(16)).'.png');
        $upload = CreateUploadedFileHelper::fromString((string) $asset->getTitle(), 'image/png', $png);

        try {
            $asset->setFile($upload);
            $this->em->wrapInTransaction(function () use ($skill, $asset): void {
                SkillAdministrationGraph::lock($this->em);
                $this->em->refresh($skill);
                $this->denyAccessUnlessGranted(Permission::WRITE, $skill);
                // Never remove the old file before commit. Keep historical asset URLs available.
                $this->em->persist($asset);
                $skill->setAsset($asset);
                $this->em->flush();
                $path = (string) $this->assets->getStorage()->resolveUri($asset);
                if ('' === $path || !$this->assets->getFileSystem()->fileExists($path)) {
                    throw new RuntimeException('The replacement badge file is unavailable.');
                }
            });
        } finally {
            // Vich normally consumes the temporary upload. Remove it if an earlier step failed.
            if (is_file($upload->getPathname())) {
                @unlink($upload->getPathname());
            }
        }
    }

    private function data(Skill $skill): array
    {
        $asset = $skill->getAsset();
        $url = null === $asset ? '' : $this->assets->getAssetUrl($asset);
        if (!str_starts_with($url, '/') || str_starts_with($url, '//') || str_contains($url, '\\') || preg_match('/[\x00-\x20\x7f]/', $url)) {
            $url = '';
        }

        return ['id' => $skill->getId(), 'title' => $skill->getTitle(), 'asset' => $url];
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
