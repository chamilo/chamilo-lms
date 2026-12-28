<?php
/* For licensing terms, see /license.txt */

$strings['plugin_title'] = 'User Remote Services';
$strings['plugin_comment'] = 'Appends site-specific iframe-targeted user-identifying links to the menu bar.';

$strings['salt'] = 'Salt';
$strings['salt_help'] =
'Secret character string, used to generate the <em>hash</em> URL parameter. The longest, the best.
<br/>Remote user services can check the generated URL authenticity with the following PHP expression :
<br/><code class="php">hash_equals(hash_hmac(\'sha256\', $uid.\'|\'.$username.\'|\'.$serviceId.\'|\'.$expires, $salt), $hash) && time() <= $expires</code>
<br/>Where
<br/><code>$salt</code> is this input value,
<br/><code>$uid</code> and <code>$username</code> contain the <em>uid</em> and <em>username</em> URL parameter values,
<br/><code>$serviceId</code> is this remote service\'s own numeric id, and
<br/><code>$expires</code> and <code>$hash</code> contain the <em>expires</em> and <em>hash</em> URL parameter values.
<br/>The hash is only valid until the <em>expires</em> timestamp and only for this one service: it cannot be replayed against another configured remote service, or reused once it has expired.';
$strings['hide_link_from_navigation_menu'] = 'hide links from the menu';

// Please keep alphabetically sorted
$strings['CreateService'] = 'Add service to menu bar';
$strings['DeleteServices'] = 'Remove services from menu bar';
$strings['ServicesToDelete'] = 'Services to remove from menu bar';
$strings['ServiceTitle'] = 'Service title';
$strings['ServiceURL'] = 'Service web site location (URL)';
$strings['RedirectAccessURL'] = "URL to use in Chamilo to redirect user to the service (URL)";
