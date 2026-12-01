<?php
/* =========================================================================
   TG200 SMS Portal  — multi-line (DID) threaded SMS web client
   - Pick one of YOUR lines (DIDs); see everyone who texted that line
   - Each sender is a conversation; the whole back-and-forth is one chain
   - Reply in the chain; their answers land in the same chain
   - Compose a new message from the selected line to any number
   - Auto-refresh (AJAX polling) so new inbound texts appear by themselves
   - Inbound via webhook (TG200 "SMS to HTTP"); outbound via TG200 HTTP API,
     sent from the correct SIM port for the line
   Config lives in config.php.
   ========================================================================= */

@include __DIR__ . '/config.php';
defined('APP_USER')      || define('APP_USER',      'admin');
defined('APP_PASS')      || define('APP_PASS',      'changeme');
defined('TG_IP')         || define('TG_IP',         '192.168.8.100');
defined('TG_API_USER')   || define('TG_API_USER',   'jay');
defined('TG_API_PASS')   || define('TG_API_PASS',   '');
defined('TG_PORT')       || define('TG_PORT',       '1');
defined('WEBHOOK_TOKEN') || define('WEBHOOK_TOKEN', 'bJSMuLedNgph0sX70Il9VJn');
defined('DB_PATH')       || define('DB_PATH', __DIR__ . '/sms.db');
/* DIDS_JSON: your lines. Each: {label, number, port}. port = TG200 SIM port. */
defined('DIDS_JSON')     || define('DIDS_JSON', json_encode([
    ['label' => 'Line 1', 'number' => '', 'port' => TG_PORT],
]));

date_default_timezone_set('America/Los_Angeles');
header('X-Content-Type-Options: nosniff');

/* -------------------------------------------------------------- DIDs ---- */
function dids() {
    static $d = null;
    if ($d === null) {
        $d = json_decode(DIDS_JSON, true);
        if (!is_array($d) || !count($d)) $d = [['label'=>'Line 1','number'=>'','port'=>TG_PORT]];
        // normalise
        foreach ($d as &$x) {
            $x['port']   = (string)($x['port']   ?? TG_PORT);
            $x['label']  = (string)($x['label']  ?? ('Port '.$x['port']));
            $x['number'] = (string)($x['number'] ?? '');
        }
        unset($x);
    }
    return $d;
}
function default_port() { $d = dids(); return $d[0]['port']; }
function port_label($port) {
    foreach (dids() as $x) if ($x['port'] === (string)$port) return $x['label'];
    return 'Port ' . $port;
}
function valid_port($port) {
    foreach (dids() as $x) if ($x['port'] === (string)$port) return true;
    return false;
}

/* ---------------------------------------------------------------- DB ---- */
function db() {
    static $db = null;
    if ($db === null) {
        $db = new SQLite3(DB_PATH);
        $db->busyTimeout(5000);
        $db->exec('PRAGMA journal_mode=WAL');
        $db->exec('CREATE TABLE IF NOT EXISTS messages(
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            dir TEXT NOT NULL,            -- in | out
            number TEXT NOT NULL,         -- the other party
            content TEXT NOT NULL,
            ts INTEGER NOT NULL,
            read INTEGER NOT NULL DEFAULT 0,
            status TEXT DEFAULT "",       -- sent | failed | ""
            port TEXT NOT NULL DEFAULT "" -- which of YOUR lines (SIM port)
        )');
        $cols = [];
        $r = $db->query("PRAGMA table_info(messages)");
        while ($row = $r->fetchArray(SQLITE3_ASSOC)) $cols[] = $row['name'];
        if (!in_array('read', $cols))   $db->exec('ALTER TABLE messages ADD COLUMN read INTEGER NOT NULL DEFAULT 0');
        if (!in_array('status', $cols)) $db->exec('ALTER TABLE messages ADD COLUMN status TEXT DEFAULT ""');
        if (!in_array('port', $cols)) {
            $db->exec('ALTER TABLE messages ADD COLUMN port TEXT NOT NULL DEFAULT ""');
            // backfill existing rows to the default line (everything so far used it)
            $dp = SQLite3::escapeString(default_port());
            $db->exec("UPDATE messages SET port='$dp' WHERE port='' OR port IS NULL");
        }
        // phone book (v2: rich contacts + multiple numbers per contact)
        $have = $db->querySingle("SELECT name FROM sqlite_master WHERE type='table' AND name='contacts'");
        $ccols = [];
        if ($have) { $r=$db->query('PRAGMA table_info(contacts)'); while($x=$r->fetchArray(SQLITE3_ASSOC)) $ccols[]=$x['name']; }
        $mkContacts = 'CREATE TABLE contacts(
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL DEFAULT "",
            company TEXT NOT NULL DEFAULT "",
            email TEXT NOT NULL DEFAULT "",
            note TEXT NOT NULL DEFAULT "",
            groupname TEXT NOT NULL DEFAULT "",
            favorite INTEGER NOT NULL DEFAULT 0,
            created_at INTEGER NOT NULL DEFAULT 0
        )';
        if ($have && !in_array('groupname', $ccols)) {
            // migrate v1 (single number column) -> v2
            $db->exec('ALTER TABLE contacts RENAME TO contacts_v1');
            $db->exec($mkContacts);
            $db->exec('CREATE TABLE IF NOT EXISTS contact_numbers(
                id INTEGER PRIMARY KEY AUTOINCREMENT, contact_id INTEGER NOT NULL,
                number TEXT NOT NULL, label TEXT NOT NULL DEFAULT "mobile")');
            $res=$db->query('SELECT id,name,number,created_at FROM contacts_v1');
            $insC=$db->prepare('INSERT INTO contacts(id,name,created_at) VALUES(:id,:na,:t)');
            $insN=$db->prepare('INSERT INTO contact_numbers(contact_id,number,label) VALUES(:cid,:nu,"mobile")');
            while($x=$res->fetchArray(SQLITE3_ASSOC)){
                $insC->reset(); $insC->bindValue(':id',$x['id'],SQLITE3_INTEGER); $insC->bindValue(':na',$x['name']); $insC->bindValue(':t',(int)$x['created_at'],SQLITE3_INTEGER); $insC->execute();
                if (trim((string)$x['number'])!=='') { $insN->reset(); $insN->bindValue(':cid',$x['id'],SQLITE3_INTEGER); $insN->bindValue(':nu',norm_number($x['number'])); $insN->execute(); }
            }
            $db->exec('DROP TABLE contacts_v1');
        } elseif (!$have) {
            $db->exec($mkContacts);
        }
        $db->exec('CREATE TABLE IF NOT EXISTS contact_numbers(
            id INTEGER PRIMARY KEY AUTOINCREMENT, contact_id INTEGER NOT NULL,
            number TEXT NOT NULL, label TEXT NOT NULL DEFAULT "mobile")');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_cn_number ON contact_numbers(number)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_cn_contact ON contact_numbers(contact_id)');
        // canned templates + scheduled sends
        $db->exec('CREATE TABLE IF NOT EXISTS templates(id INTEGER PRIMARY KEY AUTOINCREMENT, text TEXT NOT NULL, created_at INTEGER NOT NULL DEFAULT 0)');
        $db->exec('CREATE TABLE IF NOT EXISTS scheduled(id INTEGER PRIMARY KEY AUTOINCREMENT,
            number TEXT NOT NULL, content TEXT NOT NULL, port TEXT NOT NULL DEFAULT "",
            send_at INTEGER NOT NULL, status TEXT NOT NULL DEFAULT "pending", created_at INTEGER NOT NULL DEFAULT 0)');
        // automation rules for inbound SMS + key/value settings (SMTP, etc.)
        $db->exec('CREATE TABLE IF NOT EXISTS rules(id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL DEFAULT "", enabled INTEGER NOT NULL DEFAULT 1,
            port TEXT NOT NULL DEFAULT "", match_type TEXT NOT NULL DEFAULT "all",
            match_value TEXT NOT NULL DEFAULT "", action TEXT NOT NULL DEFAULT "email",
            target TEXT NOT NULL DEFAULT "", created_at INTEGER NOT NULL DEFAULT 0)');
        $db->exec('CREATE TABLE IF NOT EXISTS settings(k TEXT PRIMARY KEY, v TEXT NOT NULL DEFAULT "")');
    }
    return $db;
}

/* --------------------------------------------------- settings (k/v) ---- */
function setting($k, $def = '') {
    $st = db()->prepare('SELECT v FROM settings WHERE k=:k'); $st->bindValue(':k', $k);
    $r = $st->execute()->fetchArray(SQLITE3_ASSOC);
    return $r ? $r['v'] : $def;
}
function setting_put($k, $v) {
    $st = db()->prepare('INSERT INTO settings(k,v) VALUES(:k,:v) ON CONFLICT(k) DO UPDATE SET v=:v');
    $st->bindValue(':k', $k); $st->bindValue(':v', (string)$v); $st->execute();
}

/* --------------------------------------------------- minimal SMTP ------ */
/* Dependency-free SMTP over fsockopen. secure: "ssl" (implicit 465),
   "tls" (STARTTLS, usually 587), or "none". Returns true/false, sets $err. */
function smtp_send($to, $subject, $body, &$err = null) {
    $host = trim(setting('smtp_host')); $port = (int)(setting('smtp_port') ?: 587);
    $user = setting('smtp_user'); $pass = setting('smtp_pass');
    $secure = setting('smtp_secure', 'tls');
    $from = trim(setting('smtp_from') ?: $user); $fromName = setting('smtp_from_name', 'SMS Portal');
    if ($host === '' || $from === '') { $err = 'SMTP not configured'; return false; }

    $transport = ($secure === 'ssl') ? "ssl://$host" : $host;
    $fp = @fsockopen($transport, $port, $errno, $errstr, 15);
    if (!$fp) { $err = "connect: $errstr"; return false; }
    stream_set_timeout($fp, 15);
    $read = function() use ($fp) { $d=''; while(($line=fgets($fp,515))!==false){ $d.=$line; if(isset($line[3])&&$line[3]===' ')break; } return $d; };
    $cmd  = function($c) use ($fp, $read) { fwrite($fp, $c."\r\n"); return $read(); };
    $expect = function($resp,$codes,&$err){ $code=(int)substr($resp,0,3); if(!in_array($code,$codes,true)){ $err='SMTP: '.trim($resp); return false;} return true; };

    $r = $read(); if (!$expect($r,[220],$err)) { fclose($fp); return false; }
    $ehlo = 'EHLO '.(gethostname()?:'localhost');
    $r = $cmd($ehlo); if (!$expect($r,[250],$err)) { fclose($fp); return false; }
    if ($secure === 'tls') {
        $r = $cmd('STARTTLS'); if (!$expect($r,[220],$err)) { fclose($fp); return false; }
        if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT|STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT|STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT)) { $err='STARTTLS failed'; fclose($fp); return false; }
        $r = $cmd($ehlo); if (!$expect($r,[250],$err)) { fclose($fp); return false; }
    }
    if ($user !== '') {
        $r = $cmd('AUTH LOGIN'); if (!$expect($r,[334],$err)) { fclose($fp); return false; }
        $r = $cmd(base64_encode($user)); if (!$expect($r,[334],$err)) { fclose($fp); return false; }
        $r = $cmd(base64_encode($pass)); if (!$expect($r,[235],$err)) { fclose($fp); return false; }
    }
    $r = $cmd('MAIL FROM:<'.$from.'>'); if (!$expect($r,[250],$err)) { fclose($fp); return false; }
    $r = $cmd('RCPT TO:<'.$to.'>');     if (!$expect($r,[250,251],$err)) { fclose($fp); return false; }
    $r = $cmd('DATA');                  if (!$expect($r,[354],$err)) { fclose($fp); return false; }
    $headers  = 'From: '.mb_encode_mimeheader($fromName).' <'.$from.">\r\n";
    $headers .= 'To: <'.$to.">\r\n";
    $headers .= 'Subject: '.mb_encode_mimeheader($subject)."\r\n";
    $headers .= "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n";
    $headers .= 'Date: '.date('r')."\r\n";
    $data = str_replace("\n.", "\n..", str_replace("\r\n", "\n", $body));
    $data = str_replace("\n", "\r\n", $data);
    $r = $cmd($headers."\r\n".$data."\r\n."); if (!$expect($r,[250],$err)) { fclose($fp); return false; }
    $cmd('QUIT'); fclose($fp);
    return true;
}

/* ------------------------------------------- apply inbound rules ------- */
function apply_rules($number, $content, $port) {
    $port = (string)$port;
    $res = db()->query('SELECT * FROM rules WHERE enabled=1 ORDER BY id');
    while ($rule = $res->fetchArray(SQLITE3_ASSOC)) {
        if ($rule['port'] !== '' && (string)$rule['port'] !== $port) continue;
        $mt = $rule['match_type']; $mv = (string)$rule['match_value'];
        $ok = false;
        if ($mt === 'all') $ok = true;
        elseif ($mt === 'from') $ok = ($mv !== '' && strpos(norm_number($number), norm_number($mv)) !== false);
        elseif ($mt === 'contains') $ok = ($mv !== '' && mb_stripos($content, $mv) !== false);
        elseif ($mt === 'starts') $ok = ($mv !== '' && mb_stripos($content, $mv) === 0);
        if (!$ok) continue;

        $line = port_label($port);
        if ($rule['action'] === 'email' && trim($rule['target']) !== '') {
            $subj = 'SMS from '.$number.' ('.$line.')';
            $body = "From: $number\nLine: $line\nTime: ".date('r')."\n\n".$content;
            $e = null; smtp_send(trim($rule['target']), $subj, $body, $e);
        } elseif ($rule['action'] === 'forward' && trim($rule['target']) !== '') {
            $fwd = 'Fwd from '.$number.': '.$content;
            $e = null; tg_send(trim($rule['target']), $fwd, $port, $e);
        }
    }
}

/* Assemble a contact with its numbers from a row id. */
function contact_row($id) {
    $st=db()->prepare('SELECT * FROM contacts WHERE id=:id'); $st->bindValue(':id',$id,SQLITE3_INTEGER);
    $c=$st->execute()->fetchArray(SQLITE3_ASSOC); if(!$c) return null;
    $nums=[]; $sn=db()->prepare('SELECT number,label FROM contact_numbers WHERE contact_id=:id ORDER BY id');
    $sn->bindValue(':id',$id,SQLITE3_INTEGER); $rn=$sn->execute();
    while($x=$rn->fetchArray(SQLITE3_ASSOC)) $nums[]=['number'=>$x['number'],'label'=>$x['label']];
    return ['id'=>(int)$c['id'],'name'=>$c['name'],'company'=>$c['company'],'email'=>$c['email'],
            'note'=>$c['note'],'group'=>$c['groupname'],'favorite'=>(int)$c['favorite'],'numbers'=>$nums];
}

/* Parse imported contacts: vCard (.vcf) or CSV "name,number".
   Returns rich contacts: [{name,company,email,note,group,numbers:[{number,label}]}]. */
