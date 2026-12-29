<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Controller\Api;

use Chamilo\CoreBundle\Helpers\CidReqHelper;
use Chamilo\CourseBundle\Entity\CGlossaryCategory;
use Chamilo\CourseBundle\Repository\CGlossaryCategoryRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class CreateCGlossaryCategoryAction
{
    public function __invoke(
        Request $request,
        CGlossaryCategoryRepository $repository,
        EntityManagerInterface $entityManager,
        CidReqHelper $cidReqHelper,
    ): CGlossaryCategory {
        $data = json_decode((string) $request->getContent(), true) ?: [];
        $title = trim(strip_tags((string) ($data['title'] ?? '')));

        if ('' === $title) {
            throw new BadRequestHttpException('Category title is required.');
        }

        // The course and session come from the context that authorized the request (the
        // ROLE_CURRENT_COURSE_TEACHER/SESSION_TEACHER check), never from the query or the body:
        // either one lets the caller name a course they do not teach.
        $course = $cidReqHelper->requireDoctrineCourseEntity();
        $session = $cidReqHelper->getDoctrineSessionEntity();

        $existing = $repository->getResourcesByCourse($course, $session)
            ->andWhere('resource.title = :title')
            ->setParameter('title', $title)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;
        if ($existing instanceof CGlossaryCategory) {
            throw new BadRequestHttpException('The glossary category already exists.');
        }

        $category = (new CGlossaryCategory())
            ->setTitle($title)
            ->setParent($course)
            ->addCourseLink($course, $session)
        ;

        $entityManager->persist($category);
        $entityManager->flush();

        return $category;
    }
}
