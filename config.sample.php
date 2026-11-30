<?php
/* Copy this to config.php and fill in the three CHANGE_ME values.
   config.php is git-ignored so your secrets never get committed. */
define('APP_USER',      'CHANGE_ME_LOGIN');            // web login username (you pick)
define('APP_PASS',      'CHANGE_ME_PASSWORD');         // web login password (you pick)
define('TG_API_PASS',   'CHANGE_ME_TG_API_PASS');      // TG200 API password (API Settings)
define('TG_IP',         '192.168.8.100');              // TG200 IP over the WireGuard tunnel
define('TG_API_USER',   'jay');                        // TG200 API username
define('TG_PORT',       '1');                          // SIM port (Trunk1 = 1)
define('WEBHOOK_TOKEN', 'bJSMuLedNgph0sX70Il9VJn');    // secret in the inbound-SMS webhook URL
define('DB_PATH', __DIR__ . '/sms.db');
