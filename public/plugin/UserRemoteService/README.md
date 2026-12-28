User Remote Service Plugin
==========================

This plugin exposes signed user-specific links to external services.

Flow
----

1. Enable the plugin from the plugin list.
2. Configure the plugin settings:
   - Salt: required to derive each service's own signed-hash verification key. Never given out
     directly - see "Generated parameters" below.
   - Hide links from navigation menu: optional.
3. Open the plugin administration page and create remote services with HTTP/HTTPS URLs. Each
   service's own "Verification key", derived from the salt and that service's id, is shown next
   to it - give that value to the service, never the Salt setting itself.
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
hash_equals(
    hash_hmac(
        'sha256',
        json_encode([(int) $uid, $username, $serviceId, (int) $expires], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        $verificationKey
    ),
    $hash
) && time() <= $expires
```

where `$serviceId` is the remote service's own numeric id, and `$verificationKey` is the value
shown for that service in the administration page - **never** the Salt setting itself: a service
is only ever given its own derived key, so a malicious or compromised service cannot forge or
verify a signature for a different configured service, even though every service's key is
derived from the same salt. The JSON encoding keeps every field's boundary unambiguous (a naive
delimiter-joined string would let a username containing the delimiter produce the same signed
string for two different field combinations). The hash also expires after a short TTL (it cannot
be replayed indefinitely after being captured once).

Security notes
--------------

- Only authenticated Chamilo users can open service links.
- Service URLs must use HTTP or HTTPS.
- Empty or invalid service IDs are rejected.
- The plugin does not create or update Chamilo users.
- The plugin only signs the current authenticated user and redirects/embeds the configured service.
- Only a platform administrator (never a session administrator) may manage remote services, since
  a service is visible platform-wide, to every matching user including other platform admins.

Upgrading from an older version
--------------------------------

Older versions signed with the salt directly (`password_verify($salt.$userId, $hash)`), so every
already-configured remote service already knows the salt value. **Rotate the Salt setting after
upgrading** - this invalidates whatever the old services learned, and you will then need to give
each one its newly derived "Verification key" (shown per service in the administration page)
again.
