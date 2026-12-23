<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Entity;

use Chamilo\CoreBundle\DataFixtures\SystemTemplateFixtures;
use Chamilo\CoreBundle\Repository\SystemTemplateRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * SystemTemplate.
 */
#[ORM\Table(name: 'system_template')]
#[ORM\Entity(repositoryClass: SystemTemplateRepository::class)]
class SystemTemplate
{
    public const DEFAULT_CERTIFICATE_TITLE = 'Chamilo certificate';

    /**
     * Previews of the templates installed with Chamilo, in public/img/template_thumb.
     *
     * @see SystemTemplateFixtures::getDefaultTemplates()
     */
    private const array DEFAULT_THUMBNAILS = [
        self::DEFAULT_CERTIFICATE_TITLE => 'chamilo_certificate.png',
        'Simple document' => 'simple_document.png',
        'Text with image' => 'text_with_image.png',
        'Two-column document' => 'two_column_document.png',
        'Key points' => 'key_points.png',
        'Media with text' => 'media_with_text.png',
        // Installed by 1.11: the upgrade keeps these templates, but not the name of their image
        'TemplateTitleCourseTitle' => 'coursetitle.gif',
        'TemplateTitleTeacher' => 'yourinstructor.gif',
        'TemplateTitleLeftList' => 'leftlist.gif',
        'TemplateTitleLeftRightList' => 'leftrightlist.gif',
        'TemplateTitleRightList' => 'rightlist.gif',
        'TemplateTitleDiagram' => 'diagram.gif',
        'TemplateTitleDesc' => 'description.gif',
        'TemplateTitleCycle' => 'cyclechart.gif',
        'TemplateTitleTimeline' => 'phasetimeline.gif',
        'TemplateTitleTable' => 'table.gif',
        'TemplateTitleAudio' => 'audiocomment.gif',
        'TemplateTitleVideo' => 'video.gif',
        'TemplateTitleFlash' => 'flash.gif',
    ];

    #[ORM\Column(name: 'id', type: 'integer')]
    #[ORM\Id]
    #[ORM\GeneratedValue]
    protected ?int $id = null;

    #[ORM\Column(name: 'title', type: 'text', nullable: false)]
    protected string $title;

    #[ORM\Column(name: 'comment', type: 'text', nullable: false)]
    protected string $comment;

    #[ORM\ManyToOne(targetEntity: Asset::class, cascade: ['persist'])]
    #[ORM\JoinColumn(name: 'image_id', referencedColumnName: 'id', onDelete: 'SET NULL')]
    protected ?Asset $image = null;

    #[ORM\Column(name: 'content', type: 'text', nullable: false)]
    protected string $content;

    #[ORM\Column(name: 'language', type: 'string', length: 40, nullable: true)]
    protected string $language;

    public function __construct()
    {
        $this->comment = '';
    }

    /**
     * Get title.
     *
     * @return string
     */
    public function getTitle()
    {
        return $this->title;
    }

    public function setTitle(string $title): self
    {
        $this->title = $title;

        return $this;
    }

    /**
     * Get comment.
     *
     * @return string
     */
    public function getComment()
    {
        return $this->comment;
    }

    public function setComment(string $comment): self
    {
        $this->comment = $comment;

        return $this;
    }

    public function getImage(): ?Asset
    {
        return $this->image;
    }

    public function setImage(?Asset $image): self
    {
        $this->image = $image;

        return $this;
    }

    public function hasImage(): bool
    {
        return null !== $this->image;
    }

    /**
     * The file shown when no image was uploaded, only for the templates installed with Chamilo.
     */
    public function getDefaultThumbnail(): ?string
    {
        return self::DEFAULT_THUMBNAILS[$this->title] ?? null;
    }

    /**
     * Get content.
     *
     * @return string
     */
    public function getContent()
    {
        return $this->content;
    }

    public function setContent(string $content): self
    {
        $this->content = $content;

        return $this;
    }

    /**
     * Get id.
     *
     * @return int
     */
    public function getId()
    {
        return $this->id;
    }

    public function getLanguage(): string
    {
        return $this->language;
    }

    public function setLanguage(string $language): self
    {
        $this->language = $language;

        return $this;
    }
}
