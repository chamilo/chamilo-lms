<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CourseBundle\Entity;

use ApiPlatform\Doctrine\Orm\Filter\SearchFilter;
use ApiPlatform\Metadata\ApiFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use Chamilo\CoreBundle\State\CAssignmentRelDocumentProcessor;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource(
    operations: [
        new Get(security: "object.getPublication() != null and is_granted('VIEW', object.getPublication().resourceNode)"),
        new Delete(security: "(is_granted('ROLE_CURRENT_COURSE_TEACHER') or is_granted('ROLE_CURRENT_COURSE_SESSION_TEACHER')) and object.getPublication() != null and is_granted('EDIT', object.getPublication().resourceNode)"),
        new Post(
            security: "is_granted('ROLE_CURRENT_COURSE_TEACHER') or is_granted('ROLE_CURRENT_COURSE_SESSION_TEACHER')",
            securityPostDenormalize: "object.getPublication() != null and is_granted('EDIT', object.getPublication().resourceNode) and object.getDocument() != null and is_granted('VIEW', object.getDocument().resourceNode)",
            processor: CAssignmentRelDocumentProcessor::class,
        ),
        new GetCollection(security: "is_granted('ROLE_CURRENT_COURSE_STUDENT') or is_granted('ROLE_CURRENT_COURSE_SESSION_STUDENT')"),
    ],
    normalizationContext: ['groups' => ['assignment_rel_document:read']],
    denormalizationContext: ['groups' => ['assignment_rel_document:write']]
)]
#[ApiFilter(SearchFilter::class, properties: [
    'publication' => 'exact',
    'publication.iid' => 'exact',
    'document' => 'exact',
    'document.iid' => 'exact',
])]
#[ORM\Table(name: 'c_assignment_rel_document')]
#[ORM\Entity]
class CAssignmentRelDocument
{
    #[ORM\Column(name: 'iid', type: 'integer')]
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[Groups(['assignment_rel_document:read'])]
    protected ?int $iid = null;

    #[ORM\ManyToOne(targetEntity: CAssignment::class)]
    #[ORM\JoinColumn(name: 'work_id', referencedColumnName: 'iid', onDelete: 'CASCADE')]
    #[Groups(['assignment_rel_document:read', 'assignment_rel_document:write'])]
    protected CAssignment $publication;

    #[ORM\ManyToOne(targetEntity: CDocument::class)]
    #[ORM\JoinColumn(name: 'document_id', referencedColumnName: 'iid', onDelete: 'CASCADE')]
    #[Groups(['assignment_rel_document:read', 'assignment_rel_document:write'])]
    protected CDocument $document;

    public function getPublication(): CAssignment
    {
        return $this->publication;
    }

    public function setPublication(CAssignment $publication): self
    {
        $this->publication = $publication;

        return $this;
    }

    public function getDocument(): CDocument
    {
        return $this->document;
    }

    public function setDocument(CDocument $document): self
    {
        $this->document = $document;

        return $this;
    }

    public function getIid(): ?int
    {
        return $this->iid;
    }
}
