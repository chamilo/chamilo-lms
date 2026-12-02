<?php

declare(strict_types=1);

/* For license terms, see /license.txt */

use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Framework\Container;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;

require_once __DIR__.'/admin_token.lib.php';

/**
 * Resolve a bounded selection against the server-side report, never against submitted buyer IDs.
 * Reject the entire selection if any sale is missing or not eligible.
 *
 * @return list<int>|null
 */
function buycoursesResolveMessageRecipients(array $sales, string $selection, bool $service, callable $isEligible): ?array
{
    if (strlen($selection) > 1099 || !preg_match('/\A[1-9][0-9]{0,9}(?:,[1-9][0-9]{0,9}){0,99}\z/', $selection)) {
        return null;
    }

    $selected = array_values(array_unique(array_map('intval', explode(',', $selection))));
    $byId = [];
    foreach ($sales as $sale) {
        if (!empty($sale['id'])) {
            $byId[(int) $sale['id']] = $sale;
        }
    }

    $recipients = [];
    foreach ($selected as $saleId) {
        $sale = $byId[$saleId] ?? null;
        if (null === $sale) {
            return null;
        }

        $buyerId = (int) ($service ? ($sale['buyer_id'] ?? 0) : ($sale['user_id'] ?? 0));
        if ($buyerId <= 0 || !$isEligible($sale, $buyerId)) {
            return null;
        }

        $recipients[$buyerId] = $buyerId;
    }

    return array_values($recipients);
}

/**
 * A report may include global sales. The compose action is restricted to active buyers on the
 * current portal, and to current-portal courses/sessions when the sale explicitly identifies one.
 * Sales do not store their original access URL; global services cannot be attributed to a portal.
 */
function buycoursesCanMessageBuyer(Connection $connection, array $sale, int $buyerId, bool $service, ?int $urlId): bool
{
    if (false === $connection->fetchOne(
        'SELECT 1 FROM user WHERE id = ? AND active = 1 AND status <> ?',
        [$buyerId, User::ANONYMOUS]
    )) {
        return false;
    }

    if (null === $urlId) {
        return true;
    }

    if (false === $connection->fetchOne(
        'SELECT 1 FROM access_url_rel_user WHERE user_id = ? AND access_url_id = ?',
        [$buyerId, $urlId]
    )) {
        return false;
    }

    $type = (int) ($service ? ($sale['node_type'] ?? -1) : ($sale['product_type'] ?? -1));
    $targetId = (int) ($service ? ($sale['node_id'] ?? 0) : ($sale['product_id'] ?? 0));

    if ($service) {
        if (BuyCoursesPlugin::SERVICE_TYPE_COURSE === $type) {
            return false !== $connection->fetchOne(
                'SELECT 1 FROM access_url_rel_course WHERE c_id = ? AND access_url_id = ?',
                [$targetId, $urlId]
            );
        }

        if (BuyCoursesPlugin::SERVICE_TYPE_SESSION === $type) {
            return false !== $connection->fetchOne(
                'SELECT 1 FROM access_url_rel_session WHERE session_id = ? AND access_url_id = ?',
                [$targetId, $urlId]
            );
        }

        // User and global service sales have no dedicated access URL relationship.
        return in_array($type, [
            BuyCoursesPlugin::SERVICE_TYPE_NONE,
            BuyCoursesPlugin::SERVICE_TYPE_USER,
            BuyCoursesPlugin::SERVICE_TYPE_SUBSCRIPTION_PACKAGE,
        ], true);
    }

    if (BuyCoursesPlugin::PRODUCT_TYPE_COURSE === $type) {
        return false !== $connection->fetchOne(
            'SELECT 1 FROM access_url_rel_course WHERE c_id = ? AND access_url_id = ?',
            [$targetId, $urlId]
        );
    }

    if (BuyCoursesPlugin::PRODUCT_TYPE_SESSION === $type) {
        return false !== $connection->fetchOne(
            'SELECT 1 FROM access_url_rel_session WHERE session_id = ? AND access_url_id = ?',
            [$targetId, $urlId]
        );
    }

    return false;
}

function buycoursesIsSalesMessageRequest(Request $request): bool
{
    return $request->isMethod('POST') && $request->request->has('buycourses_message_sale_ids');
}

/**
 * Open the existing compose page. This action never sends a message or changes a purchase.
 */
function buycoursesHandleSalesMessageSelection(Request $request, array $sales, bool $service = false): void
{
    if (!buycoursesIsSalesMessageRequest($request)) {
        return;
    }

    buycoursesRequireAdminToken(api_get_self());
    $selection = $request->request->all()['buycourses_message_sale_ids'] ?? null;
    $connection = Container::getEntityManager()->getConnection();
    $urlId = api_get_multiple_access_url() ? api_get_current_access_url_id() : null;
    $recipients = is_string($selection) ? buycoursesResolveMessageRecipients(
        $sales,
        $selection,
        $service,
        static fn (array $sale, int $buyerId): bool => buycoursesCanMessageBuyer($connection, $sale, $buyerId, $service, $urlId)
    ) : null;

    if (empty($recipients)) {
        Display::addFlash(Display::return_message(get_plugin_lang('MessageSelectionInvalid', 'BuyCoursesPlugin'), 'warning'));
        header('Location: '.api_get_self(), true, 303);

        exit;
    }

    $url = api_get_path(WEB_PATH).'resources/messages/new?'.http_build_query([
        'send_to_users' => implode(',', $recipients),
    ]);
    header('Location: '.$url, true, 303);

    exit;
}
