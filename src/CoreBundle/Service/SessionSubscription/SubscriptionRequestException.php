<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\SessionSubscription;

use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * A request or decision that the rules refuse. Each violation is a translation key with its
 * sprintf() parameters.
 */
#[Exclude]
final class SubscriptionRequestException extends RuntimeException
{
    /**
     * @param list<array{string, list<int|float|string>}> $violations
     */
    public function __construct(
        private readonly array $violations
    ) {
        parent::__construct(implode(' ', array_map(
            static fn (array $violation): string => vsprintf($violation[0], $violation[1]),
            $violations,
        )));
    }

    public static function because(string $message): self
    {
        return new self([[$message, []]]);
    }

    /**
     * @return list<array{string, list<int|float|string>}>
     */
    public function getViolations(): array
    {
        return $this->violations;
    }
}
