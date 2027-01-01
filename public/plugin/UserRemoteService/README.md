User Remote Service Plugin
==========================

Appends site-specific iframe-targeted user-identifying links to the menu bar.
You can also hide the link from the menu and use the redirect link to use it as a link in a course.

After activation, configure a __salt__ then select region __menu_administrator__.

In the __Administration__ menu, in block __Plugins__,
you will find a link __User Remote Services__ to manage the services in the main menu (title and URL) and also get the redirect URL to use in a course.

Generated parameters: `username`, `uid`, `expires` and `hash`. Give each service only its own "Verification key"
(shown in the administration page), never the salt. The service verifies with:

```php
hash_equals(hash_hmac('sha256', json_encode([(int) $uid, $username, $serviceId, (int) $expires], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $verificationKey), $hash) && time() <= $expires
```

where `$serviceId` is the remote service's own numeric id. Only a platform administrator may manage services.

## Upgrading from an older version

Older versions signed with the salt directly, so configured remote services know it. Rotate the Salt setting after
upgrading, then give each service its new "Verification key".
