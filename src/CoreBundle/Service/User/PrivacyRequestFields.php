<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\User;

use Chamilo\CoreBundle\Entity\ExtraField;
use Chamilo\CoreBundle\Repository\ExtraFieldRepository;

/**
 * The extra fields where the users leave their requests about their personal data. They are created the first time.
 */
final class PrivacyRequestFields
{
    public const string DELETE_ACCOUNT = 'request_for_delete_account';
    public const string DELETE_LEGAL = 'request_for_legal_agreement_consent_removal';
    public const string JUSTIFICATION_SUFFIX = '_justification';

    private const array LABELS = [
        self::DELETE_LEGAL.self::JUSTIFICATION_SUFFIX => 'Request for legal agreement consent removal justification',
        self::DELETE_ACCOUNT.self::JUSTIFICATION_SUFFIX => 'Request for delete account justification',
        self::DELETE_LEGAL => 'Request for legal agreement consent removal',
        self::DELETE_ACCOUNT => 'Request for delete user account',
    ];

    public function __construct(
        private readonly ExtraFieldRepository $extraFieldRepository,
    ) {}

    /**
     * @return array<string, int> ids by variable
     */
    public function getIds(): array
    {
        $ids = [];
        foreach (self::LABELS as $variable => $label) {
            $field = $this->extraFieldRepository->findByVariable(ExtraField::USER_FIELD_TYPE, $variable)
                ?? $this->extraFieldRepository->createTextField(ExtraField::USER_FIELD_TYPE, $variable, $label);
            $ids[$variable] = (int) $field->getId();
        }

        return $ids;
    }
}
