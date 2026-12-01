<?php
/* =========================================================================
   TG200 SMS receive bridge
   The Yeastar TG gateway cannot push received SMS over HTTP, but it exposes
   an AMI-style SMS API on TCP 5038 that emits a "ReceivedSMS" event when a
   message arrives. This daemon keeps that socket open, logs in, reassembles
   multipart messages, and hands each completed SMS to the console webhook
   (which stores it as an inbound message).

   Run as a systemd service (smsbridge.service). Reads config.php.
   Debug:  php smsbridge.php --capture        # dump raw socket bytes, no webhook
   ========================================================================= */

@include __DIR__ . '/config.php';
defined('TG_IP')         || define('TG_IP', '192.168.8.100');
defined('WEBHOOK_TOKEN') || define('WEBHOOK_TOKEN', '');
// SMS-API (port 5038) credentials — set in the TG web UI under SMS > API Settings.
// Falls back to the HTTP-API creds if you didn't set separate ones.
$API_USER = defined('TG_SMSAPI_USER') ? TG_SMSAPI_USER : (defined('TG_API_USER') ? TG_API_USER : '');
$API_PASS = defined('TG_SMSAPI_PASS') ? TG_SMSAPI_PASS : (defined('TG_API_PASS') ? TG_API_PASS : '');
$API_PORT = defined('TG_API_PORT') ? (int) TG_API_PORT : 5038;
$WEBHOOK  = (defined('BRIDGE_WEBHOOK') ? BRIDGE_WEBHOOK : 'http://127.0.0.1:18080/')
          . '?webhook=' . rawurlencode(WEBHOOK_TOKEN);

$CAPTURE = in_array('--capture', $argv, true);

function logln($m) { fwrite(STDERR, date('c') . ' ' . $m . "\n"); }

/* deliver one completed inbound message to the console webhook */
function deliver($sender, $content, $port) {
    global $WEBHOOK;
    $url = $WEBHOOK
         . '&number=' . rawurlencode($sender)
         . '&content=' . rawurlencode($content)
         . '&port=' . rawurlencode($port);
    $ctx = stream_context_create(['http' => ['timeout' => 10, 'ignore_errors' => true]]);
    $r = @file_get_contents($url, false, $ctx);
    logln("delivered from=$sender port=$port len=" . strlen($content) . " webhook=" . trim((string) $r));
}

$parts = []; // id => ['total'=>n,'sender'=>..,'port'=>..,'seen'=>[idx=>content],'ts'=>t]

function handle_event(array $e) {
    global $parts;
    if (strtolower($e['event'] ?? '') !== 'receivedsms') return;
    $id      = $e['id']      ?? uniqid();
    $sender  = $e['sender']  ?? '';
    $port    = $e['gsmport'] ?? ($e['port'] ?? '');
    $content = urldecode($e['content'] ?? '');
    $index   = (int) ($e['index'] ?? 1);
    $total   = (int) ($e['total'] ?? 1);

    if ($total <= 1) { deliver($sender, $content, $port); return; }

    if (!isset($parts[$id])) $parts[$id] = ['total' => $total, 'sender' => $sender, 'port' => $port, 'seen' => [], 'ts' => time()];
    $parts[$id]['seen'][$index] = $content;
    if (count($parts[$id]['seen']) >= $parts[$id]['total']) {
        ksort($parts[$id]['seen']);
        deliver($parts[$id]['sender'], implode('', $parts[$id]['seen']), $parts[$id]['port']);
        unset($parts[$id]);
    }
    // expire stale partials
    foreach ($parts as $k => $p) if (time() - $p['ts'] > 120) unset($parts[$k]);
}

/* parse one AMI-style block (key: value lines) into a lowercased-key array */
function parse_block($text) {
    $e = [];
    foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
        if (strpos($line, ':') === false) continue;     // skip "--END..." and junk
        [$k, $v] = explode(':', $line, 2);
        $e[strtolower(trim($k))] = trim($v);
    }
    return $e;
}

while (true) {
    $fp = @fsockopen(TG_IP, $API_PORT, $errno, $errstr, 10);
    if (!$fp) { logln("connect $errstr; retry 5s"); sleep(5); continue; }
    logln("connected to " . TG_IP . ":$API_PORT");
    fwrite($fp, "Action: Login\r\nUsername: {$GLOBALS['API_USER']}\r\nSecret: {$GLOBALS['API_PASS']}\r\n\r\n");
    stream_set_timeout($fp, 30);

    $block = '';
    $loggedin = null;
    while (!feof($fp)) {
        $line = fgets($fp);
        if ($line === false) {
            $meta = stream_get_meta_data($fp);
            if (!empty($meta['timed_out'])) { fwrite($fp, "Action: Ping\r\n\r\n"); continue; }
            break;
        }
        if ($CAPTURE) { fwrite(STDERR, $line); }

        // block boundary: blank line, or an --END marker
        if (trim($line) === '' || stripos($line, '--END') === 0) {
            if (trim($block) !== '') {
                $e = parse_block($block);
                if ($loggedin === null && isset($e['response'])) {
                    $loggedin = (strtolower($e['response']) === 'success');
                    logln("login " . ($loggedin ? 'OK' : 'FAILED: ' . json_encode($e)));
                    if (!$loggedin) { fclose($fp); sleep(10); continue 2; }
                } elseif (!$CAPTURE) {
                    handle_event($e);
                }
                $block = '';
            }
            continue;
        }
        $block .= $line;
    }
    fclose($fp);
    logln("disconnected; reconnect 5s");
    sleep(5);
}
