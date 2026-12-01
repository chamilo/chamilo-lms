<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * A missing association means a shared template. An association whose portal has been
 * deleted is deliberately not shared, so deleting a portal cannot disclose its templates.
 */
#[ORM\Entity]
#[ORM\Table(name: 'system_template_portal')]
#[ORM\Index(name: 'IDX_SYSTEM_TEMPLATE_PORTAL_URL', columns: ['access_url_id'])]
#[ORM\UniqueConstraint(name: 'UNIQ_SYSTEM_TEMPLATE_PORTAL_TEMPLATE', columns: ['template_id'])]
class SystemTemplatePortal
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: SystemTemplate::class)]
    #[ORM\JoinColumn(name: 'template_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private SystemTemplate $template;

    #[ORM\ManyToOne(targetEntity: AccessUrl::class)]
    #[ORM\JoinColumn(name: 'access_url_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?AccessUrl $url;

    public function __construct(SystemTemplate $template, AccessUrl $url)
    {
        $this->template = $template;
        $this->url = $url;
    }
}
