<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\Service\SessionSubscription;

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\Session;
use Chamilo\CoreBundle\Service\Admin\SessionCreationInput;
use Chamilo\CoreBundle\Service\UserExtraFieldFormService;
use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use SessionManager;

/**
 * The fields of subscription requests on the administrative session forms. Nothing is
 * offered nor changed while the feature is disabled on the platform.
 */
final class SessionSubscriptionForm
{
    private const int MAX_NUMBER = 1000000;
    private const int MAX_TERMS_LENGTH = 100000;

    public function __construct(
        private readonly SubscriptionRequestSettings $settings,
        private readonly EntityManagerInterface $em,
    ) {}

    /**
     * @return array{requireInduction: bool}|null
     */
    public function configuration(): ?array
    {
        return $this->settings->isEnabled() ? ['requireInduction' => $this->settings->requiresInduction()] : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function fields(?Session $session): array
    {
        if (!$this->settings->isEnabled()) {
            return [];
        }
        $induction = $session?->getInductionSession();
        $cost = $session?->getCost();

        return [
            'subscription_request_mode' => $session?->getSubscriptionRequestMode() ?? Session::SUBSCRIPTION_REQUEST_OFF,
            'seats' => (string) ($session?->getSeats() ?? ''),
            'teaching_hours' => (string) ($session?->getTeachingHours() ?? ''),
            'cost' => null === $cost ? '' : (string) $cost,
            'subscription_terms' => $session?->getSubscriptionTerms() ?? '',
            'induction_session' => null === $induction ? '' : [
                'id' => $induction->getId(),
                'label' => UserExtraFieldFormService::sanitizePlainText($induction->getTitle()),
            ],
        ];
    }

    /**
     * The values to apply. A key absent from the payload leaves the session's value untouched.
     *
     * @param array<string, mixed> $payload
     * @param Session|null         $current the session being edited
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    public function parse(array $payload, AccessUrl $url, ?Session $current = null): array
    {
        if (!$this->settings->isEnabled()) {
            return [];
        }
        $input = [];
        if (\array_key_exists('subscription_request_mode', $payload)) {
            $input['mode'] = SessionCreationInput::integer(
                $payload['subscription_request_mode'],
                Session::SUBSCRIPTION_REQUEST_OFF,
                Session::SUBSCRIPTION_REQUEST_BOSS_AND_ADMIN,
            );
        }
        foreach (['seats' => 'seats', 'teaching_hours' => 'hours'] as $key => $name) {
            if (\array_key_exists($key, $payload)) {
                $input[$name] = '' === $payload[$key] ? null : SessionCreationInput::integer($payload[$key], 0, self::MAX_NUMBER);
            }
        }
        if (\array_key_exists('cost', $payload)) {
            $cost = $payload['cost'];
            if (!\is_string($cost) || ('' !== $cost && !preg_match('/^\d{1,8}(\.\d{1,2})?$/D', $cost))) {
                throw new InvalidArgumentException('Invalid format');
            }
            $input['cost'] = '' === $cost ? null : (float) $cost;
        }
        if (\array_key_exists('subscription_terms', $payload)) {
            $terms = $payload['subscription_terms'];
            if (!\is_string($terms) || mb_strlen($terms) > self::MAX_TERMS_LENGTH) {
                throw new InvalidArgumentException('Invalid format');
            }
            $input['terms'] = '' === trim($terms) ? null : trim($terms);
        }
        if ($this->settings->requiresInduction() && \array_key_exists('induction_session_id', $payload)) {
            $input['induction'] = '' === $payload['induction_session_id']
                ? null
                : $this->inductionSession(
                    SessionCreationInput::integer($payload['induction_session_id'], 1, 2147483647),
                    $url,
                    $current,
                );
        }

        return $input;
    }

    /**
     * @param array<string, mixed> $input the result of parse()
     */
    public function apply(Session $session, array $input): void
    {
        $setters = [
            'mode' => 'setSubscriptionRequestMode',
            'seats' => 'setSeats',
            'hours' => 'setTeachingHours',
            'cost' => 'setCost',
            'terms' => 'setSubscriptionTerms',
            'induction' => 'setInductionSession',
        ];
        foreach (array_intersect_key($setters, $input) as $key => $setter) {
            $session->{$setter}($input[$key]);
        }
    }

    /**
     * A session offered as induction is still open or yet to open. The one already chosen stays valid.
     */
    private function inductionSession(int $id, AccessUrl $url, ?Session $current): Session
    {
        $induction = $this->em->find(Session::class, $id);
        if (null !== $induction && $induction === $current?->getInductionSession()) {
            return $induction;
        }
        $onUrl = null !== $induction && $induction->getUrls()->exists(
            static fn (int $key, AccessUrlRelSession $relation): bool => $relation->getUrl()?->getId() === $url->getId(),
        );
        if (!$onUrl
            || $induction === $current
            || !SessionManager::canManageSessionId($id)
            || (null !== $induction->getAccessEndDate() && $induction->getAccessEndDate() <= new DateTime())
        ) {
            throw new InvalidArgumentException('Invalid selection.');
        }

        return $induction;
    }
}
