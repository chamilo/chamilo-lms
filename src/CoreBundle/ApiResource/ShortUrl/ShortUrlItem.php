<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\ApiResource\ShortUrl;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Post;
use Chamilo\CoreBundle\State\ShortUrlCreateProcessor;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource(
    shortName: 'ShortUrl',
    operations: [
        new Post(
            uriTemplate: '/short_urls',
            security: "is_granted('ROLE_ADMIN')",
            input: ShortUrlWriteInput::class,
            read: false,
            name: 'post_short_url',
            processor: ShortUrlCreateProcessor::class,
        ),
    ],
    normalizationContext: ['groups' => ['short_url:read']],
    denormalizationContext: [
        'groups' => ['short_url:write'],
        'allow_extra_attributes' => false,
    ],
)]
final class ShortUrlItem
{
    #[ApiProperty(identifier: true)]
    #[Groups(['short_url:read'])]
    public string $code = '';

    #[Groups(['short_url:read'])]
    public string $shortUrl = '';

    #[Groups(['short_url:read'])]
    public string $createdAt = '';

    #[Groups(['short_url:read'])]
    public ?string $expiresAt = null;
}
