<?php
/* Copy this to config.php and fill in the three CHANGE_ME values.
   config.php is git-ignored so your secrets never get committed. */

define('APP_USER',      'CHANGE_ME_LOGIN');            // web login username (you pick)
define('APP_PASS',      'CHANGE_ME_PASSWORD');         // web login password (you pick)
define('TG_API_PASS',   'CHANGE_ME_TG_API_PASS');      // TG200 API password (web UI > Settings > API)
define('TG_IP',         '192.168.8.100');              // TG200 IP over the WireGuard tunnel
define('TG_API_USER',   'jay');                        // TG200 API username
define('TG_PORT',       '1');                          // default SIM port (Trunk1 = 1)
define('WEBHOOK_TOKEN', 'bJSMuLedNgph0sX70Il9VJn');    // secret in the inbound-SMS webhook URL
define('DB_PATH', __DIR__ . '/sms.db');

/* -------------------------------------------------------------------------
   YOUR LINES (DIDs). Optional — if you leave DIDS_JSON out entirely, the
   portal shows one line using TG_PORT above. Declare it only to name the
   line, or when you have more than one SIM on the gateway.
   Each entry: label (shown in the Line menu), number (the DID's own number,
   display only), port (the TG200 SIM/trunk port that line rides on).
   ------------------------------------------------------------------------- */
define('DIDS_JSON', json_encode([
    ['label' => 'Oman',   'number' => '',  'port' => '1'],
    // ['label' => 'US DID', 'number' => '', 'port' => '2'],   // add a 2nd SIM here
]));
