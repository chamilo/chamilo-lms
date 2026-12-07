<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Event;

use Chamilo\CoreBundle\Entity\User;
use InvalidArgumentException;

use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

/**
 * Collects the entries that plugins add to the left sidebar menu for the current user.
 *
 * A plugin listens to Events::SIDEBAR_MENU_BUILD from a class named *EventSubscriber.php in its
 * own directory (PluginEventSubscriberPass registers it), checks that it is enabled on the current
 * URL and that the user may see the entry, then calls addItem(). The subscriber runs whether the
 * plugin is enabled or not: the check is its job.
 *
 * An item is validated when it is added, and an invalid one throws: the menu is built from what the
 * plugins send, so a javascript: URL or an unknown key must not reach the page.
 *
 * @psalm-type SidebarMenuItem = array{label: string, url: string, icon: string, items: list<array{label: string, url: string, icon: string}>}
 */
final class SidebarMenuBuildEvent extends AbstractEvent
{
    private const array ALLOWED_KEYS = ['label', 'url', 'icon', 'items'];

    /**
     * @var list<SidebarMenuItem>
     */
    private array $items = [];

    /**
     * Built with ['user' => $user], like the other events.
     */
    public function getUser(): User
    {
        return $this->data['user'];
    }

    /**
     * @param array $item `label` (text, required), `url` (a path starting with "/" or an http(s) URL),
     *                    `icon` (an MDI class such as "mdi-web", optional) and `items` (sub-entries with
     *                    the same keys but no `items`, optional). An entry needs a `url` or sub-entries.
     *
     * @throws InvalidArgumentException when the item does not follow that shape
     */
    public function addItem(array $item): void
    {
        $this->items[] = self::normalizeItem($item, true);
    }

    /**
     * @return list<SidebarMenuItem>
     */
    public function getItems(): array
    {
        return $this->items;
    }

    private static function normalizeItem(array $item, bool $canHaveChildren): array
    {
        $unknownKeys = array_diff(array_keys($item), self::ALLOWED_KEYS);

        if ([] !== $unknownKeys) {
            throw new InvalidArgumentException('Unknown sidebar menu item key(s): '.implode(', ', $unknownKeys));
        }

        $label = trim((string) ($item['label'] ?? ''));

        if ('' === $label) {
            throw new InvalidArgumentException('A sidebar menu item needs a label');
        }

        $url = trim((string) ($item['url'] ?? ''));

        if ('' !== $url && !self::isSafeUrl($url)) {
            throw new InvalidArgumentException('The sidebar menu item "'.$label.'" has an URL that is neither a path nor an http(s) URL');
        }

        $icon = trim((string) ($item['icon'] ?? ''));

        if ('' !== $icon && 1 !== preg_match('/^mdi-[a-z0-9-]+$/', $icon)) {
            throw new InvalidArgumentException('The sidebar menu item "'.$label.'" has an icon that is not an MDI class such as "mdi-web"');
        }

        $children = [];

        if (isset($item['items'])) {
            if (!$canHaveChildren) {
                throw new InvalidArgumentException('The sidebar menu item "'.$label.'" is a sub-entry and cannot have sub-entries itself');
            }

            if (!\is_array($item['items'])) {
                throw new InvalidArgumentException('The sub-entries of the sidebar menu item "'.$label.'" must be an array');
            }

            foreach ($item['items'] as $child) {
                if (!\is_array($child)) {
                    throw new InvalidArgumentException('Each sub-entry of the sidebar menu item "'.$label.'" must be an array');
                }

                $children[] = self::normalizeItem($child, false);
            }
        }

        if ('' === $url && [] === $children) {
            throw new InvalidArgumentException('The sidebar menu item "'.$label.'" needs an URL or sub-entries');
        }

        $normalized = ['label' => $label, 'url' => $url, 'icon' => $icon];

        if ($canHaveChildren) {
            $normalized['items'] = $children;
        }

        return $normalized;
    }

    /**
     * A path on this site, or an http(s) URL. Rejects every other scheme (javascript:, data:), the
     * protocol-relative "//host" and any backslash or whitespace, which browsers may turn into one.
     */
    private static function isSafeUrl(string $url): bool
    {
        if (1 === preg_match('/[\x00-\x20\x7F\\\]/', $url)) {
            return false;
        }

        if (str_starts_with($url, '/')) {
            return !str_starts_with($url, '//');
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return \in_array($scheme, ['http', 'https'], true) && '' !== (string) parse_url($url, PHP_URL_HOST);
    }
}
