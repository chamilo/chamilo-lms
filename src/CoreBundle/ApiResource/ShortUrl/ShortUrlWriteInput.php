<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\ApiResource\ShortUrl;

use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

final class ShortUrlWriteInput
{
    #[Groups(['short_url:write'])]
    #[Assert\NotBlank]
    #[Assert\Length(max: 8192)]
    public string $url = '';

    #[Groups(['short_url:write'])]
    #[Assert\Range(min: 1, max: 31536000)]
    public ?int $expiresInSeconds = null;
}
