<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\State\Gradebook;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Chamilo\CoreBundle\ApiResource\Gradebook\AdminGradebooks;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Service\Gradebook\AdminGradebookAccess;
use Chamilo\CoreBundle\Service\Gradebook\AdminGradebookRules;
use Chamilo\CoreBundle\Service\Gradebook\GradebookRootCategoryFactory;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** @implements ProcessorInterface<AdminGradebooks, AdminGradebooks> */
final readonly class AdminGradebooksProcessor implements ProcessorInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private AdminGradebookAccess $access,
        private GradebookRootCategoryFactory $factory,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): AdminGradebooks
    {
        $user = $this->access->admin();
        $form = AdminGradebookRules::validate($data->form);
        $category = $this->em->wrapInTransaction(function () use ($form, $user): GradebookCategory {
            if (null === $form['id']) {
                $course = $this->access->courses()->andWhere('c.id = :id')->setParameter('id', $form['courseId'])
                    ->getQuery()->setLockMode(LockMode::PESSIMISTIC_WRITE)->getOneOrNullResult()
                ;
                if (!$course) {
                    throw new NotFoundHttpException();
                }
                if ($this->em->getRepository(GradebookCategory::class)->count(['course' => $course, 'session' => null, 'parent' => null])) {
                    throw new ConflictHttpException('Category exists');
                }
                $category = $this->factory->create($course, null, $user)
                    ->setVisible(true)->setIsRequirement(false)->setCertifMinScore(null)
                ;
                $this->em->persist($category);
            } else {
                $category = $this->access->category($form['id'], true);
                if ($category->getCourse()->getId() !== $form['courseId']) {
                    throw new NotFoundHttpException();
                }
                // Do not silently drop existing dependencies belonging to another portal.
                $this->access->courseOptions(AdminGradebookRules::dependencies($category->getDepends()));
            }
            $this->access->courseOptions($form['depends']);

            return $category->setTitle($form['title'])->setWeight($form['weight'])
                ->setDepends($form['depends'] ? serialize($form['depends']) : null)
                ->setMinimumToValidate($form['minimum'])
                ->setGradeBooksToValidateInDependence($form['required'])
            ;
        });

        $data->result = ['categoryId' => $category->getId()];

        return $data;
    }
}
