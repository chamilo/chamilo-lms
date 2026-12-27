<?php

declare(strict_types=1);

namespace Chamilo\CoreBundle\Controller;

use BuyCoursesPlugin;
use Chamilo\CoreBundle\Helpers\AccessUrlHelper;
use Chamilo\CoreBundle\Helpers\DateTimeHelper;
use Chamilo\CoreBundle\Helpers\UserHelper;
use IntlDateFormatter;
use Psr\Log\LoggerInterface;
use Security;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Throwable;

class MyServicesController extends AbstractController
{
    public function __construct(
        private readonly UserHelper $userHelper,
        private readonly LoggerInterface $logger,
        private readonly AccessUrlHelper $accessUrlHelper,
    ) {}

    #[Route('/my-services-data', name: 'chamilo_core_my_services_data', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function data(): JsonResponse
    {
        if (!BuyCoursesPlugin::create()->isEnabled()) {
            return new JsonResponse(['error' => 'Not found'], Response::HTTP_NOT_FOUND);
        }

        $user = $this->userHelper->getCurrent();

        if (null === $user) {
            return new JsonResponse(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $plugin = BuyCoursesPlugin::create();
            $userId = $user->getId();
            $csrfToken = (string) Security::get_existing_token();

            if ('' === $csrfToken) {
                $csrfToken = (string) Security::get_token();
            }

            // Legacy recurring subscriptions may have renewals in Stripe that predate
            // the local payment audit. Reconcile them before building My Services so
            // active periods and payment history reflect the gateway truth.
            $plugin->reconcileStripeRecurringServiceSalesForUser($userId);

            return new JsonResponse([
                'activeServices' => $this->normalizeActiveServices(
                    $plugin,
                    $plugin->getActiveServicesForUser($userId),
                    $csrfToken
                ),
                'purchaseHistory' => $this->normalizePurchaseHistory($plugin->getPurchaseHistoryForUser($userId)),
                'paymentHistory' => $this->normalizePaymentHistory($plugin->getPaymentHistoryForUser($userId)),
            ]);
        } catch (Throwable $exception) {
            $this->logger->error('Unable to load my services data.', [
                'user_id' => $user->getId(),
                'exception_message' => $exception->getMessage(),
                'exception_class' => $exception::class,
            ]);

            return new JsonResponse([
                'activeServices' => [],
                'purchaseHistory' => [],
                'paymentHistory' => [],
                'error' => 'Unable to load your services right now.',
            ]);
        }
    }

    private function normalizeActiveServices(BuyCoursesPlugin $plugin, array $rows, string $csrfToken): array
    {
        return array_map(function (array $row) use ($plugin, $csrfToken): array {
            $serviceSaleId = (int) ($row['id'] ?? 0);
            $serviceId = (int) ($row['service']['id'] ?? $row['service_id'] ?? 0);
            $paymentType = (int) ($row['payment_type'] ?? 0);
            $recurringPayment = (int) ($row['recurring_payment'] ?? BuyCoursesPlugin::SERVICE_RECURRING_PAYMENT_DISABLED);
            $isRenewable = 1 === (int) ($row['service']['renewable'] ?? $row['renewable'] ?? 0);
            $recurringGateway = strtolower(trim((string) ($row['recurring_gateway'] ?? '')));
            $recurringProfileId = trim((string) ($row['recurring_profile_id'] ?? ''));
            $gatewaySubscriptionId = trim((string) ($row['gateway_subscription_id'] ?? ''));

            if ('' === $recurringGateway) {
                $recurringGateway = match ($paymentType) {
                    BuyCoursesPlugin::PAYMENT_TYPE_STRIPE => 'stripe',
                    BuyCoursesPlugin::PAYMENT_TYPE_PAYPAL => 'paypal',
                    default => '',
                };
            }

            $isPayPalPayment = BuyCoursesPlugin::PAYMENT_TYPE_PAYPAL === $paymentType;
            $hasRecurringReference = '' !== $gatewaySubscriptionId || '' !== $recurringProfileId;
            $isSupportedCancellationGateway = \in_array($recurringGateway, ['stripe', 'paypal'], true);
            $isCancellationAlreadyScheduled = BuyCoursesPlugin::SERVICE_RECURRING_PAYMENT_CANCELLED === $recurringPayment
                || '' !== trim((string) ($row['cancelled_at'] ?? ''));
            $saleEndTimestamp = !empty($row['date_end']) ? strtotime((string) $row['date_end']) : 0;
            $isCurrentPeriodActive = $saleEndTimestamp > time();

            $canEnableRecurringPayment = $isRenewable
                && $isPayPalPayment
                && BuyCoursesPlugin::SERVICE_RECURRING_PAYMENT_ENABLED !== $recurringPayment;

            $canCancelRecurringPayment = $isRenewable
                && !$isCancellationAlreadyScheduled
                && \in_array(
                    $recurringPayment,
                    [
                        BuyCoursesPlugin::SERVICE_RECURRING_PAYMENT_ENABLED,
                        BuyCoursesPlugin::SERVICE_RECURRING_PAYMENT_SUSPENDED,
                    ],
                    true
                )
                && $hasRecurringReference
                && $isSupportedCancellationGateway;

            $canRestoreRecurringPayment = $isRenewable
                && $isCurrentPeriodActive
                && $isCancellationAlreadyScheduled
                && 'stripe' === $recurringGateway
                && $hasRecurringReference;

            $plannedRenewalDate = trim((string) ($row['next_charge_date'] ?? ''));
            if ('' === $plannedRenewalDate) {
                $plannedRenewalDate = trim((string) ($row['date_end'] ?? ''));
            }

            $formattedRenewalDate = '' !== $plannedRenewalDate
                ? DateTimeHelper::formatLocal($plannedRenewalDate, IntlDateFormatter::FULL, IntlDateFormatter::SHORT)
                : '—';

            return [
                'id' => $serviceSaleId,
                'serviceId' => $serviceId,
                'name' => (string) ($row['service']['name'] ?? ''),
                'description' => (string) ($row['service']['description'] ?? ''),
                'dateStart' => (string) ($row['date_start'] ?? ''),
                'dateEnd' => (string) ($row['date_end'] ?? ''),
                'reference' => (string) ($row['reference'] ?? ''),
                'paymentType' => $paymentType,
                'isRenewable' => $isRenewable,
                'recurringPayment' => $recurringPayment,
                'recurringGateway' => $recurringGateway,
                'recurringProfileId' => $recurringProfileId,
                'gatewaySubscriptionId' => $gatewaySubscriptionId,
                'nextChargeDate' => (string) ($row['next_charge_date'] ?? ''),
                'plannedRenewalDate' => $plannedRenewalDate,
                'cancelledAt' => (string) ($row['cancelled_at'] ?? ''),
                'canEnableRecurringPayment' => $canEnableRecurringPayment,
                'canCancelRecurringPayment' => $canCancelRecurringPayment,
                'infoUrl' => $this->accessUrlHelper->getRequestBaseUrl().'plugin/BuyCourses/src/service_information.php?service_id='.$serviceId.'&sale_id='.$serviceSaleId,
                'recurringPaymentUrl' => $canEnableRecurringPayment
                    ? $this->accessUrlHelper->getRequestBaseUrl().'plugin/BuyCourses/src/recurring_payment_process.php?action=enable_recurring_payment&order='.$serviceSaleId
                    : null,
                'cancelRecurringPaymentUrl' => $canCancelRecurringPayment
                    ? $this->accessUrlHelper->getRequestBaseUrl().'plugin/BuyCourses/src/recurring_payment_process.php'
                    : null,
                'cancelRecurringPaymentToken' => $canCancelRecurringPayment ? $csrfToken : null,
                'restoreRecurringPaymentUrl' => $canRestoreRecurringPayment
                    ? $this->accessUrlHelper->getRequestBaseUrl().'plugin/BuyCourses/src/recurring_payment_process.php'
                    : null,
                'restoreRecurringPaymentToken' => $canRestoreRecurringPayment ? $csrfToken : null,
                'canRestoreRecurringPayment' => $canRestoreRecurringPayment,
                'restoreRenewalButtonLabel' => $plugin->get_lang('RestoreRenewal'),
                'restoreRenewalMessage' => \sprintf(
                    $plugin->get_lang('RestoreRenewalConfirmation'),
                    $formattedRenewalDate
                ),
                'cancelRenewalButtonLabel' => $plugin->get_lang('CancelService'),
                'cancelRenewalDismissLabel' => $plugin->get_lang('IChangedMyMind'),
                'cancelRenewalTitle' => $plugin->get_lang('CancelRenewalTitle'),
                'cancelRenewalMessage' => \sprintf(
                    $plugin->get_lang('CancelRenewalConfirmation'),
                    $formattedRenewalDate,
                    12,
                    $formattedRenewalDate
                ),
                'renewalDateLabel' => $isCancellationAlreadyScheduled
                    ? $plugin->get_lang('ServiceAccessUntil')
                    : $plugin->get_lang('NextRenewal'),
                'benefitSummaries' => array_map(static function (array $summary): array {
                    return [
                        'title' => (string) ($summary['title'] ?? ''),
                        'description' => (string) ($summary['description'] ?? ''),
                        'grantedValue' => (int) ($summary['granted_value'] ?? 0),
                        'unit' => (string) ($summary['unit'] ?? ''),
                        'activeSummary' => $summary['active_summary'] ?? null,
                    ];
                }, $row['benefit_summaries'] ?? []),
            ];
        }, $rows);
    }

    private function normalizePurchaseHistory(array $rows): array
    {
        return array_map(static function (array $row): array {
            return [
                'date' => (string) ($row['date'] ?? ''),
                'type' => (string) ($row['type'] ?? ''),
                'productName' => (string) ($row['product_name'] ?? ''),
                'reference' => (string) ($row['reference'] ?? ''),
                'amount' => (string) ($row['amount'] ?? ''),
                'status' => (int) ($row['status'] ?? 0),
            ];
        }, $rows);
    }

    private function normalizePaymentHistory(array $rows): array
    {
        return array_map(static function (array $row): array {
            return [
                'date' => (string) ($row['date'] ?? ''),
                'type' => (string) ($row['type'] ?? ''),
                'productName' => (string) ($row['product_name'] ?? ''),
                'reference' => (string) ($row['reference'] ?? ''),
                'amount' => (string) ($row['amount'] ?? ''),
                'paymentMethod' => (string) ($row['payment_method'] ?? ''),
                'receiptUrl' => $row['receipt_url'] ?? null,
            ];
        }, $rows);
    }
}
