<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller\Admin;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\SearchEngineField;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CoreBundle\Helpers\StudentViewHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Search\SpecificSearchFieldCode;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/specific-search-field-data')]
final class SpecificSearchFieldController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccessUrlHelper $accessUrls,
        private readonly AccessUrlRepository $urls,
        private readonly SettingsManager $settingsManager,
        private readonly UserHelper $userHelper,
        private readonly CidReqHelper $cidReqHelper,
        private readonly StudentViewHelper $studentView,
    ) {}

    #[Route('', name: 'admin_specific_search_field_list', methods: ['GET'], priority: 10)]
    public function list(Request $request): JsonResponse
    {
        $this->scope($request);
        $items = [];
        foreach ($this->em->getRepository(SearchEngineField::class)->findBy([], ['title' => 'ASC', 'id' => 'ASC']) as $field) {
            $items[] = $this->definition($field);
        }

        return $this->reply(['items' => $items]);
    }

    #[Route('/{id}', name: 'admin_specific_search_field_detail', requirements: ['id' => '\d+'], methods: ['GET'], priority: 10)]
    public function detail(int $id, Request $request): JsonResponse
    {
        $this->scope($request);

        return $this->reply($this->definition($this->field($id)));
    }

    #[Route('/{id}', name: 'admin_specific_search_field_save', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function save(int $id, Request $request): JsonResponse
    {
        $this->scope($request);

        try {
            $data = $request->toArray();
        } catch (JsonException) {
            return $this->reply(['error' => 'An error occurred'], 400);
        }
        $name = $data['title'] ?? null;
        if (!\is_string($name) || '' === trim($name)) {
            return $this->reply(['error' => 'Required field'], 422);
        }
        $name = trim($name);
        if (mb_strlen($name) > 20 || !preg_match('/^[\p{L}\p{N}._-]+$/uD', $name)) {
            return $this->reply(['error' => 'Only letters and numbers allowed'], 422);
        }
        if ($id) {
            $field = $this->field($id);
        } else {
            $used = [];
            foreach ($this->em->getRepository(SearchEngineField::class)->findAll() as $existing) {
                $used[] = $existing->getCode();
            }
            $code = SpecificSearchFieldCode::allocate($name, $used);
            if (null === $code) {
                return $this->reply(['error' => 'No available search field codes.'], 409);
            }
            $field = (new SearchEngineField())->setCode($code);
            $this->em->persist($field);
        }
        // Existing prefixes are immutable in the administration form.
        $field->setTitle($name);

        try {
            $this->em->flush();
        } catch (UniqueConstraintViolationException) {
            return $this->reply(['error' => 'An error occurred. Please try again.'], 409);
        }

        return $this->reply($this->definition($field), $id ? 200 : 201);
    }

    #[Route('/{id}/delete', name: 'admin_specific_search_field_delete', requirements: ['id' => '\d+'], methods: ['POST'], priority: 10)]
    public function delete(int $id, Request $request): JsonResponse
    {
        $this->scope($request);
        $this->em->remove($this->field($id));
        $this->em->flush();

        return $this->reply(['deleted' => true]);
    }

    private function field(int $id): SearchEngineField
    {
        return $this->em->find(SearchEngineField::class, $id) ?? throw $this->createNotFoundException();
    }

    /**
     * @return array{id: int|null, code: string, title: string}
     */
    private function definition(SearchEngineField $field): array
    {
        return ['id' => $field->getId(), 'code' => $field->getCode(), 'title' => $field->getTitle()];
    }

    private function scope(Request $request): void
    {
        $actor = $this->getUser();
        $url = $this->accessUrls->getCurrent();
        if (!$actor instanceof User || !$actor->isActive() || !$url instanceof AccessUrl || null === $url->getId()
            || !$this->urls->isUrlActiveForUser($url, $actor)
            || ($this->urls->count([]) > 1 && $url->getUrl() !== $request->getSchemeAndHttpHost().'/')
            || !$this->accessUrls->isLegacyContextOf($actor, $url)
            || !$this->userHelper->isPlatformAdmin() || $this->studentView->isActive()
            || ($this->userHelper->hasRole('ROLE_SESSION_MANAGER') && 'true' === $this->settingsManager->getSetting('limit_session_admin_role', true))
            || $this->cidReqHelper->hasContext()
        ) {
            throw $this->createAccessDeniedException();
        }
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