function parse_contacts_import($text) {
    $text = (string) $text;
    $out = [];
    if (stripos($text, 'BEGIN:VCARD') !== false) {
        foreach (preg_split('/BEGIN:VCARD/i', $text) as $card) {
            if (trim($card) === '') continue;
            $card = "\n" . $card;
            $c = ['name'=>'','company'=>'','email'=>'','note'=>'','group'=>'','numbers'=>[]];
            if (preg_match('/\nFN[^:\n]*:(.+)/i', $card, $m)) $c['name'] = trim($m[1]);
            if (preg_match('/\nORG[^:\n]*:(.+)/i', $card, $m)) $c['company'] = trim(str_replace(';',' ',$m[1]));
            if (preg_match('/\nEMAIL[^:\n]*:(.+)/i', $card, $m)) $c['email'] = trim($m[1]);
            if (preg_match('/\nNOTE[^:\n]*:(.+)/i', $card, $m)) $c['note'] = trim($m[1]);
            if (preg_match('/\nCATEGORIES[^:\n]*:(.+)/i', $card, $m)) $c['group'] = trim(explode(',',$m[1])[0]);
            if (preg_match_all('/\nTEL([^:\n]*):(.+)/i', $card, $mm, PREG_SET_ORDER)) {
                foreach ($mm as $t) {
                    $label='mobile';
                    if (preg_match('/TYPE=([A-Za-z]+)/i',$t[1],$lm)) $label=strtolower($lm[1]);
                    elseif (preg_match('/(CELL|HOME|WORK|MAIN|FAX)/i',$t[1],$lm)) $label=strtolower($lm[1]);
                    $c['numbers'][] = ['number'=>trim($t[2]),'label'=>$label];
                }
            }
            if ($c['name']!=='' || $c['numbers']) $out[] = $c;
        }
        return $out;
    }
    foreach (preg_split('/\r\n|\r|\n/', $text) as $i => $line) {
        $line = trim($line); if ($line === '') continue;
        $parts = str_getcsv($line);
        if (count($parts) === 1) { $out[] = ['name'=>'','company'=>'','email'=>'','note'=>'','group'=>'','numbers'=>[['number'=>$parts[0],'label'=>'mobile']]]; continue; }
        $a = trim((string) $parts[0]); $b = trim((string) $parts[1]);
        if ($i === 0 && preg_match('/name|number|phone|contact|mobile/i', $a.$b) && !preg_match('/\d/', $a.$b)) continue; // header
        $da = preg_replace('/[^0-9]/','',$a); $dbn = preg_replace('/[^0-9]/','',$b);
        if (strlen($dbn) >= strlen($da)) $out[] = ['name'=>$a,'company'=>'','email'=>'','note'=>'','group'=>'','numbers'=>[['number'=>$b,'label'=>'mobile']]];
        else $out[] = ['name'=>$b,'company'=>'','email'=>'','note'=>'','group'=>'','numbers'=>[['number'=>$a,'label'=>'mobile']]];
    }
    return $out;
}

/* Build a vCard 3.0 string from contact rows (for export). */
function contacts_to_vcard($contacts) {
    $out = '';
    foreach ($contacts as $c) {
        $out .= "BEGIN:VCARD\r\nVERSION:3.0\r\n";
        $out .= 'FN:' . $c['name'] . "\r\n";
        if ($c['company']!=='') $out .= 'ORG:' . $c['company'] . "\r\n";
        if ($c['email']!=='')   $out .= 'EMAIL:' . $c['email'] . "\r\n";
        if ($c['note']!=='')    $out .= 'NOTE:' . str_replace(["\r","\n"],[' ',' '],$c['note']) . "\r\n";
        if ($c['group']!=='')   $out .= 'CATEGORIES:' . $c['group'] . "\r\n";
        foreach ($c['numbers'] as $n) $out .= 'TEL;TYPE=' . strtoupper($n['label']) . ':' . $n['number'] . "\r\n";
        $out .= "END:VCARD\r\n";
    }
    return $out;
}
function norm_number($n) {
    $n = trim((string)$n);
    $plus = (strlen($n) && $n[0] === '+') ? '+' : '';
    return $plus . preg_replace('/[^0-9]/', '', $n);
}
function store_msg($dir, $number, $content, $port, $status = '') {
    $port = (string)$port;
    if ($port === '') $port = default_port();
    $ts = time();
    $st = db()->prepare('INSERT INTO messages(dir,number,content,ts,read,status,port) VALUES(:d,:n,:c,:t,:r,:s,:p)');
    $st->bindValue(':d', $dir);
    $st->bindValue(':n', norm_number($number));
    $st->bindValue(':c', (string)$content);
    $st->bindValue(':t', $ts, SQLITE3_INTEGER);
    $st->bindValue(':r', $dir === 'out' ? 1 : 0, SQLITE3_INTEGER);
    $st->bindValue(':s', $status);
    $st->bindValue(':p', $port);
    $st->execute();
    $id = db()->lastInsertRowID();
    fire_msg_hook($dir, norm_number($number), (string)$content, $port, $status, $id, $ts);
    return $id;
}

/* ----------------------------------------- outbound webhooks (n8n) ----- */
/* POST a JSON event to a configured URL on every inbound/outbound SMS.
   Short timeouts; failures are swallowed so they never block messaging. */
function post_hook($url, array $payload, $token = '') {
    $url = trim($url); if ($url === '') return;
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Webhook-Token: '.$token],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 6,
        ]);
        curl_exec($ch); curl_close($ch);
    }
}
function fire_msg_hook($dir, $number, $content, $port, $status, $id, $ts) {
    $url = setting($dir === 'in' ? 'hook_in_url' : 'hook_out_url');
    if (trim($url) === '') return;
    post_hook($url, [
        'event'     => 'sms.'.$dir,
        'direction' => $dir,
        'id'        => (int)$id,
        'number'    => $number,
        'content'   => $content,
        'port'      => (string)$port,
        'line'      => port_label($port),
        'status'    => $status,
        'ts'        => (int)$ts,
    ], setting('hook_token'));
}

/* ------------------------------------------------------- TG200 send ---- */
function tg_send($to, $text, $port, &$err = null) {
    $to = norm_number($to);
    // The TG200 runs an old Boa server that emits non-compliant HTTP headers
    // (a header line with no colon, Content-Type wrapped in <angle brackets>).
    // curl rejects that with "Header without colon" and drops the body, so we
    // read it over a raw socket instead and scan the whole response.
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

    $low = strtolower((string) $resp);
    if (strpos($low, 'success') !== false || strpos($low, 'commit') !== false || strpos($low, '"error":0') !== false) {
        return true;
    }

    // Report just the body (strip the HTTP headers) on a real failure.
    $body = $resp;
    if (($pos = strpos($resp, "\r\n\r\n")) !== false) {
        $body = substr($resp, $pos + 4);
    }
    $err = trim(strip_tags((string) $body));
    if ($err === '') $err = 'gateway did not confirm';
    return false;
}

/* ----------------------------------------------- WEBHOOK (inbound) ----- */
/* TG200 -> /sms.php?webhook=TOKEN&number=<sender>&content=<text>&port=<slot> */
if (isset($_GET['webhook'])) {
    header('Content-Type: text/plain');
    if (!hash_equals(WEBHOOK_TOKEN, (string)$_GET['webhook'])) { http_response_code(403); echo 'forbidden'; exit; }
    $src  = $_REQUEST['sender'] ?? $_REQUEST['number'] ?? $_REQUEST['from'] ?? $_REQUEST['src'] ?? $_REQUEST['phonenumber'] ?? '';
    $msg  = $_REQUEST['content'] ?? $_REQUEST['message'] ?? $_REQUEST['text'] ?? $_REQUEST['sms'] ?? $_REQUEST['body'] ?? '';
    $port = $_REQUEST['port'] ?? $_REQUEST['slot'] ?? $_REQUEST['gsm'] ?? $_REQUEST['sim'] ?? $_REQUEST['trunk'] ?? '';
    if ($src === '' && $msg === '') { echo 'ok (no data)'; exit; }
    store_msg('in', $src, $msg, $port);
    // fire any matching automation rules (forward to email / another number)
    $rp = ($port === '') ? default_port() : $port;
    @apply_rules($src, (string)$msg, $rp);
    echo 'ok';
    exit;
}

/* --------------------------------- n8n -> console: send an SMS --------- */
/* POST/GET ?send_sms=<hook_token>&number=&content=&port=  → sends via TG200.
   Lets n8n (or any script) send texts for advanced auto-reply rules. */
if (isset($_GET['send_sms'])) {
    header('Content-Type: application/json');
    $tok = setting('hook_token');
    if ($tok === '' || !hash_equals($tok, (string)$_GET['send_sms'])) { http_response_code(403); echo json_encode(['ok'=>false,'error'=>'forbidden']); exit; }
    $to   = norm_number($_REQUEST['number'] ?? $_REQUEST['to'] ?? '');
    $text = (string)($_REQUEST['content'] ?? $_REQUEST['text'] ?? $_REQUEST['message'] ?? '');
    $port = (string)($_REQUEST['port'] ?? default_port()); if (!valid_port($port)) $port = default_port();
    if ($to === '' || $text === '') { echo json_encode(['ok'=>false,'error'=>'number and content required']); exit; }
    $err = null; $ok = tg_send($to, $text, $port, $err);
    $id = store_msg('out', $to, $text, $port, $ok ? 'sent' : 'failed');
    echo json_encode($ok ? ['ok'=>true,'id'=>$id] : ['ok'=>false,'error'=>$err ?: 'gateway error','id'=>$id]);
    exit;
}

/* --------------------------------------------------------- SESSION ----- */
session_start();
$authed = !empty($_SESSION['authed']);

if (isset($_POST['login'])) {
    $u=(string)($_POST['u']??''); $p=(string)($_POST['p']??'');
    if (hash_equals(APP_USER,$u) && hash_equals(APP_PASS,$p)) {
        session_regenerate_id(true); $_SESSION['authed']=true; header('Location: ?'); exit;
    } else { $login_err='Wrong username or password.'; }
}
if (isset($_GET['logout'])) { session_destroy(); header('Location: ?'); exit; }

