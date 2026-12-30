<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller;

use Chamilo\CoreBundle\Entity\ContactCategory;
use Chamilo\CoreBundle\Form\ContactCategoryType;
use Chamilo\CoreBundle\Security\Authorization\Voter\ContactCategoryVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ContactCategoryVoter::MANAGE)]
class ContactCategoryController extends AbstractController
{
    #[Route('/contact/category/', name: 'chamilo_contact_category_index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->redirect('/admin/contact-categories');
    }

    #[Route('/contact/category/new', name: 'chamilo_contact_category_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $entityManager): Response
    {
        if ($request->isMethod('GET')) {
            return $this->redirect('/admin/contact-categories/create');
        }

        $contactCategory = new ContactCategory();
        $form = $this->createForm(ContactCategoryType::class, $contactCategory);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->persist($contactCategory);
            $entityManager->flush();

            return $this->redirectToRoute('chamilo_contact_category_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('@ChamiloCore/ContactCategory/new.html.twig', [
            'contact_category' => $contactCategory,
            'form' => $form,
        ]);
    }

    #[Route('/contact/category/{id}', name: 'chamilo_contact_category_show', methods: ['GET'])]
    public function show(ContactCategory $contactCategory): Response
    {
        return $this->redirect('/admin/contact-categories/'.$contactCategory->getId());
    }

    #[Route('/contact/category/{id}/edit', name: 'chamilo_contact_category_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, ContactCategory $contactCategory, EntityManagerInterface $entityManager): Response
    {
        if ($request->isMethod('GET')) {
            return $this->redirect('/admin/contact-categories/'.$contactCategory->getId().'/edit');
        }

        $form = $this->createForm(ContactCategoryType::class, $contactCategory);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();

            return $this->redirectToRoute('chamilo_contact_category_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('@ChamiloCore/ContactCategory/edit.html.twig', [
            'contact_category' => $contactCategory,
            'form' => $form,
        ]);
    }

    #[Route('/contact/category/{id}', name: 'chamilo_contact_category_delete', methods: ['POST'])]
    public function delete(Request $request, ContactCategory $contactCategory, EntityManagerInterface $entityManager): Response
    {
        if ($this->isCsrfTokenValid('delete'.$contactCategory->getId(), $request->request->get('_token'))) {
            $entityManager->remove($contactCategory);
            $entityManager->flush();
        }

        return $this->redirectToRoute('chamilo_contact_category_index', [], Response::HTTP_SEE_OTHER);
    }

    #[Route('/admin/contact-category-data', name: 'admin_contact_category_list', methods: ['GET'], priority: 10)]
    public function listData(EntityManagerInterface $entityManager): JsonResponse
    {
        $categories = $entityManager->getRepository(ContactCategory::class)->findBy([], ['title' => 'ASC', 'id' => 'ASC']);

        return $this->reply(['items' => array_map($this->definition(...), $categories)]);
    }

    #[Route('/admin/contact-category-data/{id}', name: 'admin_contact_category_detail', requirements: ['id' => '[1-9]\d*'], methods: ['GET'], priority: 10)]
    public function detailData(int $id, EntityManagerInterface $entityManager): JsonResponse
    {
        return $this->reply($this->definition($this->findCategory($id, $entityManager)));
    }

    #[Route('/admin/contact-category-data/{id}', name: 'admin_contact_category_save', requirements: ['id' => '0|[1-9]\d*'], methods: ['POST'], priority: 10)]
    public function saveData(int $id, Request $request, EntityManagerInterface $entityManager): JsonResponse
    {
        try {
            $data = $request->toArray();
        } catch (JsonException) {
            return $this->reply(['error' => 'Invalid data'], 400);
        }

        if (2 !== \count($data) || !\is_string($data['title'] ?? null) || !\is_string($data['email'] ?? null)) {
            return $this->reply(['error' => 'Invalid data'], 422);
        }

        $category = 0 === $id ? new ContactCategory() : $this->findCategory($id, $entityManager);
        // The central CsrfProtectionListener protects this routed JSON POST.
        // Legacy Twig form submissions retain their existing form token.
        $form = $this->createForm(ContactCategoryType::class, $category, ['csrf_protection' => false]);
        $form->submit($data);

        if (!$form->isValid()) {
            $errors = [];
            foreach (['title', 'email'] as $field) {
                foreach ($form->get($field)->getErrors(true) as $error) {
                    $errors[$field][] = $error->getMessage();
                }
            }

            return $this->reply(['error' => 'Invalid data', 'errors' => $errors], 422);
        }

        if (0 === $id) {
            $entityManager->persist($category);
        }
        $entityManager->flush();

        return $this->reply($this->definition($category), 0 === $id ? 201 : 200);
    }

    #[Route('/admin/contact-category-data/{id}/delete', name: 'admin_contact_category_delete', requirements: ['id' => '[1-9]\d*'], methods: ['POST'], priority: 10)]
    public function deleteData(int $id, EntityManagerInterface $entityManager): JsonResponse
    {
        $entityManager->remove($this->findCategory($id, $entityManager));
        $entityManager->flush();

        return $this->reply(['deleted' => true]);
    }

    private function findCategory(int $id, EntityManagerInterface $entityManager): ContactCategory
    {
        return $entityManager->find(ContactCategory::class, $id) ?? throw $this->createNotFoundException();
    }

    /**
     * @return array{id: int|null, title: string, email: string}
     */
    private function definition(ContactCategory $category): array
    {
        return ['id' => $category->getId(), 'title' => $category->getTitle(), 'email' => $category->getEmail()];
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return $this->json($data, $status, ['Cache-Control' => 'private, no-store']);
    }
}
