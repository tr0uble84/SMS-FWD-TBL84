<?php
/* schedsend.php — sends due scheduled SMS for the TG200 console.
   Run from cron/systemd-timer every minute:  php /opt/smsconsole/schedsend.php
   Shares sms.db with sms.php. Keeps secrets in config.php (never committed). */

@include __DIR__ . '/config.php';
defined('TG_IP')       || define('TG_IP',       '192.168.8.100');
defined('TG_API_USER') || define('TG_API_USER', 'jay');
defined('TG_API_PASS') || define('TG_API_PASS', '');
defined('TG_PORT')     || define('TG_PORT',     '1');
defined('DB_PATH')     || define('DB_PATH', __DIR__ . '/sms.db');

function norm_number($n) {
    $n = trim((string)$n);
    $plus = (strlen($n) && $n[0] === '+') ? '+' : '';
    return $plus . preg_replace('/[^0-9]/', '', $n);
}

function tg_send($to, $text, $port, &$err = null) {
    $to = norm_number($to);
    $path = '/cgi/WebCGI?1500101=account=' . rawurlencode(TG_API_USER)
          . '&password=' . rawurlencode(TG_API_PASS)
          . '&port=' . rawurlencode($port)
          . '&destination=' . rawurlencode($to)
          . '&content=' . rawurlencode($text);
    $fp = @fsockopen(TG_IP, 80, $errno, $errstr, 10);
    if (! $fp) { $err = "connection: $errstr"; return false; }
    fwrite($fp, "GET $path HTTP/1.1\r\nHost: " . TG_IP . "\r\nConnection: close\r\n\r\n");
    stream_set_timeout($fp, 20);
    $resp = stream_get_contents($fp);
    fclose($fp);
    $low = strtolower((string)$resp);
    if (strpos($low, 'success') !== false || strpos($low, 'commit') !== false || strpos($low, '"error":0') !== false) return true;
    $body = $resp;
    if (($pos = strpos($resp, "\r\n\r\n")) !== false) $body = substr($resp, $pos + 4);
    $err = trim(strip_tags((string)$body));
    if ($err === '') $err = 'gateway did not confirm';
    return false;
}

$db = new SQLite3(DB_PATH);
$db->busyTimeout(5000);
$db->exec('PRAGMA journal_mode=WAL');

function sched_setting($db, $k) {
    $st = $db->prepare('SELECT v FROM settings WHERE k=:k'); $st->bindValue(':k', $k);
    $r = @$st->execute(); $row = $r ? $r->fetchArray(SQLITE3_ASSOC) : false;
    return $row ? $row['v'] : '';
}
function sched_hook($db, $payload) {
    $url = trim(sched_setting($db, 'hook_out_url')); if ($url === '' || !function_exists('curl_init')) return;
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_POST=>true, CURLOPT_POSTFIELDS=>json_encode($payload, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
        CURLOPT_HTTPHEADER=>['Content-Type: application/json','X-Webhook-Token: '.sched_setting($db,'hook_token')],
        CURLOPT_RETURNTRANSFER=>true, CURLOPT_CONNECTTIMEOUT=>3, CURLOPT_TIMEOUT=>6]);
    curl_exec($ch); curl_close($ch);
}

$now = time();
$res = $db->query('SELECT id,number,content,port FROM scheduled WHERE status="pending" AND send_at<=' . $now . ' ORDER BY send_at ASC LIMIT 50');
$rows = [];
while ($r = $res->fetchArray(SQLITE3_ASSOC)) $rows[] = $r;

foreach ($rows as $r) {
    // claim it first so a second run can't double-send
    $claim = $db->prepare('UPDATE scheduled SET status="sending" WHERE id=:id AND status="pending"');
    $claim->bindValue(':id', $r['id'], SQLITE3_INTEGER);
    $claim->execute();
    if ($db->changes() === 0) continue;

    $port = (string)$r['port'];
    if ($port === '') $port = TG_PORT;
    $err = null;
    $ok = tg_send($r['number'], $r['content'], $port, $err);

    // record the outbound message in the conversation
    $st = $db->prepare('INSERT INTO messages(dir,number,content,ts,read,status,port) VALUES("out",:n,:c,:t,1,:s,:p)');
    $st->bindValue(':n', norm_number($r['number']));
    $st->bindValue(':c', (string)$r['content']);
    $st->bindValue(':t', time(), SQLITE3_INTEGER);
    $st->bindValue(':s', $ok ? 'sent' : 'failed');
    $st->bindValue(':p', $port);
    $st->execute();

    $up = $db->prepare('UPDATE scheduled SET status=:s WHERE id=:id');
    $up->bindValue(':s', $ok ? 'sent' : 'failed');
    $up->bindValue(':id', $r['id'], SQLITE3_INTEGER);
    $up->execute();

    sched_hook($db, ['event'=>'sms.out','direction'=>'out','id'=>0,'number'=>norm_number($r['number']),
        'content'=>(string)$r['content'],'port'=>$port,'line'=>$port,'status'=>$ok?'sent':'failed','ts'=>time(),'scheduled'=>true]);

    fwrite(STDERR, sprintf("[%s] scheduled #%d -> %s port %s: %s%s\n",
        date('c'), $r['id'], $r['number'], $port, $ok ? 'SENT' : 'FAILED', $ok ? '' : ' (' . $err . ')'));
}