/* ------------------------------------------------------- JSON API ------ */
if (isset($_GET['api'])) {
    header('Content-Type: application/json');
    if (!$authed) { http_response_code(401); echo json_encode(['error'=>'auth']); exit; }
    $api = $_GET['api'];

    if ($api === 'threads') {
        // one row per (line, sender): latest message + unread count
        $want = isset($_GET['port']) ? (string)$_GET['port'] : null; // optional filter
        $rows = [];
        $res = db()->query('
            SELECT m.number AS number, m.port AS port,
                   (SELECT content FROM messages WHERE number=m.number AND port=m.port ORDER BY id DESC LIMIT 1) AS last_content,
                   (SELECT dir     FROM messages WHERE number=m.number AND port=m.port ORDER BY id DESC LIMIT 1) AS last_dir,
                   (SELECT ts      FROM messages WHERE number=m.number AND port=m.port ORDER BY id DESC LIMIT 1) AS last_ts,
                   SUM(CASE WHEN dir="in" AND read=0 THEN 1 ELSE 0 END) AS unread,
                   MAX(id) AS maxid
            FROM messages m GROUP BY m.number, m.port ORDER BY maxid DESC');
        while ($r = $res->fetchArray(SQLITE3_ASSOC)) {
            if ($want !== null && (string)$r['port'] !== $want) continue;
            $rows[] = [
                'number'=>$r['number'], 'port'=>(string)$r['port'], 'did'=>port_label($r['port']),
                'last'=>mb_substr((string)$r['last_content'],0,120), 'dir'=>$r['last_dir'],
                'ts'=>(int)$r['last_ts'], 'unread'=>(int)$r['unread'],
            ];
        }
        echo json_encode(['threads'=>$rows, 'maxid'=>(int)(db()->querySingle('SELECT MAX(id) FROM messages'))]);
        exit;
    }

    if ($api === 'thread') {
        $num  = norm_number($_GET['number'] ?? '');
        $port = (string)($_GET['port'] ?? default_port());
        $st = db()->prepare('SELECT id,dir,content,ts,status,port FROM messages WHERE number=:n AND port=:p ORDER BY id ASC');
        $st->bindValue(':n',$num); $st->bindValue(':p',$port);
        $res=$st->execute(); $msgs=[];
        while ($r=$res->fetchArray(SQLITE3_ASSOC))
            $msgs[]=['id'=>(int)$r['id'],'dir'=>$r['dir'],'content'=>$r['content'],'ts'=>(int)$r['ts'],'status'=>$r['status'],'port'=>(string)$r['port']];
        $u=db()->prepare('UPDATE messages SET read=1 WHERE number=:n AND port=:p AND dir="in" AND read=0');
        $u->bindValue(':n',$num); $u->bindValue(':p',$port); $u->execute();
        echo json_encode(['number'=>$num,'port'=>$port,'did'=>port_label($port),'messages'=>$msgs]);
        exit;
    }

    if ($api === 'poll') {
        $after=(int)($_GET['after']??0);
        $st=db()->prepare('SELECT id,dir,number,content,ts,status,port FROM messages WHERE id>:a ORDER BY id ASC');
        $st->bindValue(':a',$after,SQLITE3_INTEGER); $res=$st->execute(); $msgs=[];
        while ($r=$res->fetchArray(SQLITE3_ASSOC))
            $msgs[]=['id'=>(int)$r['id'],'dir'=>$r['dir'],'number'=>$r['number'],'content'=>$r['content'],'ts'=>(int)$r['ts'],'status'=>$r['status'],'port'=>(string)$r['port']];
        echo json_encode(['messages'=>$msgs,'maxid'=>(int)(db()->querySingle('SELECT MAX(id) FROM messages'))]);
        exit;
    }

    if ($api === 'send' && $_SERVER['REQUEST_METHOD']==='POST') {
        $to=norm_number($_POST['number']??''); $text=(string)($_POST['content']??'');
        $port=(string)($_POST['port']??default_port());
        if (!valid_port($port)) $port=default_port();
        if ($to===''||$text==='') { echo json_encode(['ok'=>false,'error'=>'number and message required']); exit; }
        $err=null; $ok=tg_send($to,$text,$port,$err);
        $id=store_msg('out',$to,$text,$port,$ok?'sent':'failed');
        echo json_encode(['ok'=>$ok,'id'=>$id,'error'=>$err,'ts'=>time(),'port'=>$port]);
        exit;
    }

    /* ---- Contacts (phone book) ---- */
    if ($api === 'contacts') {
        $q=trim((string)($_GET['q']??'')); $grp=(string)($_GET['group']??'');
        $sql='SELECT DISTINCT c.id FROM contacts c LEFT JOIN contact_numbers n ON n.contact_id=c.id WHERE 1=1';
        $params=[];
        if ($q!=='') { $sql.=' AND (c.name LIKE :q OR c.company LIKE :q OR c.email LIKE :q OR n.number LIKE :q)'; $params[':q']='%'.$q.'%'; }
        if ($grp!=='') { $sql.=' AND c.groupname=:g'; $params[':g']=$grp; }
        $st=db()->prepare($sql); foreach($params as $k=>$v)$st->bindValue($k,$v); $res=$st->execute();
        $list=[]; while($r=$res->fetchArray(SQLITE3_ASSOC)){ $c=contact_row($r['id']); if($c)$list[]=$c; }
        usort($list, function($a,$b){ if($a['favorite']!=$b['favorite']) return $b['favorite']-$a['favorite'];
            return strcasecmp($a['name']!==''?$a['name']:'~', $b['name']!==''?$b['name']:'~'); });
        $groups=[]; $g=db()->query('SELECT DISTINCT groupname FROM contacts WHERE groupname!="" ORDER BY groupname COLLATE NOCASE');
        while($x=$g->fetchArray(SQLITE3_ASSOC))$groups[]=$x['groupname'];
        echo json_encode(['contacts'=>$list,'groups'=>$groups]);
        exit;
    }
    if ($api === 'contact_save' && $_SERVER['REQUEST_METHOD']==='POST') {
        $id=(int)($_POST['id']??0);
        $name=trim((string)($_POST['name']??'')); $company=trim((string)($_POST['company']??''));
        $email=trim((string)($_POST['email']??'')); $note=trim((string)($_POST['note']??''));
        $group=trim((string)($_POST['group']??'')); $fav=empty($_POST['favorite'])?0:1;
        $numbers=json_decode((string)($_POST['numbers']??'[]'),true); if(!is_array($numbers))$numbers=[];
        $clean=[]; foreach($numbers as $nn){ $num=norm_number($nn['number']??''); if($num==='')continue; $clean[]=['number'=>$num,'label'=>trim((string)($nn['label']??'mobile'))?:'mobile']; }
        if ($name==='' && !$clean) { echo json_encode(['ok'=>false,'error'=>'need a name or a number']); exit; }
        if ($id>0) {
            $st=db()->prepare('UPDATE contacts SET name=:na,company=:co,email=:em,note=:no,groupname=:gr,favorite=:fa WHERE id=:id');
            $st->bindValue(':id',$id,SQLITE3_INTEGER);
        } else {
            $st=db()->prepare('INSERT INTO contacts(name,company,email,note,groupname,favorite,created_at) VALUES(:na,:co,:em,:no,:gr,:fa,'.time().')');
        }
        $st->bindValue(':na',$name);$st->bindValue(':co',$company);$st->bindValue(':em',$email);
        $st->bindValue(':no',$note);$st->bindValue(':gr',$group);$st->bindValue(':fa',$fav,SQLITE3_INTEGER);
        $st->execute(); if($id<=0)$id=db()->lastInsertRowID();
        $d=db()->prepare('DELETE FROM contact_numbers WHERE contact_id=:id'); $d->bindValue(':id',$id,SQLITE3_INTEGER); $d->execute();
        $in=db()->prepare('INSERT INTO contact_numbers(contact_id,number,label) VALUES(:id,:nu,:la)');
        foreach($clean as $n){ $in->reset(); $in->bindValue(':id',$id,SQLITE3_INTEGER); $in->bindValue(':nu',$n['number']); $in->bindValue(':la',$n['label']); $in->execute(); }
        echo json_encode(['ok'=>true,'id'=>$id]);
        exit;
    }
    if ($api === 'contact_fav' && $_SERVER['REQUEST_METHOD']==='POST') {
        $st=db()->prepare('UPDATE contacts SET favorite=CASE favorite WHEN 1 THEN 0 ELSE 1 END WHERE id=:id');
        $st->bindValue(':id',(int)($_POST['id']??0),SQLITE3_INTEGER); $st->execute();
        echo json_encode(['ok'=>true]); exit;
    }
    if ($api === 'contact_delete' && $_SERVER['REQUEST_METHOD']==='POST') {
        $id=(int)($_POST['id']??0);
        $a=db()->prepare('DELETE FROM contacts WHERE id=:id'); $a->bindValue(':id',$id,SQLITE3_INTEGER); $a->execute();
        $b=db()->prepare('DELETE FROM contact_numbers WHERE contact_id=:id'); $b->bindValue(':id',$id,SQLITE3_INTEGER); $b->execute();
        echo json_encode(['ok'=>true]);
        exit;
    }
    if ($api === 'contacts_import' && $_SERVER['REQUEST_METHOD']==='POST') {
        $cards = parse_contacts_import($_POST['data'] ?? '');
        // existing numbers (to avoid duplicates) and names
        $existNums=[]; $r=db()->query('SELECT number FROM contact_numbers'); while($x=$r->fetchArray(SQLITE3_ASSOC))$existNums[$x['number']]=1;
        $n=0;
        foreach ($cards as $c) {
            $new=[]; foreach($c['numbers'] as $nn){ $num=norm_number($nn['number']); if($num===''||isset($existNums[$num]))continue; $new[]=['number'=>$num,'label'=>$nn['label']??'mobile']; $existNums[$num]=1; }
            if (!$new && $c['name']==='') continue; // nothing to add
            $st=db()->prepare('INSERT INTO contacts(name,company,email,note,groupname,created_at) VALUES(:na,:co,:em,:no,:gr,'.time().')');
            $st->bindValue(':na',trim((string)$c['name'])); $st->bindValue(':co',(string)$c['company']); $st->bindValue(':em',(string)$c['email']);
            $st->bindValue(':no',(string)$c['note']); $st->bindValue(':gr',(string)$c['group']); $st->execute();
            $cid=db()->lastInsertRowID();
            $in=db()->prepare('INSERT INTO contact_numbers(contact_id,number,label) VALUES(:id,:nu,:la)');
            foreach($new as $nn){ $in->reset(); $in->bindValue(':id',$cid,SQLITE3_INTEGER); $in->bindValue(':nu',$nn['number']); $in->bindValue(':la',$nn['label']); $in->execute(); }
            $n++;
        }
        echo json_encode(['ok'=>true,'imported'=>$n]);
        exit;
    }
    if ($api === 'search') {
        $q=trim((string)($_GET['q']??''));
        if ($q===''){ echo json_encode(['messages'=>[],'contacts'=>[]]); exit; }
        $like='%'.$q.'%';
        $st=db()->prepare('SELECT id,dir,number,port,content,ts FROM messages WHERE content LIKE :q OR number LIKE :q ORDER BY id DESC LIMIT 60');
        $st->bindValue(':q',$like); $res=$st->execute(); $msgs=[];
        while($r=$res->fetchArray(SQLITE3_ASSOC)) $msgs[]=['id'=>(int)$r['id'],'dir'=>$r['dir'],'number'=>$r['number'],'port'=>(string)$r['port'],'content'=>$r['content'],'ts'=>(int)$r['ts']];
        $contacts=[];
        $cs=db()->prepare('SELECT DISTINCT c.id FROM contacts c LEFT JOIN contact_numbers n ON n.contact_id=c.id WHERE c.name LIKE :q OR c.company LIKE :q OR c.email LIKE :q OR n.number LIKE :q LIMIT 25');
        $cs->bindValue(':q',$like); $cr=$cs->execute();
        while($r=$cr->fetchArray(SQLITE3_ASSOC)){ $c=contact_row($r['id']); if($c)$contacts[]=$c; }
        echo json_encode(['messages'=>$msgs,'contacts'=>$contacts]);
        exit;
    }
    if ($api === 'contacts_export') {
        $all=[]; $r=db()->query('SELECT id FROM contacts'); while($x=$r->fetchArray(SQLITE3_ASSOC)){ $c=contact_row($x['id']); if($c)$all[]=$c; }
        $fmt=strtolower((string)($_GET['fmt']??'vcf'));
        if ($fmt==='csv') {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="contacts.csv"');
            $o=fopen('php://output','w'); fputcsv($o,['name','number','label','company','email','group']);
            foreach($all as $c){ $ns=$c['numbers']?:[['number'=>'','label'=>'']]; foreach($ns as $n) fputcsv($o,[$c['name'],$n['number'],$n['label'],$c['company'],$c['email'],$c['group']]); }
            fclose($o);
        } else {
            header('Content-Type: text/vcard; charset=utf-8');
            header('Content-Disposition: attachment; filename="contacts.vcf"');
            echo contacts_to_vcard($all);
        }
        exit;
    }

    /* ---- Templates (canned replies) ---- */
    if ($api === 'templates') {
        $rows=[]; $res=db()->query('SELECT id,text FROM templates ORDER BY id DESC');
        while($r=$res->fetchArray(SQLITE3_ASSOC))$rows[]=['id'=>(int)$r['id'],'text'=>$r['text']];
        echo json_encode(['templates'=>$rows]); exit;
    }
    if ($api === 'template_save' && $_SERVER['REQUEST_METHOD']==='POST') {
        $id=(int)($_POST['id']??0); $text=trim((string)($_POST['text']??''));
        if($text===''){ echo json_encode(['ok'=>false,'error'=>'empty']); exit; }
        if($id>0){ $st=db()->prepare('UPDATE templates SET text=:t WHERE id=:id'); $st->bindValue(':t',$text); $st->bindValue(':id',$id,SQLITE3_INTEGER); }
        else{ $st=db()->prepare('INSERT INTO templates(text,created_at) VALUES(:t,'.time().')'); $st->bindValue(':t',$text); }
        $st->execute(); echo json_encode(['ok'=>true]); exit;
    }
    if ($api === 'template_delete' && $_SERVER['REQUEST_METHOD']==='POST') {
        $st=db()->prepare('DELETE FROM templates WHERE id=:id'); $st->bindValue(':id',(int)($_POST['id']??0),SQLITE3_INTEGER); $st->execute();
        echo json_encode(['ok'=>true]); exit;
    }

    /* ---- Scheduled sends ---- */
    if ($api === 'scheduled') {
        $rows=[]; $res=db()->query('SELECT id,number,content,port,send_at,status FROM scheduled WHERE status="pending" ORDER BY send_at ASC');
        while($r=$res->fetchArray(SQLITE3_ASSOC))$rows[]=['id'=>(int)$r['id'],'number'=>$r['number'],'content'=>$r['content'],'port'=>(string)$r['port'],'send_at'=>(int)$r['send_at']];
        echo json_encode(['scheduled'=>$rows]); exit;
    }
    if ($api === 'schedule_create' && $_SERVER['REQUEST_METHOD']==='POST') {
        $to=norm_number($_POST['number']??''); $text=(string)($_POST['content']??'');
        $port=(string)($_POST['port']??default_port()); if(!valid_port($port))$port=default_port();
        $at=(int)($_POST['send_at']??0);
        if($to===''||$text===''||$at<=0){ echo json_encode(['ok'=>false,'error'=>'number, message and time required']); exit; }
        $st=db()->prepare('INSERT INTO scheduled(number,content,port,send_at,status,created_at) VALUES(:n,:c,:p,:a,"pending",'.time().')');
        $st->bindValue(':n',$to);$st->bindValue(':c',$text);$st->bindValue(':p',$port);$st->bindValue(':a',$at,SQLITE3_INTEGER);
        $st->execute(); echo json_encode(['ok'=>true,'id'=>db()->lastInsertRowID()]); exit;
    }
    if ($api === 'schedule_cancel' && $_SERVER['REQUEST_METHOD']==='POST') {
        $st=db()->prepare('UPDATE scheduled SET status="canceled" WHERE id=:id'); $st->bindValue(':id',(int)($_POST['id']??0),SQLITE3_INTEGER); $st->execute();
        echo json_encode(['ok'=>true]); exit;
    }
    // ---- automation rules ----
    if ($api === 'rules') {
        $rows=[]; $res=db()->query('SELECT id,name,enabled,port,match_type,match_value,action,target FROM rules ORDER BY id');
        while($r=$res->fetchArray(SQLITE3_ASSOC)){ $r['enabled']=(int)$r['enabled']; $rows[]=$r; }
        echo json_encode(['rules'=>$rows]); exit;
    }
    if ($api === 'rule_save' && $_SERVER['REQUEST_METHOD']==='POST') {
        $id=(int)($_POST['id']??0);
        $name=trim((string)($_POST['name']??''));
        $enabled=empty($_POST['enabled'])?0:1;
        $port=(string)($_POST['port']??''); if($port!=='' && !valid_port($port))$port='';
        $mt=(string)($_POST['match_type']??'all'); if(!in_array($mt,['all','from','contains','starts'],true))$mt='all';
        $mv=trim((string)($_POST['match_value']??''));
        $action=(string)($_POST['action']??'email'); if(!in_array($action,['email','forward'],true))$action='email';
        $target=trim((string)($_POST['target']??''));
        if($target===''){ echo json_encode(['ok'=>false,'error'=>($action==='email'?'email address required':'phone number required')]); exit; }
        if($action==='email' && !filter_var($target,FILTER_VALIDATE_EMAIL)){ echo json_encode(['ok'=>false,'error'=>'invalid email address']); exit; }
        if($name===''){ $name=($action==='email'?'Email ':'Forward ').$target; }
        if($id>0){
            $st=db()->prepare('UPDATE rules SET name=:na,enabled=:en,port=:po,match_type=:mt,match_value=:mv,action=:ac,target=:tg WHERE id=:id');
            $st->bindValue(':id',$id,SQLITE3_INTEGER);
        } else {
            $st=db()->prepare('INSERT INTO rules(name,enabled,port,match_type,match_value,action,target,created_at) VALUES(:na,:en,:po,:mt,:mv,:ac,:tg,'.time().')');
        }
        $st->bindValue(':na',$name);$st->bindValue(':en',$enabled,SQLITE3_INTEGER);$st->bindValue(':po',$port);
        $st->bindValue(':mt',$mt);$st->bindValue(':mv',$mv);$st->bindValue(':ac',$action);$st->bindValue(':tg',$target);
        $st->execute(); echo json_encode(['ok'=>true]); exit;
    }
    if ($api === 'rule_delete' && $_SERVER['REQUEST_METHOD']==='POST') {
        $st=db()->prepare('DELETE FROM rules WHERE id=:id'); $st->bindValue(':id',(int)($_POST['id']??0),SQLITE3_INTEGER); $st->execute();
        echo json_encode(['ok'=>true]); exit;
    }
    if ($api === 'rule_toggle' && $_SERVER['REQUEST_METHOD']==='POST') {
        $st=db()->prepare('UPDATE rules SET enabled=1-enabled WHERE id=:id'); $st->bindValue(':id',(int)($_POST['id']??0),SQLITE3_INTEGER); $st->execute();
        echo json_encode(['ok'=>true]); exit;
    }
    // ---- SMTP / settings ----
    if ($api === 'settings_get') {
        echo json_encode(['settings'=>[
            'smtp_host'=>setting('smtp_host'),'smtp_port'=>setting('smtp_port','587'),
            'smtp_secure'=>setting('smtp_secure','tls'),'smtp_user'=>setting('smtp_user'),
            'smtp_from'=>setting('smtp_from'),'smtp_from_name'=>setting('smtp_from_name','SMS Portal'),
            'has_pass'=>setting('smtp_pass')!==''?1:0,
            'hook_in_url'=>setting('hook_in_url'),'hook_out_url'=>setting('hook_out_url'),
            'hook_token'=>setting('hook_token'),
        ]]); exit;
    }
    if ($api === 'hooks_save' && $_SERVER['REQUEST_METHOD']==='POST') {
        setting_put('hook_in_url',  trim((string)($_POST['hook_in_url']??'')));
        setting_put('hook_out_url', trim((string)($_POST['hook_out_url']??'')));
        setting_put('hook_token',   trim((string)($_POST['hook_token']??'')));
        echo json_encode(['ok'=>true]); exit;
    }
    if ($api === 'hook_test' && $_SERVER['REQUEST_METHOD']==='POST') {
        $which=(string)($_POST['which']??'in');
        $url=setting($which==='out'?'hook_out_url':'hook_in_url');
        if(trim($url)===''){ echo json_encode(['ok'=>false,'error'=>'set the URL first']); exit; }
        post_hook($url, ['event'=>'sms.'.$which,'direction'=>$which,'id'=>0,'number'=>'+15550000000',
            'content'=>'Test event from SMS Portal','port'=>default_port(),'line'=>port_label(default_port()),
            'status'=>$which==='out'?'sent':'','ts'=>time(),'test'=>true], setting('hook_token'));
        echo json_encode(['ok'=>true]); exit;
    }
    if ($api === 'settings_save' && $_SERVER['REQUEST_METHOD']==='POST') {
        setting_put('smtp_host',trim((string)($_POST['smtp_host']??'')));
        setting_put('smtp_port',(string)((int)($_POST['smtp_port']??587)?:587));
        $sec=(string)($_POST['smtp_secure']??'tls'); if(!in_array($sec,['none','tls','ssl'],true))$sec='tls';
        setting_put('smtp_secure',$sec);
        setting_put('smtp_user',trim((string)($_POST['smtp_user']??'')));
        setting_put('smtp_from',trim((string)($_POST['smtp_from']??'')));
        setting_put('smtp_from_name',trim((string)($_POST['smtp_from_name']??'SMS Portal')));
        // only overwrite the password when a new one is supplied
        if(isset($_POST['smtp_pass']) && $_POST['smtp_pass']!=='') setting_put('smtp_pass',(string)$_POST['smtp_pass']);
        if(isset($_POST['clear_pass']) && $_POST['clear_pass']==='1') setting_put('smtp_pass','');
        echo json_encode(['ok'=>true]); exit;
    }
    if ($api === 'smtp_test' && $_SERVER['REQUEST_METHOD']==='POST') {
        $to=trim((string)($_POST['to']??'')); if(!filter_var($to,FILTER_VALIDATE_EMAIL)){ echo json_encode(['ok'=>false,'error'=>'enter a valid test address']); exit; }
        $e=null; $ok=smtp_send($to,'SMS Portal test email',"This is a test from your SMS Portal.\nSMTP settings are working.",$e);
        echo json_encode($ok?['ok'=>true]:['ok'=>false,'error'=>$e?:'send failed']); exit;
    }
    // ---- group / list send: one message to every contact in a list ----
    if ($api === 'group_send' && $_SERVER['REQUEST_METHOD']==='POST') {
        $group=trim((string)($_POST['group']??'')); $text=(string)($_POST['content']??'');
        $port=(string)($_POST['port']??default_port()); if(!valid_port($port))$port=default_port();
        if($group===''){ echo json_encode(['ok'=>false,'error'=>'pick a list']); exit; }
        if($text===''){ echo json_encode(['ok'=>false,'error'=>'message required']); exit; }
        // first (primary) number of each contact in the list, de-duplicated
        $st=db()->prepare('SELECT id,name FROM contacts WHERE groupname=:g ORDER BY name COLLATE NOCASE');
        $st->bindValue(':g',$group); $res=$st->execute();
        $recips=[]; $seen=[];
        while($c=$res->fetchArray(SQLITE3_ASSOC)){
            $n=db()->prepare('SELECT number FROM contact_numbers WHERE contact_id=:c ORDER BY id LIMIT 1');
            $n->bindValue(':c',$c['id'],SQLITE3_INTEGER); $nr=$n->execute()->fetchArray(SQLITE3_ASSOC);
            if(!$nr) continue; $num=norm_number($nr['number']); if($num===''||isset($seen[$num])) continue;
            $seen[$num]=1; $recips[]=$num;
        }
        if(!count($recips)){ echo json_encode(['ok'=>false,'error'=>'no numbers in this list']); exit; }
        $sent=0; $failed=0;
        foreach($recips as $num){
            $err=null; $ok=tg_send($num,$text,$port,$err);
            store_msg('out',$num,$text,$port,$ok?'sent':'failed');
            if($ok)$sent++; else $failed++;
        }
        echo json_encode(['ok'=>true,'total'=>count($recips),'sent'=>$sent,'failed'=>$failed]); exit;
    }

    http_response_code(400); echo json_encode(['error'=>'bad api']); exit;
}

/* ---------------------------------------------------- LOGIN PAGE ------- */
if (!$authed) { ?><!doctype html><html><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1"><title>SMS Portal — Sign in</title>
<style>
 body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:16px;box-sizing:border-box;background:#0b0f17;color:#e5e7eb;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif}
 form{background:#111827;padding:28px;border-radius:14px;width:340px;max-width:100%;box-sizing:border-box;box-shadow:0 10px 40px rgba(0,0,0,.5)}
 h1{font-size:19px;margin:0 0 18px;font-weight:600}
 input{width:100%;box-sizing:border-box;margin:7px 0;padding:13px 12px;border-radius:9px;border:1px solid #273449;background:#0b0f17;color:#e5e7eb;font-size:16px}
 button{width:100%;margin-top:12px;padding:13px;border:0;border-radius:9px;background:#2563eb;color:#fff;font-size:16px;font-weight:600;cursor:pointer}
 .err{color:#f87171;font-size:13px;margin-top:8px}
</style></head><body>
<form method="post"><h1>📱 SMS Portal</h1>
 <input name="u" placeholder="Username" autocomplete="username" autocapitalize="none" autocorrect="off" spellcheck="false" autofocus>
 <input name="p" type="password" placeholder="Password" autocomplete="current-password">
 <button name="login" value="1">Sign in</button>
 <?php if(!empty($login_err)) echo '<div class="err">'.htmlspecialchars($login_err).'</div>'; ?>
</form></body></html><?php exit; }

/* ---------------------------------------------------- MAIN APP (UI) ---- */
$DIDS = dids();
?><!doctype html><html><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1"><title>SMS Portal</title>
<style>
 :root{--bg:#0b0f17;--panel:#111827;--panel2:#0f1522;--line:#1f2a3b;--txt:#e5e7eb;--mut:#8b97a8;--blue:#2563eb;--green:#16a34a;--in:#1f2937;--out:#2563eb}
 *{box-sizing:border-box}
 body{margin:0;height:100vh;display:flex;background:var(--bg);color:var(--txt);font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;overflow:hidden}
 #side{width:330px;min-width:330px;border-right:1px solid var(--line);display:flex;flex-direction:column;background:var(--panel2)}
 #side header{padding:13px 15px;border-bottom:1px solid var(--line);display:flex;align-items:center;gap:8px}
 #side header b{font-size:15px;flex:1}
 #side header a,#side header button{background:#1b2740;border:0;color:var(--txt);border-radius:8px;padding:7px 10px;font-size:12px;cursor:pointer;text-decoration:none}
 #newBtn{background:var(--blue)!important}
 #live{display:inline-block;width:8px;height:8px;border-radius:50%;background:#22c55e;margin-left:4px;vertical-align:middle;box-shadow:0 0 0 0 rgba(34,197,94,.7);animation:pulse 2s infinite}
 #live.stale{background:#ef4444;animation:none}
 @keyframes pulse{0%{box-shadow:0 0 0 0 rgba(34,197,94,.6)}70%{box-shadow:0 0 0 6px rgba(34,197,94,0)}100%{box-shadow:0 0 0 0 rgba(34,197,94,0)}}
 #lineBar{padding:10px 15px;border-bottom:1px solid var(--line);display:flex;align-items:center;gap:8px;background:#0c1322}
 #lineBar label{font-size:11px;color:var(--mut);text-transform:uppercase;letter-spacing:.04em}
 #lineSel{flex:1;background:var(--bg);color:var(--txt);border:1px solid var(--line);border-radius:8px;padding:8px 10px;font-size:13px}
 #searchBar{padding:8px 12px;border-bottom:1px solid var(--line);display:flex;gap:6px;align-items:center;background:#0c1322}
 #searchBar input{flex:1;background:var(--bg);color:var(--txt);border:1px solid var(--line);border-radius:8px;padding:9px 11px;font-size:14px}
 #searchBar button{background:#1b2740;border:0;color:var(--txt);border-radius:8px;padding:8px 10px;cursor:pointer}
 #threads{flex:1;overflow-y:auto}
 .sec{padding:9px 14px 4px;font-size:10px;text-transform:uppercase;letter-spacing:.06em;color:var(--mut);background:#0c1322;position:sticky;top:0}
 .snip{font-size:12px;color:var(--mut);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
 mark{background:#fde68a;color:#111;border-radius:2px;padding:0 1px}
 .thread{padding:10px 14px;border-bottom:1px solid var(--line);cursor:pointer;display:flex;gap:10px;align-items:center}
 .thread .tinfo{flex:1;min-width:0;display:flex;flex-direction:column;gap:3px}
 .thread:hover{background:#13203a}
 .thread.active{background:#17263f}
 .thread .top{display:flex;justify-content:space-between;align-items:baseline;gap:8px}
 .thread .num{font-weight:600;font-size:14px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
 .thread .time{font-size:11px;color:var(--mut);white-space:nowrap}
 .thread .prev{font-size:12.5px;color:var(--mut);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
 .thread .tag{font-size:10px;color:#9db4d8;background:#17263f;border:1px solid #24364f;border-radius:6px;padding:1px 6px;margin-top:3px;align-self:flex-start}
 .badge{background:var(--green);color:#fff;border-radius:11px;font-size:11px;padding:1px 7px;margin-left:6px}
 #main{flex:1;display:flex;flex-direction:column;min-width:0}
 #conhead{padding:12px 18px;border-bottom:1px solid var(--line);display:flex;align-items:center;gap:10px;background:var(--panel)}
 #conhead .num{font-weight:600;font-size:15px}
 #conhead .sub{font-size:12px;color:var(--mut)}
 #msgs{flex:1;overflow-y:auto;padding:18px;display:flex;flex-direction:column;gap:8px}
 .bubble{max-width:72%;padding:9px 13px;border-radius:15px;font-size:14px;line-height:1.35;word-wrap:break-word;white-space:pre-wrap}
 .bubble .m{font-size:10.5px;color:rgba(255,255,255,.55);margin-top:4px;text-align:right}
 .in{align-self:flex-start;background:var(--in);border-bottom-left-radius:4px}
 .out{align-self:flex-end;background:var(--out);border-bottom-right-radius:4px}
 .out.failed{background:#7f1d1d}
 #conv{position:relative}
 #composer{border-top:1px solid var(--line);padding:8px 14px 12px;background:var(--panel)}
 #ctbar{display:flex;align-items:center;gap:4px;margin-bottom:6px}
 #ctbar button{background:none;border:0;font-size:17px;cursor:pointer;padding:3px 5px;border-radius:7px;line-height:1}
 #ctbar button:hover{background:#1b2740}
 #sigToggle{display:flex;align-items:center;gap:4px;font-size:12px;color:var(--mut);cursor:pointer;user-select:none;margin-left:4px}
 #counter{margin-left:auto;font-size:11px;color:var(--mut)}
 #counter.warn{color:#fbbf24}
 #cbrow{display:flex;gap:10px}
 #cbrow textarea{flex:1;resize:none;height:44px;max-height:120px;padding:11px 13px;border-radius:12px;border:1px solid var(--line);background:var(--bg);color:var(--txt);font-size:14px;font-family:inherit}
 #cbrow button{background:var(--blue);border:0;color:#fff;border-radius:12px;padding:0 20px;font-size:14px;font-weight:600;cursor:pointer}
 #cbrow button:disabled{opacity:.5;cursor:default}
 .pop{display:none;position:absolute;left:14px;right:14px;bottom:96px;background:var(--panel);border:1px solid var(--line);border-radius:12px;padding:10px;box-shadow:0 8px 30px rgba(0,0,0,.5);z-index:15;max-height:42vh;overflow-y:auto}
 .pop.open{display:block}
 #emojiPanel.open{display:flex}
 .pmut{color:var(--mut);font-size:13px;padding:4px 2px}
 #emojiPanel{flex-wrap:wrap;gap:3px}
 #emojiPanel span{font-size:22px;cursor:pointer;padding:3px;border-radius:7px}
 #emojiPanel span:hover{background:#1b2740}
 .poph{font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:var(--mut);margin-bottom:8px}
 .tplitem{display:flex;gap:8px;align-items:flex-start;padding:7px 2px;border-bottom:1px solid var(--line)}
 .tplitem .tt{flex:1;font-size:13px;cursor:pointer;white-space:pre-wrap;word-break:break-word}
 .tplitem button{background:#1b2740;border:0;color:var(--txt);border-radius:6px;padding:4px 8px;font-size:12px;cursor:pointer}
 .tplitem button.del{background:#7f1d1d;color:#fff}
 .tpladd{display:flex;gap:8px;margin-top:8px}
 .tpladd input{flex:1;padding:8px 10px;border-radius:8px;border:1px solid var(--line);background:var(--bg);color:var(--txt);font-size:13px}
 .tpladd button,.popr button{border:0;border-radius:8px;padding:8px 12px;font-size:13px;font-weight:600;cursor:pointer}
 .pri{background:var(--blue);color:#fff} .gh{background:#1b2740;color:var(--txt)}
 #schedPanel input{width:100%;box-sizing:border-box;padding:9px 11px;border-radius:9px;border:1px solid var(--line);background:var(--bg);color:var(--txt);font-size:14px;margin-bottom:10px}
 .popr{display:flex;gap:8px;justify-content:flex-end}
 .av{width:34px;height:34px;border-radius:50%;flex:none;display:flex;align-items:center;justify-content:center;font-size:13px;font-weight:700;color:#fff}
 .empty{flex:1;display:flex;align-items:center;justify-content:center;color:var(--mut);font-size:14px;text-align:center;padding:20px}
 #toast{position:fixed;bottom:18px;left:50%;transform:translateX(-50%);background:#1e293b;border:1px solid var(--line);padding:10px 16px;border-radius:10px;font-size:13px;opacity:0;transition:.25s;pointer-events:none;z-index:20}
 #toast.show{opacity:1}
 #newModal{position:fixed;inset:0;background:rgba(0,0,0,.55);display:none;align-items:center;justify-content:center;z-index:30}
 #newModal .card{background:var(--panel);border:1px solid var(--line);border-radius:14px;padding:22px;width:330px;max-width:90vw}
 #newModal h3{margin:0 0 16px;font-size:16px}
 #newModal label{display:block;font-size:11px;color:var(--mut);text-transform:uppercase;letter-spacing:.04em;margin:0 0 6px}
 #newModal select,#newModal input{width:100%;box-sizing:border-box;padding:10px 12px;border-radius:9px;border:1px solid var(--line);background:var(--bg);color:var(--txt);font-size:14px;margin-bottom:14px}
 #newModal .row{display:flex;gap:10px;justify-content:flex-end}
 #newModal .row button{padding:9px 16px;border:0;border-radius:9px;font-size:14px;font-weight:600;cursor:pointer}
 #newCancel{background:#1b2740;color:var(--txt)}
 #newStart{background:var(--blue);color:#fff}
 #newNum,#newPick{margin-bottom:10px}
 /* header contact button */
 #conhead .chname{min-width:0}
 .headbtn{margin-left:auto;flex:none;background:#1b2740;border:0;color:var(--txt);border-radius:9px;padding:8px 12px;font-size:13px;font-weight:600;cursor:pointer;white-space:nowrap}
 .headbtn:hover{background:#243356}
 /* group-send modal (reuses newModal look) */
 #gsModal{position:fixed;inset:0;background:rgba(0,0,0,.55);display:none;align-items:center;justify-content:center;z-index:31}
 #gsModal .card{background:var(--panel);border:1px solid var(--line);border-radius:14px;padding:22px;width:360px;max-width:92vw}
 #gsModal h3{margin:0 0 16px;font-size:16px;display:flex;align-items:center;gap:8px}
 #gsModal h3 .x{margin-left:auto;cursor:pointer;color:var(--mut);background:none;border:0;font-size:18px}
 #gsModal label{display:block;font-size:11px;color:var(--mut);text-transform:uppercase;letter-spacing:.04em;margin:0 0 6px}
 #gsModal select,#gsModal textarea{width:100%;box-sizing:border-box;padding:10px 12px;border-radius:9px;border:1px solid var(--line);background:var(--bg);color:var(--txt);font-size:14px;margin-bottom:12px}
 #gsModal .gsmut{font-size:12px;color:var(--mut);margin:-4px 0 12px}
 #gsModal .row{display:flex;gap:10px;justify-content:flex-end}
 #gsModal .row button{padding:9px 16px;border:0;border-radius:9px;font-size:14px;font-weight:600;cursor:pointer}
 #gsCancel{background:#1b2740;color:var(--txt)} #gsSend{background:var(--blue);color:#fff}
 /* rules & settings modal */
 #rModal{position:fixed;inset:0;background:rgba(0,0,0,.55);display:none;align-items:center;justify-content:center;z-index:31}
 #rModal .card{background:var(--panel);border:1px solid var(--line);border-radius:14px;padding:18px;width:470px;max-width:94vw;max-height:88vh;display:flex;flex-direction:column;overflow-y:auto}
 #rModal h3{margin:0 0 12px;font-size:16px;display:flex;align-items:center;gap:8px}
 #rModal h3 .x{margin-left:auto;cursor:pointer;color:var(--mut);background:none;border:0;font-size:18px}
 #rModal label{display:block;font-size:11px;color:var(--mut);text-transform:uppercase;letter-spacing:.04em;margin:10px 0 6px}
 #rModal input,#rModal select{width:100%;box-sizing:border-box;padding:9px 11px;border-radius:9px;border:1px solid var(--line);background:var(--bg);color:var(--txt);font-size:14px}
 #rModal .chk{display:flex;align-items:center;gap:8px;text-transform:none;letter-spacing:0;font-size:13px;color:var(--txt)}
 #rModal .chk input{width:auto}
 .rtabs{display:flex;gap:6px;margin-bottom:12px}
 .rtab{flex:1;background:#1b2740;border:0;color:var(--mut);border-radius:9px;padding:9px;font-size:13px;font-weight:600;cursor:pointer}
 .rtab.on{background:var(--blue);color:#fff}
 .rmut{font-size:12px;color:var(--mut);margin:0 0 12px;line-height:1.5}
 .rcond{display:flex;gap:8px} .rcond select{flex:1} .rcond input{flex:1}
 .srow{display:flex;gap:10px} .srow>div{flex:1}
 #rModal .erow{display:flex;gap:10px;justify-content:flex-end;margin-top:16px}
 #rModal .erow button{padding:9px 14px;border:0;border-radius:9px;font-size:13px;font-weight:600;cursor:pointer;background:#1b2740;color:var(--txt)}
 #rModal .erow button.pri{background:var(--blue);color:#fff} #rModal .erow button.del{background:#7f1d1d;color:#fff}
 .rrow{display:flex;gap:10px;align-items:center;padding:10px 2px;border-bottom:1px solid var(--line)}
 .rrow .rinfo{flex:1;min-width:0} .rrow .rn{font-weight:600;font-size:14px} .rrow .rd{font-size:12px;color:var(--mut);margin-top:2px}
 .rrow .rtog{width:38px;height:22px;border-radius:11px;border:0;cursor:pointer;background:#39415a;position:relative;flex:none}
 .rrow .rtog.on{background:var(--blue)} .rrow .rtog::after{content:"";position:absolute;top:2px;left:2px;width:18px;height:18px;border-radius:50%;background:#fff;transition:left .15s} .rrow .rtog.on::after{left:18px}
 .rrow .redit{background:#1b2740;border:0;color:var(--txt);border-radius:7px;padding:6px 10px;font-size:12px;cursor:pointer;flex:none}
 .hookref{margin-top:14px;padding:12px;background:var(--bg);border:1px solid var(--line);border-radius:10px;font-size:12px;color:var(--mut);line-height:1.6}
 .hookref code{background:#1b2740;color:var(--txt);padding:2px 6px;border-radius:5px;font-size:11px;word-break:break-all}
 .hookref b{color:var(--txt)}
 /* contacts modal */
 #cModal{position:fixed;inset:0;background:rgba(0,0,0,.55);display:none;align-items:center;justify-content:center;z-index:30}
 #cModal .card{background:var(--panel);border:1px solid var(--line);border-radius:14px;padding:18px;width:480px;max-width:94vw;max-height:88vh;display:flex;flex-direction:column}
 #cModal h3{margin:0 0 12px;font-size:16px;display:flex;align-items:center;gap:8px}
 #cModal h3 .x{margin-left:auto;cursor:pointer;color:var(--mut);background:none;border:0;font-size:18px}
 #cListView,#cEditView{display:flex;flex-direction:column;min-height:0;flex:1}
 .ctools{display:flex;gap:8px;margin-bottom:8px}
 .ctools #cSearch{flex:1;padding:9px 11px;border-radius:9px;border:1px solid var(--line);background:var(--bg);color:var(--txt);font-size:14px}
 .ctools #cGroup{border-radius:9px;border:1px solid var(--line);background:var(--bg);color:var(--txt);font-size:13px;padding:0 8px}
 .ctools2{display:flex;gap:8px;margin-bottom:10px}
 #cModal button.pri{background:var(--blue);color:#fff}
 #cModal button.ghost{background:#1b2740;color:var(--txt)}
 #cModal button.del{background:#7f1d1d;color:#fff}
 .ctools2 button{border:0;border-radius:9px;padding:9px 12px;font-size:13px;font-weight:600;cursor:pointer;background:#1b2740;color:var(--txt)}
 #cList{overflow-y:auto;flex:1;border-top:1px solid var(--line)}
 .crow{display:flex;align-items:center;gap:10px;padding:10px 4px;border-bottom:1px solid var(--line)}
 .crow .star{cursor:pointer;background:none;border:0;font-size:15px;line-height:1;padding:0;color:#64748b}
 .crow .star.on{color:#fbbf24}
 .crow .ci{flex:1;min-width:0;cursor:pointer}
 .crow .cn{font-weight:600;font-size:14px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
 .crow .cnum{font-size:12px;color:var(--mut);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
 .crow .go{background:var(--blue);border:0;color:#fff;border-radius:7px;padding:6px 10px;font-size:12px;cursor:pointer}
 .cimp{margin-top:10px;border-top:1px solid var(--line);padding-top:10px}
 .cimp summary{cursor:pointer;color:var(--mut);font-size:13px}
 .cimp textarea{width:100%;height:80px;margin-top:8px;border-radius:9px;border:1px solid var(--line);background:var(--bg);color:var(--txt);font-size:13px;padding:9px;font-family:inherit}
 .cimp .irow{display:flex;gap:8px;align-items:center;margin-top:8px;flex-wrap:wrap}
 .cimp button{background:var(--green);border:0;color:#fff;border-radius:9px;padding:8px 14px;font-size:13px;font-weight:600;cursor:pointer}
 .cedit{overflow-y:auto;flex:1;padding-right:4px}
 .cedit label{display:block;font-size:11px;color:var(--mut);text-transform:uppercase;letter-spacing:.04em;margin:10px 0 5px}
 .cedit label.chk{display:flex;align-items:center;gap:8px;text-transform:none;font-size:14px;color:var(--txt);cursor:pointer}
 .cedit input,.cedit textarea{width:100%;box-sizing:border-box;padding:10px 12px;border-radius:9px;border:1px solid var(--line);background:var(--bg);color:var(--txt);font-size:14px;font-family:inherit}
 .cedit textarea{height:64px;resize:vertical}
 .numrow{display:flex;gap:6px;margin-bottom:6px}
 .numrow .nnum{flex:1}
 .numrow .nlabel{width:96px}
 .numrow .nx{width:38px;background:#1b2740;border:0;color:var(--txt);border-radius:9px;cursor:pointer}
 #eAddNum{margin-top:2px;border:0;border-radius:9px;padding:7px 12px;font-size:13px;cursor:pointer}
 .erow{display:flex;gap:8px;justify-content:flex-end;align-items:center;margin-top:14px;padding-top:12px;border-top:1px solid var(--line)}
 .erow button{border:0;border-radius:9px;padding:9px 16px;font-size:14px;font-weight:600;cursor:pointer;background:#1b2740;color:var(--txt)}
 @media(max-width:720px){
   #side{width:100%;min-width:0} body.viewing #side{display:none} body:not(.viewing) #main{display:none}
   #newModal .card,#cModal .card{width:100%;max-width:100%;height:100%;max-height:100%;border-radius:0}
   #cModal,#newModal{align-items:stretch;justify-content:stretch}
 }
</style></head><body>
 <div id="side">
  <header><b>📱 SMS Portal <span id="live" title="Live — updates automatically"></span></b><button id="contactsBtn" title="Contacts">👤</button><button id="rulesBtn" title="Rules &amp; settings">⚙</button><button id="newBtn" title="New message">✎ New</button><a href="?logout=1" title="Sign out">⎋</a></header>
  <div id="lineBar"><label>Line</label>
    <select id="lineSel">
      <option value="*">All lines</option>
      <?php foreach($DIDS as $d){
        $lbl=$d['label'].($d['number']!==''?'  ('.$d['number'].')':'');
        echo '<option value="'.htmlspecialchars($d['port']).'">'.htmlspecialchars($lbl).'</option>';
      } ?>
    </select>
  </div>
  <div id="searchBar">
    <input id="search" placeholder="🔍 Search people, numbers, messages…" autocomplete="off" autocapitalize="none">
    <button id="searchClear" title="Clear" style="display:none">✕</button>
  </div>
  <div id="threads"></div>
 </div>
 <div id="main">
  <div class="empty" id="emptyPane">Pick a line, then a conversation — or ✎ New to text someone.</div>
  <div id="conv" style="display:none;flex:1;flex-direction:column;min-height:0">
   <div id="conhead"><button id="backBtn" style="display:none;background:#1b2740;border:0;color:#fff;border-radius:8px;padding:7px 10px;cursor:pointer">‹</button>
     <div class="av" id="convAv"></div>
     <div class="chname" id="convNameWrap"><div class="num" id="convNum"></div><div class="sub" id="convSub"></div></div>
     <button id="convContactBtn" class="headbtn" title="Add or edit this contact">＋ Contact</button></div>
   <div id="msgs"></div>
   <div id="emojiPanel" class="pop"></div>
   <div id="tplPanel" class="pop"></div>
   <div id="schedPanel" class="pop">
     <div class="poph">Schedule message</div>
     <input type="datetime-local" id="schedWhen">
     <div class="popr"><button id="schedCancelBtn" class="gh">Cancel</button><button id="schedGo" class="pri">Schedule</button></div>
   </div>
   <div id="composer">
     <div id="ctbar">
       <button id="emojiBtn" title="Emoji">😊</button>
       <button id="tplBtn" title="Templates / canned replies">📋</button>
       <button id="schedBtn" title="Schedule for later">🕐</button>
       <label id="sigToggle" title="Append your signature"><input type="checkbox" id="sigChk"> ✍ sig</label>
       <span id="counter"></span>
     </div>
     <div id="cbrow"><textarea id="box" placeholder="Type a message…" rows="1"></textarea><button id="sendBtn">Send</button></div>
   </div>
  </div>
 </div>
 <div id="toast"></div>
 <div id="newModal"><div class="card">
   <h3>New message</h3>
   <div id="newLineWrap"><label>From line</label><select id="newLine"></select></div>
   <label>Contact</label><select id="newPick"><option value="">— type a number, or pick a contact —</option></select>
   <label>To</label><input id="newNum" placeholder="Phone number, e.g. +968…" inputmode="tel" autocomplete="off">
   <div class="row"><button id="newCancel">Cancel</button><button id="newStart">Start</button></div>
 </div></div>
 <div id="cModal"><div class="card">
   <h3>👤 Contacts <button class="x" id="cClose">✕</button></h3>
   <div id="cListView">
     <div class="ctools">
       <input id="cSearch" placeholder="Search name or number…">
       <select id="cGroup"><option value="">All groups</option></select>
     </div>
     <div class="ctools2">
       <button id="cNewBtn" class="pri">＋ New contact</button>
       <button id="cMsgList" title="Send a message to everyone in the selected list">✉ Message list</button>
       <button id="cExpV">⇩ vCard</button>
       <button id="cExpC">⇩ CSV</button>
     </div>
     <div id="cList"></div>
     <details class="cimp">
       <summary>Import (CSV or phone vCard)</summary>
       <textarea id="cImpText" placeholder="CSV: one per line  name,+968xxxxxxx   — or paste a .vcf export."></textarea>
       <div class="irow"><input type="file" id="cImpFile" accept=".csv,.vcf,.txt,text/csv,text/vcard"><button id="cImpBtn">Import</button></div>
     </details>
   </div>
   <div id="cEditView" style="display:none">
     <div class="cedit">
       <label>Name</label><input id="eName" placeholder="Full name">
       <label>Company</label><input id="eCompany" placeholder="Company (optional)">
       <label>Email</label><input id="eEmail" placeholder="Email (optional)" inputmode="email">
       <label>Group</label><input id="eGroup" placeholder="e.g. Family, Work" list="groupList"><datalist id="groupList"></datalist>
       <label>Numbers</label><div id="eNums"></div><button id="eAddNum" class="ghost">＋ Add number</button>
       <label>Note</label><textarea id="eNote" placeholder="Note (optional)"></textarea>
       <label class="chk"><input type="checkbox" id="eFav"> ⭐ Favorite</label>
     </div>
     <div class="erow">
       <button id="eDelete" class="del" style="margin-right:auto">Delete</button>
       <button id="eCancel">Cancel</button><button id="eSave" class="pri">Save</button>
     </div>
   </div>
 </div></div>
 <div id="gsModal"><div class="card">
   <h3>✉ Message a list <button class="x" id="gsClose">✕</button></h3>
   <label>List</label><select id="gsGroup"></select>
   <div id="gsLineWrap"><label>From line</label><select id="gsLine"></select></div>
   <div id="gsCount" class="gsmut"></div>
   <label>Message</label><textarea id="gsText" placeholder="Type a message to send to everyone in this list…" rows="3"></textarea>
   <div id="gsSeg" class="gsmut"></div>
   <div class="row"><button id="gsCancel">Cancel</button><button id="gsSend" class="pri">Send to list</button></div>
 </div></div>
 <div id="rModal"><div class="card">
   <h3>⚙ Rules &amp; Settings <button class="x" id="rClose">✕</button></h3>
   <div class="rtabs"><button class="rtab on" data-tab="rules">Rules</button><button class="rtab" data-tab="smtp">Email (SMTP)</button><button class="rtab" data-tab="hooks">Webhooks (n8n)</button></div>

   <div id="rTabRules">
     <p class="rmut">When a text comes in, matching rules run automatically — forward it to an email or to another number.</p>
     <div id="rList"></div>
     <button id="rNewBtn" class="pri" style="margin-top:10px">＋ New rule</button>
     <div id="rEdit" style="display:none;margin-top:12px;border-top:1px solid var(--line);padding-top:14px">
       <label>Rule name</label><input id="rName" placeholder="e.g. Forward bank codes to email">
       <label>On line</label><select id="rPort"></select>
       <label>When an inbound text…</label>
       <div class="rcond">
         <select id="rMatch"><option value="all">matches any message</option><option value="from">is from a number</option><option value="contains">contains text</option><option value="starts">starts with text</option></select>
         <input id="rValue" placeholder="value" style="display:none">
       </div>
       <label>Then</label>
       <div class="rcond">
         <select id="rAction"><option value="email">Forward to email</option><option value="forward">Forward to another number</option></select>
         <input id="rTarget" placeholder="name@example.com">
       </div>
       <label class="chk"><input type="checkbox" id="rEnabled" checked> Enabled</label>
       <div class="erow"><button id="rDelete" class="del" style="margin-right:auto;display:none">Delete</button><button id="rCancel">Cancel</button><button id="rSave" class="pri">Save rule</button></div>
     </div>
   </div>

   <div id="rTabSmtp" style="display:none">
     <p class="rmut">Outgoing mail server used by “Forward to email” rules.</p>
     <label>SMTP host</label><input id="smHost" placeholder="smtp.gmail.com">
     <div class="srow"><div><label>Port</label><input id="smPort" inputmode="numeric" placeholder="587"></div>
       <div><label>Security</label><select id="smSecure"><option value="tls">STARTTLS (587)</option><option value="ssl">SSL/TLS (465)</option><option value="none">None</option></select></div></div>
     <label>Username</label><input id="smUser" placeholder="you@example.com" autocomplete="off">
     <label>Password</label><input id="smPass" type="password" placeholder="••••••••" autocomplete="new-password">
     <label>From address</label><input id="smFrom" placeholder="you@example.com">
     <label>From name</label><input id="smFromName" placeholder="SMS Portal">
     <div class="erow" style="flex-wrap:wrap;gap:8px">
       <input id="smTestTo" placeholder="send test to…" style="flex:1;min-width:150px;margin:0">
       <button id="smTest">Send test</button><button id="smSave" class="pri">Save settings</button>
     </div>
   </div>

   <div id="rTabHooks" style="display:none">
     <p class="rmut">Push every message to n8n (or any URL) as JSON, and let n8n send texts back — for advanced automation beyond the built-in rules.</p>
     <label>Incoming webhook URL <span class="rmut" style="text-transform:none">— POSTed on every received SMS</span></label>
     <div class="rcond"><input id="hkIn" placeholder="https://n8n.example.com/webhook/sms-in"><button id="hkTestIn" class="redit" style="padding:9px 12px">Test</button></div>
     <label>Outgoing webhook URL <span class="rmut" style="text-transform:none">— POSTed on every sent SMS</span></label>
     <div class="rcond"><input id="hkOut" placeholder="https://n8n.example.com/webhook/sms-out"><button id="hkTestOut" class="redit" style="padding:9px 12px">Test</button></div>
     <label>Shared token <span class="rmut" style="text-transform:none">— sent as X-Webhook-Token, and required for n8n to send</span></label>
     <input id="hkToken" placeholder="a long random string">
     <div class="erow"><button id="hkSave" class="pri">Save webhooks</button></div>
     <div class="hookref" id="hookRef"></div>
   </div>
 </div></div>
<script>
const DIDS = <?php echo json_encode(array_values($DIDS)); ?>;
const $ = s => document.querySelector(s);
let current = null;        // {number, port}
let lineFilter = DIDS.length ? DIDS[0].port : '*';  // selected line (port) or '*'
let lastMaxId = 0;
let searchActive = false;
let CONTACTS = [];         // [{id,name,company,email,note,group,favorite,numbers:[{number,label}]}]
let CGROUPS = [];
let CMAP = {};             // normalized number -> display name

function normNum(n){n=String(n==null?'':n).trim();const plus=n[0]==='+'?'+':'';return plus+n.replace(/[^0-9]/g,'');}
function nameFor(num){const k=normNum(num);return (CMAP[k]&&CMAP[k].length)?CMAP[k]:(num||'(unknown)');}
function hasName(num){const k=normNum(num);return !!(CMAP[k]&&CMAP[k].length);}
function contactByNumber(num){const k=normNum(num);for(const c of CONTACTS){for(const n of (c.numbers||[]))if(normNum(n.number)===k)return c;}return null;}
async function loadContacts(){
 try{const r=await fetch('?api=contacts');if(!r.ok)return;const j=await r.json();
  CONTACTS=j.contacts||[]; CGROUPS=j.groups||[]; CMAP={};
  for(const c of CONTACTS){ const nm=c.name||c.company||''; for(const n of (c.numbers||[])) if(n.number) CMAP[normNum(n.number)]=nm; }
  buildContactPicker();
 }catch(e){}
}
function toast(t){const e=$('#toast');e.textContent=t;e.classList.add('show');setTimeout(()=>e.classList.remove('show'),2600);}
function fmt(ts){if(!ts)return'';const d=new Date(ts*1000),n=new Date();const s=d.toDateString()===n.toDateString();
 return s?d.toLocaleTimeString([],{hour:'2-digit',minute:'2-digit'}):d.toLocaleDateString([],{month:'short',day:'numeric'})+' '+d.toLocaleTimeString([],{hour:'2-digit',minute:'2-digit'});}
function esc(s){const d=document.createElement('div');d.textContent=s;return d.innerHTML;}
function portLabel(p){const x=DIDS.find(d=>d.port===String(p));return x?x.label:('Port '+p);}
// ---- avatars ----
function initials(s){s=(s||'').trim();if(!s)return'#';const p=s.split(/\s+/);let a=(p[0]||'')[0]||'';let b=p.length>1?(p[p.length-1][0]||''):'';const r=(a+b).toUpperCase();return r||(s[0]||'#').toUpperCase();}
function avColor(key){key=String(key||'');let h=0;for(let i=0;i<key.length;i++)h=(h*31+key.charCodeAt(i))%360;return 'hsl('+h+',42%,46%)';}
function avatarHtml(name,number){const isNum=/^\+?[\d ()\-]+$/.test(String(name||''));const ini=isNum?'#':initials(name);return `<div class="av" style="background:${avColor(number||name)}">${esc(ini)}</div>`;}
// ---- signature ----
function sigText(){try{return localStorage.getItem('sms_sig')||'';}catch(_){return '';}}
function sigOn(){try{return localStorage.getItem('sms_sig_on')==='1';}catch(_){return false;}}
function applySig(t){const s=sigText();return (sigOn()&&s)?(t+'\n'+s):t;}
// ---- SMS segment counter ----
function smsCount(t){const ucs=/[^\x00-\x7F]/.test(t);const per=ucs?70:160,pm=ucs?67:153;const len=[...t].length;const seg=len===0?0:(len<=per?1:Math.ceil(len/pm));return {len,seg,ucs};}
function updateCounter(){const t=$('#box').value;const c=smsCount(t);const el=$('#counter');if(!el)return;el.textContent=t?(c.len+' · '+c.seg+' SMS'+(c.ucs?' (unicode)':'')):'';el.classList.toggle('warn',c.seg>1);}
function insertAtCursor(ta,text){const s=ta.selectionStart??ta.value.length,e=ta.selectionEnd??ta.value.length;ta.value=ta.value.slice(0,s)+text+ta.value.slice(e);ta.selectionStart=ta.selectionEnd=s+text.length;ta.focus();updateCounter();ta.style.height='44px';ta.style.height=Math.min(ta.scrollHeight,120)+'px';}
function hidePops(){for(const id of ['emojiPanel','tplPanel','schedPanel']){const p=$('#'+id);if(p)p.classList.remove('open');}}

async function loadThreads(){
 if(searchActive) return;   // don't clobber search results
 const r=await fetch('?api=threads');if(r.status===401){location='?';return;}
 const j=await r.json();lastMaxId=Math.max(lastMaxId,j.maxid||0);
 const box=$('#threads');box.innerHTML='';
 const list=j.threads.filter(t=>lineFilter==='*'||String(t.port)===String(lineFilter));
 if(!list.length){box.innerHTML='<div class="empty" style="padding:30px">No messages on this line yet.</div>';return;}
 for(const t of list){
  const d=document.createElement('div');
  d.className='thread'+(current&&t.number===current.number&&String(t.port)===String(current.port)?' active':'');
  d.onclick=()=>openThread(t.number,t.port);
  const pfx=t.dir==='out'?'You: ':'';
  const tag=lineFilter==='*'?`<span class="tag">${esc(t.did)}</span>`:'';
  const title=nameFor(t.number);
  const subNum=hasName(t.number)?` <span style="color:var(--mut);font-weight:400;font-size:12px">${esc(t.number)}</span>`:'';
  d.innerHTML=`${avatarHtml(title,t.number)}<div class="tinfo"><div class="top"><span class="num">${esc(title)}${subNum}</span><span class="time">${fmt(t.ts)}</span></div>
   <div class="prev">${esc(pfx)}${esc(t.last||'')}${t.unread?`<span class="badge">${t.unread}</span>`:''}</div>${tag}</div>`;
  box.appendChild(d);
 }
}

function refreshConvHeader(){
 if(!current)return;const num=current.number;
 $('#convNum').textContent=nameFor(num);
 $('#convSub').textContent=(hasName(num)?num+' · ':'')+'via '+portLabel(current.port);
 const ca=$('#convAv');if(ca){ca.style.background=avColor(num);ca.textContent=(/^\+?[\d ()\-]+$/.test(nameFor(num)))?'#':initials(nameFor(num));}
 const btn=$('#convContactBtn');if(btn)btn.textContent=hasName(num)?'✎ Contact':'＋ Contact';
}
async function openThread(num,port){
 current={number:num,port:String(port)};document.body.classList.add('viewing');
 $('#emptyPane').style.display='none';$('#conv').style.display='flex';
 refreshConvHeader();
 $('#backBtn').style.display=window.innerWidth<=720?'block':'none';
 const r=await fetch('?api=thread&number='+encodeURIComponent(num)+'&port='+encodeURIComponent(port));
 const j=await r.json();renderMsgs(j.messages);loadThreads();
}
function renderMsgs(msgs){const m=$('#msgs');m.innerHTML='';for(const x of msgs){m.appendChild(bubble(x));if(x.id>lastMaxId)lastMaxId=x.id;}m.scrollTop=m.scrollHeight;}
function bubble(x){
 const b=document.createElement('div');
 b.className='bubble '+(x.dir==='out'?('out'+(x.status==='failed'?' failed':'')):'in');
 b.dataset.id=x.id;
 const meta=x.dir==='out'?fmt(x.ts)+(x.status==='failed'?' · failed':(x.status==='sent'?' · sent':'')):fmt(x.ts);
 b.innerHTML=esc(x.content)+`<div class="m">${esc(meta)}</div>`;return b;
}
async function send(){
 const box=$('#box');const raw=box.value.trim();if(!raw||!current)return;
 const text=applySig(raw);
 $('#sendBtn').disabled=true;
 const fd=new FormData();fd.append('number',current.number);fd.append('content',text);fd.append('port',current.port);
 try{
  const r=await fetch('?api=send',{method:'POST',body:fd});const j=await r.json();
  box.value='';box.style.height='44px';updateCounter();
  $('#msgs').appendChild(bubble({id:j.id,dir:'out',content:text,ts:j.ts,status:j.ok?'sent':'failed'}));
  $('#msgs').scrollTop=$('#msgs').scrollHeight;if(j.id>lastMaxId)lastMaxId=j.id;
  if(!j.ok)toast('Send failed: '+(j.error||'gateway error'));
  loadThreads();
 }catch(e){toast('Network error');}
 $('#sendBtn').disabled=false;box.focus();
}
async function poll(){
 try{
  const r=await fetch('?api=poll&after='+lastMaxId);if(r.status===401)return;
  const j=await r.json();
  const lv=$('#live'); if(lv) lv.classList.remove('stale');
  if(j.messages&&j.messages.length){
   let newIn=false;
   for(const x of j.messages){
    if(x.id>lastMaxId)lastMaxId=x.id;
    if(current&&x.number===current.number&&String(x.port)===String(current.port)){
     if(!$('#msgs').querySelector('[data-id="'+x.id+'"]')){$('#msgs').appendChild(bubble(x));$('#msgs').scrollTop=$('#msgs').scrollHeight;}
     if(x.dir==='in')fetch('?api=thread&number='+encodeURIComponent(current.number)+'&port='+encodeURIComponent(current.port));
    }
    if(x.dir==='in'){newIn=true;notify(x);}
   }
   if(newIn)toast('New message received');
  }
  loadThreads();   // always refresh the list (order, statuses, names)
 }catch(e){ const lv=$('#live'); if(lv) lv.classList.add('stale'); }
}
$('#lineSel').onchange=function(){lineFilter=this.value;current=null;$('#conv').style.display='none';$('#emptyPane').style.display='flex';loadThreads();};
// build the "From line" dropdown inside the New-message modal
(function(){
 const sel=$('#newLine'); sel.innerHTML='';
 for(const d of DIDS){const o=document.createElement('option');o.value=d.port;
   o.textContent=d.label+(d.number?('  ('+d.number+')'):'');sel.appendChild(o);}
 $('#newLineWrap').style.display = DIDS.length>1 ? 'block':'none'; // hide if only one line
})();
function openNew(){
 const pre = (lineFilter!=='*') ? lineFilter : DIDS[0].port;
 $('#newLine').value=pre;
 $('#newNum').value=''; const np=$('#newPick'); if(np) np.value='';
 buildContactPicker();
 $('#newModal').style.display='flex';
 setTimeout(()=>$('#newNum').focus(),50);
}
function closeNew(){ $('#newModal').style.display='none'; }
function startNew(){
 const num=$('#newNum').value.trim(); if(!num){ $('#newNum').focus(); return; }
 const port=$('#newLine').value || DIDS[0].port;
 closeNew();
 $('#lineSel').value=port; lineFilter=port;
 openThread(num,port);
 setTimeout(()=>$('#box').focus(),100);
}
$('#newBtn').onclick=openNew;
$('#newCancel').onclick=closeNew;
$('#newStart').onclick=startNew;
$('#newNum').addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();startNew();}});
$('#newModal').addEventListener('click',e=>{if(e.target===$('#newModal'))closeNew();});

// contact picker inside the New-message modal — one entry per number
function buildContactPicker(){
 const sel=$('#newPick'); if(!sel) return;
 sel.innerHTML='<option value="">— type a number, or pick a contact —</option>';
 for(const c of CONTACTS){ const nm=c.name||c.company||''; for(const n of (c.numbers||[])){
   const o=document.createElement('option'); o.value=n.number;
   o.textContent=(nm?nm+'  ':'')+'('+n.number+(n.label&&n.label!=='mobile'?' · '+n.label:'')+')'; sel.appendChild(o);
 }}
}
$('#newPick').onchange=function(){ if(this.value){ $('#newNum').value=this.value; } };

// ---- contacts manager ----
function showList(){ $('#cEditView').style.display='none'; $('#cListView').style.display='flex'; }
function showEdit(){ $('#cListView').style.display='none'; $('#cEditView').style.display='flex'; }
function openContacts(){ $('#cModal').style.display='flex'; loadContacts().then(()=>{ renderGroups(); renderContacts(); showList(); }); }
function closeContacts(){ $('#cModal').style.display='none'; }

function renderGroups(){
 const sel=$('#cGroup'); const cur=sel.value;
 sel.innerHTML='<option value="">All groups</option>';
 for(const g of CGROUPS){ const o=document.createElement('option'); o.value=g; o.textContent=g; sel.appendChild(o); }
 sel.value=cur;
 const dl=$('#groupList'); dl.innerHTML=''; for(const g of CGROUPS){ const o=document.createElement('option'); o.value=g; dl.appendChild(o); }
}
function renderContacts(){
 const box=$('#cList'); box.innerHTML='';
 const q=$('#cSearch').value.toLowerCase().trim(), grp=$('#cGroup').value;
 const list=CONTACTS.filter(c=>{
   if(grp && c.group!==grp) return false;
   if(!q) return true;
   const hay=((c.name||'')+' '+(c.company||'')+' '+(c.email||'')+' '+(c.numbers||[]).map(n=>n.number).join(' ')).toLowerCase();
   return hay.indexOf(q)>=0;
 });
 if(!list.length){ box.innerHTML='<div class="empty" style="padding:20px">No contacts. Add one, or import.</div>'; return; }
 for(const c of list){
  const row=document.createElement('div'); row.className='crow';
  const star=document.createElement('button'); star.className='star'+(c.favorite?' on':''); star.textContent='★';
  star.onclick=async(e)=>{ e.stopPropagation(); const fd=new FormData(); fd.append('id',c.id); await fetch('?api=contact_fav',{method:'POST',body:fd}); await loadContacts(); renderContacts(); };
  const nums=(c.numbers||[]).map(n=>n.number).join(', ');
  const sub=(c.company?esc(c.company)+(nums?' · ':''):'')+esc(nums);
  const info=document.createElement('div'); info.className='ci';
  info.innerHTML=`<div class="cn">${esc(c.name||c.company||'(no name)')}${c.group?' <span style="color:var(--mut);font-weight:400;font-size:11px">'+esc(c.group)+'</span>':''}</div><div class="cnum">${sub}</div>`;
  info.onclick=()=>openEditor(c);
  const go=document.createElement('button'); go.className='go'; go.textContent='Text';
  go.onclick=()=>{ const n=(c.numbers&&c.numbers[0])?c.numbers[0].number:''; if(!n){toast('No number');return;} closeContacts(); const port=(lineFilter!=='*')?lineFilter:DIDS[0].port; $('#lineSel').value=port; lineFilter=port; openThread(n,port); };
  row.appendChild(star); row.appendChild(info); row.appendChild(go); box.appendChild(row);
 }
}

let editId=0;
function numRow(number,label){
 const row=document.createElement('div'); row.className='numrow';
 row.innerHTML=`<input class="nnum" placeholder="+968…" inputmode="tel" value="${esc(number||'')}"><input class="nlabel" placeholder="label" value="${esc(label||'mobile')}"><button class="nx" title="Remove">✕</button>`;
 row.querySelector('.nx').onclick=()=>row.remove();
 return row;
}
function openEditor(c){
 editId = c?c.id:0;
 $('#eName').value=c?.name||''; $('#eCompany').value=c?.company||''; $('#eEmail').value=c?.email||'';
 $('#eGroup').value=c?.group||''; $('#eNote').value=c?.note||''; $('#eFav').checked=!!(c&&c.favorite);
 const nb=$('#eNums'); nb.innerHTML='';
 const nums=(c&&c.numbers&&c.numbers.length)?c.numbers:[{number:'',label:'mobile'}];
 for(const n of nums) nb.appendChild(numRow(n.number,n.label));
 $('#eDelete').style.display=editId?'block':'none';
 showEdit(); setTimeout(()=>$('#eName').focus(),50);
}
// open the contacts editor for a given number (from the conversation header)
function openContactForNumber(num){
 $('#cModal').style.display='flex';
 loadContacts().then(()=>{ renderGroups(); const c=contactByNumber(num);
   if(c) openEditor(c); else openEditor({id:0,numbers:[{number:num,label:'mobile'}]}); });
}
async function saveEditor(){
 const numbers=[...$('#eNums').querySelectorAll('.numrow')].map(r=>({number:r.querySelector('.nnum').value,label:r.querySelector('.nlabel').value})).filter(n=>n.number.trim());
 const fd=new FormData();
 if(editId) fd.append('id',editId);
 fd.append('name',$('#eName').value.trim()); fd.append('company',$('#eCompany').value.trim());
 fd.append('email',$('#eEmail').value.trim()); fd.append('note',$('#eNote').value.trim());
 fd.append('group',$('#eGroup').value.trim()); if($('#eFav').checked) fd.append('favorite','1');
 fd.append('numbers',JSON.stringify(numbers));
 const r=await fetch('?api=contact_save',{method:'POST',body:fd}); const j=await r.json();
 if(!j.ok){ toast(j.error||'Could not save'); return; }
 await loadContacts(); renderGroups(); renderContacts(); showList(); loadThreads(); refreshConvHeader();
}
async function deleteEditor(){
 if(!editId) return showList();
 const fd=new FormData(); fd.append('id',editId); await fetch('?api=contact_delete',{method:'POST',body:fd});
 await loadContacts(); renderGroups(); renderContacts(); showList(); loadThreads(); refreshConvHeader();
}
async function importContacts(text){
 if(!text.trim()){ toast('Nothing to import'); return; }
 const fd=new FormData(); fd.append('data',text);
 const r=await fetch('?api=contacts_import',{method:'POST',body:fd}); const j=await r.json();
 toast('Imported '+(j.imported||0)+' contact(s)');
 $('#cImpText').value=''; await loadContacts(); renderGroups(); renderContacts(); loadThreads();
}
$('#contactsBtn').onclick=openContacts;
$('#convContactBtn').onclick=()=>{ if(current) openContactForNumber(current.number); };
$('#cClose').onclick=closeContacts;

// ---- send a message to a whole list ----
function gsCountFor(group){let n=0;for(const c of CONTACTS){if(c.group===group&&c.numbers&&c.numbers.length)n++;}return n;}
function updateGsCount(){const g=$('#gsGroup').value;const n=gsCountFor(g);$('#gsCount').textContent=n+' contact'+(n===1?'':'s')+' in “'+g+'”';$('#gsSend').textContent=n?('Send to '+n):'Send to list';}
function updateGsSeg(){const t=$('#gsText').value;const c=smsCount(t);$('#gsSeg').textContent=t?(c.len+' chars · '+c.seg+' SMS each'+(c.ucs?' (unicode)':'')):'';}
function openGroupSend(){
 if(!CGROUPS.length){toast('No lists yet — set a Group on a contact first');return;}
 const gsel=$('#gsGroup');gsel.innerHTML='';
 for(const g of CGROUPS){const o=document.createElement('option');o.value=g;o.textContent=g;gsel.appendChild(o);}
 if($('#cGroup').value)gsel.value=$('#cGroup').value;
 const ls=$('#gsLine');ls.innerHTML='';
 for(const d of DIDS){const o=document.createElement('option');o.value=d.port;o.textContent=d.label+(d.number?(' ('+d.number+')'):'');ls.appendChild(o);}
 ls.value=(lineFilter!=='*')?lineFilter:DIDS[0].port;
 $('#gsLineWrap').style.display=DIDS.length>1?'block':'none';
 $('#gsText').value='';updateGsCount();updateGsSeg();
 $('#gsModal').style.display='flex';setTimeout(()=>$('#gsText').focus(),50);
}
async function doGroupSend(){
 const g=$('#gsGroup').value,text=$('#gsText').value.trim();
 if(!g){toast('Pick a list');return;} if(!text){$('#gsText').focus();return;}
 const n=gsCountFor(g); if(!n){toast('No contacts in this list');return;}
 $('#gsSend').disabled=true;
 const fd=new FormData();fd.append('group',g);fd.append('content',applySig(text));fd.append('port',$('#gsLine').value||DIDS[0].port);
 try{
  const r=await fetch('?api=group_send',{method:'POST',body:fd});const j=await r.json();
  if(!j.ok){toast(j.error||'Could not send');}
  else{toast('Sent to '+j.sent+'/'+j.total+(j.failed?(' · '+j.failed+' failed'):''));$('#gsModal').style.display='none';loadThreads();}
 }catch(e){toast('Network error');}
 $('#gsSend').disabled=false;
}
$('#cMsgList').onclick=openGroupSend;
$('#gsGroup').onchange=updateGsCount;
$('#gsText').addEventListener('input',updateGsSeg);
$('#gsClose').onclick=()=>$('#gsModal').style.display='none';
$('#gsCancel').onclick=()=>$('#gsModal').style.display='none';
$('#gsSend').onclick=doGroupSend;
$('#gsModal').addEventListener('click',e=>{if(e.target===$('#gsModal'))$('#gsModal').style.display='none';});

// ---- rules & settings ----
let RULES=[]; let rEditId=0;
function openRules(){ $('#rModal').style.display='flex'; rTab('rules'); $('#rEdit').style.display='none'; loadRules(); loadSettings(); }
function closeRules(){ $('#rModal').style.display='none'; }
function rTab(t){
 for(const b of document.querySelectorAll('.rtab')) b.classList.toggle('on',b.dataset.tab===t);
 $('#rTabRules').style.display=t==='rules'?'block':'none';
 $('#rTabSmtp').style.display=t==='smtp'?'block':'none';
 $('#rTabHooks').style.display=t==='hooks'?'block':'none';
}
function matchDesc(r){
 if(r.match_type==='from') return 'from '+r.match_value;
 if(r.match_type==='contains') return 'contains “'+r.match_value+'”';
 if(r.match_type==='starts') return 'starts with “'+r.match_value+'”';
 return 'any message';
}
function ruleDesc(r){
 const on=r.port?(' on '+portLabel(r.port)):'';
 const act=r.action==='email'?('→ email '+r.target):('→ forward to '+r.target);
 return 'If '+matchDesc(r)+on+' '+act;
}
async function loadRules(){
 try{const r=await fetch('?api=rules');const j=await r.json();RULES=j.rules||[];}catch(_){RULES=[];}
 const box=$('#rList'); box.innerHTML='';
 if(!RULES.length){ box.innerHTML='<div class="rmut">No rules yet.</div>'; return; }
 for(const ru of RULES){
  const row=document.createElement('div'); row.className='rrow';
  const tog=document.createElement('button'); tog.className='rtog'+(ru.enabled?' on':''); tog.title=ru.enabled?'Enabled':'Disabled';
  tog.onclick=async()=>{ const fd=new FormData();fd.append('id',ru.id);await fetch('?api=rule_toggle',{method:'POST',body:fd});loadRules(); };
  const info=document.createElement('div'); info.className='rinfo';
  info.innerHTML=`<div class="rn">${esc(ru.name)}</div><div class="rd">${esc(ruleDesc(ru))}</div>`;
  const ed=document.createElement('button'); ed.className='redit'; ed.textContent='Edit'; ed.onclick=()=>openRuleEditor(ru);
  row.appendChild(tog); row.appendChild(info); row.appendChild(ed); box.appendChild(row);
 }
}
function fillRPort(sel,val){ sel.innerHTML='<option value="">Any line</option>'; for(const d of DIDS){const o=document.createElement('option');o.value=d.port;o.textContent=d.label+(d.number?(' ('+d.number+')'):'');sel.appendChild(o);} sel.value=val||''; }
function syncRuleFields(){
 $('#rValue').style.display=($('#rMatch').value==='all')?'none':'block';
 if($('#rMatch').value==='from')$('#rValue').placeholder='+9689…';
 else $('#rValue').placeholder='text to match';
 $('#rTarget').placeholder=($('#rAction').value==='email')?'name@example.com':'+1555…';
}
function openRuleEditor(ru){
 rEditId=ru?ru.id:0;
 $('#rName').value=ru?.name||'';
 fillRPort($('#rPort'),ru?.port||'');
 $('#rMatch').value=ru?.match_type||'all';
 $('#rValue').value=ru?.match_value||'';
 $('#rAction').value=ru?.action||'email';
 $('#rTarget').value=ru?.target||'';
 $('#rEnabled').checked=ru?!!ru.enabled:true;
 $('#rDelete').style.display=rEditId?'block':'none';
 syncRuleFields();
 $('#rEdit').style.display='block';
 $('#rEdit').scrollIntoView({block:'nearest'});
}
async function saveRule(){
 const action=$('#rAction').value, target=$('#rTarget').value.trim();
 if(!target){ $('#rTarget').focus(); toast(action==='email'?'Enter an email':'Enter a number'); return; }
 const fd=new FormData();
 if(rEditId)fd.append('id',rEditId);
 fd.append('name',$('#rName').value.trim());
 if($('#rEnabled').checked)fd.append('enabled','1');
 fd.append('port',$('#rPort').value);
 fd.append('match_type',$('#rMatch').value);
 fd.append('match_value',$('#rValue').value.trim());
 fd.append('action',action); fd.append('target',target);
 const r=await fetch('?api=rule_save',{method:'POST',body:fd}); const j=await r.json();
 if(!j.ok){ toast(j.error||'Could not save'); return; }
 $('#rEdit').style.display='none'; toast('Rule saved'); loadRules();
}
async function deleteRule(){
 if(!rEditId){ $('#rEdit').style.display='none'; return; }
 const fd=new FormData(); fd.append('id',rEditId); await fetch('?api=rule_delete',{method:'POST',body:fd});
 $('#rEdit').style.display='none'; toast('Rule deleted'); loadRules();
}
async function loadSettings(){
 try{const r=await fetch('?api=settings_get');const j=await r.json();const s=j.settings||{};
  $('#smHost').value=s.smtp_host||''; $('#smPort').value=s.smtp_port||'587'; $('#smSecure').value=s.smtp_secure||'tls';
  $('#smUser').value=s.smtp_user||''; $('#smFrom').value=s.smtp_from||''; $('#smFromName').value=s.smtp_from_name||'SMS Portal';
  $('#smPass').value=''; $('#smPass').placeholder=s.has_pass?'•••••••• (saved)':'password';
  $('#hkIn').value=s.hook_in_url||''; $('#hkOut').value=s.hook_out_url||''; $('#hkToken').value=s.hook_token||'';
  renderHookRef(s.hook_token||'');
 }catch(_){}
}
function renderHookRef(tok){
 const base=location.origin+location.pathname;
 const t=tok||'<token>';
 $('#hookRef').innerHTML=
  '<b>Payload</b> (JSON POST to your URLs):<br><code>{ "event":"sms.in", "direction":"in", "number":"+9…", "content":"…", "port":"1", "line":"Line 1", "status":"", "id":123, "ts":1733… }</code><br><br>'+
  '<b>Let n8n send a text</b> (HTTP Request → POST):<br><code>'+esc(base)+'?send_sms='+esc(t)+'</code><br>body params: <code>number</code>, <code>content</code>, <code>port</code>. Requires the shared token above to be set.';
}
async function saveSettings(){
 const fd=new FormData();
 for(const [id,k] of [['smHost','smtp_host'],['smPort','smtp_port'],['smSecure','smtp_secure'],['smUser','smtp_user'],['smFrom','smtp_from'],['smFromName','smtp_from_name']]) fd.append(k,$('#'+id).value.trim());
 if($('#smPass').value!=='')fd.append('smtp_pass',$('#smPass').value);
 const r=await fetch('?api=settings_save',{method:'POST',body:fd}); const j=await r.json();
 if(j.ok){ toast('Settings saved'); loadSettings(); } else toast('Could not save');
}
async function testSmtp(){
 const to=$('#smTestTo').value.trim(); if(!to){ $('#smTestTo').focus(); return; }
 toast('Saving & sending test…'); await saveSettings();
 const fd=new FormData(); fd.append('to',to);
 const r=await fetch('?api=smtp_test',{method:'POST',body:fd}); const j=await r.json();
 toast(j.ok?('Test email sent to '+to):('Test failed: '+(j.error||'error')));
}
$('#rulesBtn').onclick=openRules;
$('#rClose').onclick=closeRules;
$('#rModal').addEventListener('click',e=>{ if(e.target===$('#rModal')) closeRules(); });
for(const b of document.querySelectorAll('.rtab')) b.onclick=()=>rTab(b.dataset.tab);
$('#rNewBtn').onclick=()=>openRuleEditor(null);
$('#rMatch').onchange=syncRuleFields;
$('#rAction').onchange=syncRuleFields;
$('#rCancel').onclick=()=>{ $('#rEdit').style.display='none'; };
$('#rSave').onclick=saveRule;
$('#rDelete').onclick=deleteRule;
$('#smSave').onclick=saveSettings;
$('#smTest').onclick=testSmtp;
async function saveHooks(){
 const fd=new FormData();
 fd.append('hook_in_url',$('#hkIn').value.trim());
 fd.append('hook_out_url',$('#hkOut').value.trim());
 fd.append('hook_token',$('#hkToken').value.trim());
 const r=await fetch('?api=hooks_save',{method:'POST',body:fd});const j=await r.json();
 if(j.ok){ toast('Webhooks saved'); renderHookRef($('#hkToken').value.trim()); } else toast('Could not save');
}
async function testHook(which){
 await saveHooks();
 const fd=new FormData();fd.append('which',which);
 const r=await fetch('?api=hook_test',{method:'POST',body:fd});const j=await r.json();
 toast(j.ok?('Test '+which+' event sent'):('Failed: '+(j.error||'error')));
}
$('#hkSave').onclick=saveHooks;
$('#hkTestIn').onclick=()=>testHook('in');
$('#hkTestOut').onclick=()=>testHook('out');
$('#cModal').addEventListener('click',e=>{ if(e.target===$('#cModal')) closeContacts(); });
$('#cSearch').addEventListener('input',renderContacts);
$('#cGroup').addEventListener('change',renderContacts);
$('#cNewBtn').onclick=()=>openEditor(null);
$('#eAddNum').onclick=()=>$('#eNums').appendChild(numRow('','mobile'));
$('#eSave').onclick=saveEditor;
$('#eCancel').onclick=showList;
$('#eDelete').onclick=deleteEditor;
$('#cExpV').onclick=()=>window.open('?api=contacts_export&fmt=vcf','_blank');
$('#cExpC').onclick=()=>window.open('?api=contacts_export&fmt=csv','_blank');
$('#cImpBtn').onclick=()=>importContacts($('#cImpText').value);
$('#cImpFile').addEventListener('change',function(){ const f=this.files[0]; if(!f) return; const rd=new FileReader(); rd.onload=()=>importContacts(String(rd.result)); rd.readAsText(f); });

// ---- live search across conversations, message history, and contacts ----
function escRe(s){return s.replace(/[.*+?^${}()|[\]\\]/g,'\\$&');}
function hl(text,q){ let e=esc(text); if(q){ try{ e=e.replace(new RegExp('('+escRe(esc(q))+')','ig'),'<mark>$1</mark>'); }catch(_){} } return e; }
let searchTimer=null;
function onSearch(){
 const q=$('#search').value.trim();
 $('#searchClear').style.display=q?'block':'none';
 clearTimeout(searchTimer);
 if(!q){ searchActive=false; loadThreads(); return; }
 searchActive=true;
 searchTimer=setTimeout(()=>doSearch(q),160);
}
async function doSearch(q){
 try{ const r=await fetch('?api=search&q='+encodeURIComponent(q)); if(!r.ok)return; renderSearch(q, await r.json()); }catch(e){}
}
function renderSearch(q,j){
 const box=$('#threads'); box.innerHTML='';
 if(j.contacts&&j.contacts.length){
  const h=document.createElement('div'); h.className='sec'; h.textContent='Contacts'; box.appendChild(h);
  for(const c of j.contacts){ const nm=c.name||c.company||'(no name)';
   for(const n of (c.numbers||[])){
    const d=document.createElement('div'); d.className='thread';
    d.onclick=()=>{ const port=(lineFilter!=='*')?lineFilter:DIDS[0].port; openThread(n.number,port); };
    d.innerHTML=`<div class="top"><span class="num">${hl(nm,q)} <span style="color:var(--mut);font-weight:400;font-size:12px">${hl(n.number,q)}</span></span></div><div class="snip">${esc(n.label||'')}${c.group?' · '+esc(c.group):''}</div>`;
    box.appendChild(d);
   }
  }
 }
 const seen={}, groups=[];
 for(const m of (j.messages||[])){ const k=m.port+'|'+m.number; if(!seen[k]){ seen[k]={number:m.number,port:m.port,snip:m.content,ts:m.ts,dir:m.dir}; groups.push(seen[k]); } }
 if(groups.length){
  const h=document.createElement('div'); h.className='sec'; h.textContent='Messages'; box.appendChild(h);
  for(const g of groups){
   const d=document.createElement('div'); d.className='thread'; d.onclick=()=>openThread(g.number,g.port);
   d.innerHTML=`<div class="top"><span class="num">${hl(nameFor(g.number),q)}</span><span class="time">${fmt(g.ts)}</span></div><div class="snip">${g.dir==='out'?'You: ':''}${hl(g.snip,q)}</div>`;
   box.appendChild(d);
  }
 }
 if(!box.children.length){ box.innerHTML='<div class="empty" style="padding:30px">No matches for "'+esc(q)+'".</div>'; }
}
$('#search').addEventListener('input',onSearch);
$('#searchClear').onclick=()=>{ $('#search').value=''; onSearch(); $('#search').focus(); };

$('#backBtn').onclick=()=>{document.body.classList.remove('viewing');current=null;loadThreads();};
$('#sendBtn').onclick=send;
$('#box').addEventListener('keydown',e=>{if(e.key==='Enter'&&!e.shiftKey){e.preventDefault();send();}});
$('#box').addEventListener('input',function(){this.style.height='44px';this.style.height=Math.min(this.scrollHeight,120)+'px';updateCounter();});

// ---- desktop notifications ----
function notify(x){
 try{
  if(!('Notification' in window)||Notification.permission!=='granted')return;
  // don't notify for the thread you're actively viewing while the tab is focused
  if(!document.hidden&&current&&x.number===current.number&&String(x.port)===String(current.port))return;
  const n=new Notification(nameFor(x.number),{body:x.content||'',tag:'sms-'+x.id});
  n.onclick=()=>{window.focus();openThread(x.number,x.port);n.close();};
 }catch(_){}
}
if('Notification' in window && Notification.permission==='default'){
 // ask once, on first click anywhere
 document.addEventListener('click',function ask(){ try{Notification.requestPermission();}catch(_){ } document.removeEventListener('click',ask); },{once:true});
}

// ---- emoji picker ----
const EMOJIS='😀 😁 😂 🤣 😊 😍 😘 😎 🤔 😅 🙂 😉 😇 🥰 😋 😜 🤗 🤩 😐 😴 😭 😤 😡 👍 👎 👌 🙏 👏 💪 🙌 👋 🤝 ❤️ 🧡 💛 💚 💙 💜 🔥 ✨ 🎉 🎊 ✅ ❌ ❗ ❓ 💯 🤷 🤦 😏 😬 😳 🥳 🤤 😷 ☕ 🍕 🎁 📞 📱 💬 ⏰ 📍 🚗 ✈️ 🏠 💰 🙄 😔 😢'.split(' ');
function buildEmoji(){const p=$('#emojiPanel');if(p.dataset.built)return;p.dataset.built='1';for(const e of EMOJIS){const s=document.createElement('span');s.textContent=e;s.onclick=()=>{insertAtCursor($('#box'),e);};p.appendChild(s);}}
$('#emojiBtn').onclick=(e)=>{e.stopPropagation();const p=$('#emojiPanel');const open=p.classList.contains('open');hidePops();if(!open){buildEmoji();p.classList.add('open');}};

// ---- templates / canned replies ----
let TEMPLATES=[];
async function loadTemplates(){try{const r=await fetch('?api=templates');const j=await r.json();TEMPLATES=j.templates||[];}catch(_){}}
function renderTplPanel(){
 const p=$('#tplPanel');p.innerHTML='<div class="poph">Canned replies</div>';
 if(!TEMPLATES.length)p.insertAdjacentHTML('beforeend','<div class="pmut">No templates yet — save one below.</div>');
 for(const t of TEMPLATES){
  const row=document.createElement('div');row.className='tplitem';
  const tt=document.createElement('div');tt.className='tt';tt.textContent=t.text;tt.title='Insert';tt.onclick=()=>{insertAtCursor($('#box'),t.text);hidePops();};
  const del=document.createElement('button');del.className='del';del.textContent='✕';del.title='Delete';
  del.onclick=async(e)=>{e.stopPropagation();const fd=new FormData();fd.append('id',t.id);await fetch('?api=template_delete',{method:'POST',body:fd});await loadTemplates();renderTplPanel();};
  row.appendChild(tt);row.appendChild(del);p.appendChild(row);
 }
 const add=document.createElement('div');add.className='tpladd';
 add.innerHTML='<input id="tplNew" placeholder="Save current message or type one…"><button class="pri" id="tplSave">Save</button>';
 p.appendChild(add);
 const ti=add.querySelector('#tplNew'); ti.value=$('#box').value.trim();
 add.querySelector('#tplSave').onclick=async(e)=>{e.stopPropagation();const v=ti.value.trim();if(!v)return;const fd=new FormData();fd.append('text',v);await fetch('?api=template_save',{method:'POST',body:fd});ti.value='';await loadTemplates();renderTplPanel();};
 // signature editor
 p.insertAdjacentHTML('beforeend','<div class="poph" style="margin-top:12px">Signature</div>');
 const sg=document.createElement('div');sg.className='tpladd';
 sg.innerHTML='<input id="sigEd" placeholder="— Jay"><button class="gh" id="sigSave">Save</button>';
 p.appendChild(sg);
 sg.querySelector('#sigEd').value=sigText();
 sg.querySelector('#sigSave').onclick=(e)=>{e.stopPropagation();try{localStorage.setItem('sms_sig',sg.querySelector('#sigEd').value);}catch(_){}toast('Signature saved');};
}
$('#tplBtn').onclick=async(e)=>{e.stopPropagation();const p=$('#tplPanel');const open=p.classList.contains('open');hidePops();if(!open){await loadTemplates();renderTplPanel();p.classList.add('open');}};

// ---- signature toggle ----
(function(){const c=$('#sigChk');if(c){c.checked=sigOn();c.onchange=()=>{try{localStorage.setItem('sms_sig_on',c.checked?'1':'0');}catch(_){}if(c.checked&&!sigText())toast('Set a signature in 📋 → Signature');};}})();

// ---- scheduled send ----
$('#schedBtn').onclick=(e)=>{e.stopPropagation();const p=$('#schedPanel');const open=p.classList.contains('open');hidePops();if(!open){const w=$('#schedWhen');const d=new Date(Date.now()+3600000);w.value=new Date(d.getTime()-d.getTimezoneOffset()*60000).toISOString().slice(0,16);p.classList.add('open');}};
$('#schedCancelBtn').onclick=(e)=>{e.stopPropagation();hidePops();};
$('#schedGo').onclick=async(e)=>{
 e.stopPropagation();
 if(!current){toast('Open a conversation first');return;}
 const raw=$('#box').value.trim();if(!raw){toast('Type a message first');return;}
 const w=$('#schedWhen').value;if(!w){toast('Pick a time');return;}
 const at=Math.floor(new Date(w).getTime()/1000);
 if(at*1000<=Date.now()+30000){toast('Pick a time in the future');return;}
 const fd=new FormData();fd.append('number',current.number);fd.append('content',applySig(raw));fd.append('port',current.port);fd.append('send_at',at);
 const r=await fetch('?api=schedule_create',{method:'POST',body:fd});const j=await r.json();
 if(!j.ok){toast(j.error||'Could not schedule');return;}
 toast('Scheduled for '+new Date(at*1000).toLocaleString());$('#box').value='';$('#box').style.height='44px';updateCounter();hidePops();
};

// close popovers on outside click / Esc
document.addEventListener('click',(e)=>{ if(!e.target.closest('#composer') && !e.target.closest('.pop')) hidePops(); });
document.addEventListener('keydown',(e)=>{ if(e.key==='Escape') hidePops(); });

if(DIDS.length){$('#lineSel').value=DIDS[0].port;}
loadContacts();
loadThreads();
// live updates: poll fast, and whenever the tab regains focus
let polling=false;
async function tick(){ if(polling)return; polling=true; try{ await poll(); }finally{ polling=false; } }
setInterval(tick,2000);
document.addEventListener('visibilitychange',()=>{ if(!document.hidden) tick(); });
window.addEventListener('focus',tick);
</script>
</body></html>
