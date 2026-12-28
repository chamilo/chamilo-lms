User Remote Service Plugin
==========================

This plugin exposes signed user-specific links to external services.

Flow
----

1. Enable the plugin from the plugin list.
2. Configure the plugin settings:
   - Salt: required to generate signed hashes.
   - Hide links from navigation menu: optional.
3. Open the plugin administration page and create remote services with HTTP/HTTPS URLs.
4. Authenticated users can open the service through:
   - iframe.php?serviceId=ID
   - redirect.php?serviceId=ID

Generated parameters
--------------------

Iframe URLs receive:

- username
- uid
- expires
- hash

Redirect URLs receive:

- uid
- username
- expires
- hash

The remote service can verify the hash with:

```php
hash_equals(hash_hmac('sha256', $uid.'|'.$username.'|'.$serviceId.'|'.$expires, $salt), $hash) && time() <= $expires
```

where `$serviceId` is the remote service's own numeric id. The hash is bound to this one service
(it cannot be replayed against a different configured service that shares the same salt) and
expires after a short TTL (it cannot be replayed indefinitely after being captured once).

Security notes
--------------

- Only authenticated Chamilo users can open service links.
- Service URLs must use HTTP or HTTPS.
- Empty or invalid service IDs are rejected.
- The plugin does not create or update Chamilo users.
- The plugin only signs the current authenticated user and redirects/embeds the configured service.
- Only a platform administrator (never a session administrator) may manage remote services, since
  a service is visible platform-wide, to every matching user including other platform admins.
