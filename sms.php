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
        // phone book
        $db->exec('CREATE TABLE IF NOT EXISTS contacts(
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL DEFAULT "",
            number TEXT NOT NULL UNIQUE,
            created_at INTEGER NOT NULL DEFAULT 0
        )');
    }
    return $db;
}

/* Parse pasted/imported contacts: vCard (.vcf) or CSV/line "name,number". */
function parse_contacts_import($text) {
    $text = (string) $text;
    $out = [];
    if (stripos($text, 'BEGIN:VCARD') !== false) {
        foreach (preg_split('/BEGIN:VCARD/i', $text) as $card) {
            if (trim($card) === '') continue;
            $card = "\n" . $card;
            $name = '';
            if (preg_match('/\nFN[^:\n]*:(.+)/i', $card, $m)) $name = trim($m[1]);
            if (preg_match_all('/\nTEL[^:\n]*:(.+)/i', $card, $mm)) {
                foreach ($mm[1] as $tel) $out[] = ['name' => $name, 'number' => trim($tel)];
            }
        }
        return $out;
    }
    $lines = preg_split('/\r\n|\r|\n/', $text);
    foreach ($lines as $i => $line) {
        $line = trim($line);
        if ($line === '') continue;
        $parts = str_getcsv($line);
        if (count($parts) === 1) { $out[] = ['name' => '', 'number' => $parts[0]]; continue; }
        $a = trim((string) $parts[0]); $b = trim((string) $parts[1]);
        if ($i === 0 && preg_match('/name|number|phone|contact|mobile/i', $a . $b) && !preg_match('/\d/', $a . $b)) continue; // header
        $da = preg_replace('/[^0-9]/', '', $a); $dbn = preg_replace('/[^0-9]/', '', $b);
        if (strlen($dbn) >= strlen($da)) $out[] = ['name' => $a, 'number' => $b];
        else $out[] = ['name' => $b, 'number' => $a];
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
    $st = db()->prepare('INSERT INTO messages(dir,number,content,ts,read,status,port) VALUES(:d,:n,:c,:t,:r,:s,:p)');
    $st->bindValue(':d', $dir);
    $st->bindValue(':n', norm_number($number));
    $st->bindValue(':c', (string)$content);
    $st->bindValue(':t', time(), SQLITE3_INTEGER);
    $st->bindValue(':r', $dir === 'out' ? 1 : 0, SQLITE3_INTEGER);
    $st->bindValue(':s', $status);
    $st->bindValue(':p', $port);
    $st->execute();
    return db()->lastInsertRowID();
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
    echo 'ok';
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
        $rows = [];
        $res = db()->query('SELECT id,name,number FROM contacts ORDER BY (name=""), name COLLATE NOCASE, number');
        while ($r = $res->fetchArray(SQLITE3_ASSOC)) $rows[] = ['id'=>(int)$r['id'],'name'=>$r['name'],'number'=>$r['number']];
        echo json_encode(['contacts'=>$rows]);
        exit;
    }
    if ($api === 'contact_save' && $_SERVER['REQUEST_METHOD']==='POST') {
        $id=(int)($_POST['id']??0); $name=trim((string)($_POST['name']??'')); $num=norm_number($_POST['number']??'');
        if ($num==='') { echo json_encode(['ok'=>false,'error'=>'number required']); exit; }
        if ($id>0) {
            $st=db()->prepare('UPDATE contacts SET name=:na, number=:nu WHERE id=:id');
            $st->bindValue(':na',$name); $st->bindValue(':nu',$num); $st->bindValue(':id',$id,SQLITE3_INTEGER);
        } else {
            $st=db()->prepare('INSERT INTO contacts(name,number,created_at) VALUES(:na,:nu,:t)
                ON CONFLICT(number) DO UPDATE SET name=excluded.name');
            $st->bindValue(':na',$name); $st->bindValue(':nu',$num); $st->bindValue(':t',time(),SQLITE3_INTEGER);
        }
        try { $st->execute(); } catch (Exception $e) { echo json_encode(['ok'=>false,'error'=>'number already exists']); exit; }
        echo json_encode(['ok'=>true]);
        exit;
    }
    if ($api === 'contact_delete' && $_SERVER['REQUEST_METHOD']==='POST') {
        $st=db()->prepare('DELETE FROM contacts WHERE id=:id'); $st->bindValue(':id',(int)($_POST['id']??0),SQLITE3_INTEGER); $st->execute();
        echo json_encode(['ok'=>true]);
        exit;
    }
    if ($api === 'contacts_import' && $_SERVER['REQUEST_METHOD']==='POST') {
        $pairs = parse_contacts_import($_POST['data'] ?? '');
        $n=0;
        $st=db()->prepare('INSERT INTO contacts(name,number,created_at) VALUES(:na,:nu,:t)
            ON CONFLICT(number) DO UPDATE SET name=CASE WHEN excluded.name!="" THEN excluded.name ELSE contacts.name END');
        foreach ($pairs as $p) {
            $num=norm_number($p['number']); if ($num==='') continue;
            $st->reset();
            $st->bindValue(':na',trim((string)$p['name'])); $st->bindValue(':nu',$num); $st->bindValue(':t',time(),SQLITE3_INTEGER);
            try { $st->execute(); $n++; } catch (Exception $e) {}
        }
        echo json_encode(['ok'=>true,'imported'=>$n]);
        exit;
    }

    http_response_code(400); echo json_encode(['error'=>'bad api']); exit;
}

/* ---------------------------------------------------- LOGIN PAGE ------- */
if (!$authed) { ?><!doctype html><html><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1"><title>SMS Portal — Sign in</title>
<style>
 body{margin:0;height:100vh;display:flex;align-items:center;justify-content:center;background:#0b0f17;color:#e5e7eb;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif}
 form{background:#111827;padding:32px;border-radius:14px;width:300px;box-shadow:0 10px 40px rgba(0,0,0,.5)}
 h1{font-size:18px;margin:0 0 18px;font-weight:600}
 input{width:100%;box-sizing:border-box;margin:7px 0;padding:11px 12px;border-radius:9px;border:1px solid #273449;background:#0b0f17;color:#e5e7eb;font-size:14px}
 button{width:100%;margin-top:12px;padding:11px;border:0;border-radius:9px;background:#2563eb;color:#fff;font-size:14px;font-weight:600;cursor:pointer}
 .err{color:#f87171;font-size:13px;margin-top:8px}
</style></head><body>
<form method="post"><h1>📱 SMS Portal</h1>
 <input name="u" placeholder="Username" autocomplete="username" autofocus>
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
 #threads{flex:1;overflow-y:auto}
 .thread{padding:12px 15px;border-bottom:1px solid var(--line);cursor:pointer;display:flex;flex-direction:column;gap:3px}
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
 #composer{border-top:1px solid var(--line);padding:12px 14px;display:flex;gap:10px;background:var(--panel)}
 #composer textarea{flex:1;resize:none;height:44px;max-height:120px;padding:11px 13px;border-radius:12px;border:1px solid var(--line);background:var(--bg);color:var(--txt);font-size:14px;font-family:inherit}
 #composer button{background:var(--blue);border:0;color:#fff;border-radius:12px;padding:0 20px;font-size:14px;font-weight:600;cursor:pointer}
 #composer button:disabled{opacity:.5;cursor:default}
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
 /* contacts modal */
 #cModal{position:fixed;inset:0;background:rgba(0,0,0,.55);display:none;align-items:center;justify-content:center;z-index:30}
 #cModal .card{background:var(--panel);border:1px solid var(--line);border-radius:14px;padding:20px;width:460px;max-width:94vw;max-height:88vh;display:flex;flex-direction:column}
 #cModal h3{margin:0 0 14px;font-size:16px;display:flex;align-items:center;gap:8px}
 #cModal h3 .x{margin-left:auto;cursor:pointer;color:var(--mut);background:none;border:0;font-size:18px}
 .cform{display:flex;gap:8px;margin-bottom:12px}
 .cform input{flex:1;padding:9px 11px;border-radius:9px;border:1px solid var(--line);background:var(--bg);color:var(--txt);font-size:14px}
 .cform button{background:var(--blue);border:0;color:#fff;border-radius:9px;padding:0 16px;font-size:14px;font-weight:600;cursor:pointer}
 #cList{overflow-y:auto;flex:1;border-top:1px solid var(--line)}
 .crow{display:flex;align-items:center;gap:10px;padding:10px 4px;border-bottom:1px solid var(--line)}
 .crow .ci{flex:1;min-width:0}
 .crow .cn{font-weight:600;font-size:14px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
 .crow .cnum{font-size:12px;color:var(--mut)}
 .crow button{background:#1b2740;border:0;color:var(--txt);border-radius:7px;padding:6px 10px;font-size:12px;cursor:pointer}
 .crow button.del{background:#7f1d1d;color:#fff}
 .cimp{margin-top:12px;border-top:1px solid var(--line);padding-top:12px}
 .cimp summary{cursor:pointer;color:var(--mut);font-size:13px}
 .cimp textarea{width:100%;height:90px;margin-top:8px;border-radius:9px;border:1px solid var(--line);background:var(--bg);color:var(--txt);font-size:13px;padding:9px;font-family:inherit}
 .cimp .irow{display:flex;gap:8px;align-items:center;margin-top:8px}
 .cimp button{background:var(--green);border:0;color:#fff;border-radius:9px;padding:8px 14px;font-size:13px;font-weight:600;cursor:pointer}
 @media(max-width:720px){#side{width:100%;min-width:0} body.viewing #side{display:none} body:not(.viewing) #main{display:none}}
</style></head><body>
 <div id="side">
  <header><b>📱 SMS Portal <span id="live" title="Live — updates automatically"></span></b><button id="contactsBtn" title="Contacts">👤</button><button id="newBtn" title="New message">✎ New</button><a href="?logout=1" title="Sign out">⎋</a></header>
  <div id="lineBar"><label>Line</label>
    <select id="lineSel">
      <option value="*">All lines</option>
      <?php foreach($DIDS as $d){
        $lbl=$d['label'].($d['number']!==''?'  ('.$d['number'].')':'');
        echo '<option value="'.htmlspecialchars($d['port']).'">'.htmlspecialchars($lbl).'</option>';
      } ?>
    </select>
  </div>
  <div id="threads"></div>
 </div>
 <div id="main">
  <div class="empty" id="emptyPane">Pick a line, then a conversation — or ✎ New to text someone.</div>
  <div id="conv" style="display:none;flex:1;flex-direction:column;min-height:0">
   <div id="conhead"><button id="backBtn" style="display:none;background:#1b2740;border:0;color:#fff;border-radius:8px;padding:7px 10px;cursor:pointer">‹</button>
     <div><div class="num" id="convNum"></div><div class="sub" id="convSub"></div></div></div>
   <div id="msgs"></div>
   <div id="composer"><textarea id="box" placeholder="Type a message…" rows="1"></textarea><button id="sendBtn">Send</button></div>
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
   <div class="cform">
     <input id="cName" placeholder="Name">
     <input id="cNum" placeholder="Number e.g. +968…" inputmode="tel">
     <button id="cAdd">Add</button>
   </div>
   <div id="cList"></div>
   <details class="cimp">
     <summary>Import contacts (CSV or phone vCard)</summary>
     <textarea id="cImpText" placeholder="Paste here. CSV: one per line  name,+968xxxxxxx   — or paste a .vcf export."></textarea>
     <div class="irow">
       <input type="file" id="cImpFile" accept=".csv,.vcf,.txt,text/csv,text/vcard">
       <button id="cImpBtn">Import</button>
     </div>
   </details>
 </div></div>
<script>
const DIDS = <?php echo json_encode(array_values($DIDS)); ?>;
const $ = s => document.querySelector(s);
let current = null;        // {number, port}
let lineFilter = DIDS.length ? DIDS[0].port : '*';  // selected line (port) or '*'
let lastMaxId = 0;
let CONTACTS = [];         // [{id,name,number}]
let CMAP = {};             // normalized number -> name

function normNum(n){n=String(n==null?'':n).trim();const plus=n[0]==='+'?'+':'';return plus+n.replace(/[^0-9]/g,'');}
function nameFor(num){const k=normNum(num);return (CMAP[k]&&CMAP[k].length)?CMAP[k]:(num||'(unknown)');}
function hasName(num){const k=normNum(num);return !!(CMAP[k]&&CMAP[k].length);}
async function loadContacts(){
 try{const r=await fetch('?api=contacts');if(!r.ok)return;const j=await r.json();
  CONTACTS=j.contacts||[];CMAP={};for(const c of CONTACTS)if(c.number)CMAP[normNum(c.number)]=c.name||'';
  buildContactPicker();}catch(e){}
}
function toast(t){const e=$('#toast');e.textContent=t;e.classList.add('show');setTimeout(()=>e.classList.remove('show'),2600);}
function fmt(ts){if(!ts)return'';const d=new Date(ts*1000),n=new Date();const s=d.toDateString()===n.toDateString();
 return s?d.toLocaleTimeString([],{hour:'2-digit',minute:'2-digit'}):d.toLocaleDateString([],{month:'short',day:'numeric'})+' '+d.toLocaleTimeString([],{hour:'2-digit',minute:'2-digit'});}
function esc(s){const d=document.createElement('div');d.textContent=s;return d.innerHTML;}
function portLabel(p){const x=DIDS.find(d=>d.port===String(p));return x?x.label:('Port '+p);}

async function loadThreads(){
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
  d.innerHTML=`<div class="top"><span class="num">${esc(title)}${subNum}</span><span class="time">${fmt(t.ts)}</span></div>
   <div class="prev">${esc(pfx)}${esc(t.last||'')}${t.unread?`<span class="badge">${t.unread}</span>`:''}</div>${tag}`;
  box.appendChild(d);
 }
}

async function openThread(num,port){
 current={number:num,port:String(port)};document.body.classList.add('viewing');
 $('#emptyPane').style.display='none';$('#conv').style.display='flex';
 $('#convNum').textContent=nameFor(num);
 $('#convSub').textContent=(hasName(num)?num+' · ':'')+'via '+portLabel(port);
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
 const box=$('#box');const text=box.value.trim();if(!text||!current)return;
 $('#sendBtn').disabled=true;
 const fd=new FormData();fd.append('number',current.number);fd.append('content',text);fd.append('port',current.port);
 try{
  const r=await fetch('?api=send',{method:'POST',body:fd});const j=await r.json();
  box.value='';box.style.height='44px';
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
    if(x.dir==='in')newIn=true;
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

// contact picker inside the New-message modal
function buildContactPicker(){
 const sel=$('#newPick'); if(!sel) return;
 sel.innerHTML='<option value="">— type a number, or pick a contact —</option>';
 for(const c of CONTACTS){const o=document.createElement('option');o.value=c.number;o.textContent=(c.name?c.name+'  ':'')+'('+c.number+')';sel.appendChild(o);}
}
$('#newPick').onchange=function(){ if(this.value){ $('#newNum').value=this.value; } };

// contacts manager
function openContacts(){ loadContacts().then(renderContacts); resetCForm(); $('#cModal').style.display='flex'; }
function closeContacts(){ $('#cModal').style.display='none'; }
function resetCForm(){ $('#cName').value=''; $('#cNum').value=''; delete $('#cAdd').dataset.editId; $('#cAdd').textContent='Add'; }
function renderContacts(){
 const box=$('#cList'); box.innerHTML='';
 if(!CONTACTS.length){ box.innerHTML='<div class="empty" style="padding:20px">No contacts yet. Add one above, or import.</div>'; return; }
 for(const c of CONTACTS){
  const row=document.createElement('div'); row.className='crow';
  row.innerHTML=`<div class="ci"><div class="cn">${esc(c.name||'(no name)')}</div><div class="cnum">${esc(c.number)}</div></div>`;
  const edit=document.createElement('button'); edit.textContent='Edit';
  edit.onclick=()=>{ $('#cName').value=c.name||''; $('#cNum').value=c.number; $('#cAdd').dataset.editId=c.id; $('#cAdd').textContent='Save'; $('#cName').focus(); };
  const del=document.createElement('button'); del.textContent='Delete'; del.className='del';
  del.onclick=async()=>{ const fd=new FormData(); fd.append('id',c.id); await fetch('?api=contact_delete',{method:'POST',body:fd}); await loadContacts(); renderContacts(); loadThreads(); };
  row.appendChild(edit); row.appendChild(del); box.appendChild(row);
 }
}
async function saveContact(){
 const name=$('#cName').value.trim(), num=$('#cNum').value.trim();
 if(!num){ $('#cNum').focus(); return; }
 const fd=new FormData(); fd.append('name',name); fd.append('number',num);
 const eid=$('#cAdd').dataset.editId; if(eid) fd.append('id',eid);
 const r=await fetch('?api=contact_save',{method:'POST',body:fd}); const j=await r.json();
 if(!j.ok){ toast(j.error||'Could not save'); return; }
 resetCForm(); await loadContacts(); renderContacts(); loadThreads();
}
async function importContacts(text){
 if(!text.trim()){ toast('Nothing to import'); return; }
 const fd=new FormData(); fd.append('data',text);
 const r=await fetch('?api=contacts_import',{method:'POST',body:fd}); const j=await r.json();
 toast('Imported '+(j.imported||0)+' contact(s)');
 $('#cImpText').value=''; await loadContacts(); renderContacts(); loadThreads();
}
$('#contactsBtn').onclick=openContacts;
$('#cClose').onclick=closeContacts;
$('#cModal').addEventListener('click',e=>{ if(e.target===$('#cModal')) closeContacts(); });
$('#cAdd').onclick=saveContact;
$('#cNum').addEventListener('keydown',e=>{ if(e.key==='Enter'){e.preventDefault();saveContact();} });
$('#cImpBtn').onclick=()=>importContacts($('#cImpText').value);
$('#cImpFile').addEventListener('change',function(){ const f=this.files[0]; if(!f) return; const rd=new FileReader(); rd.onload=()=>importContacts(String(rd.result)); rd.readAsText(f); });

$('#backBtn').onclick=()=>{document.body.classList.remove('viewing');current=null;loadThreads();};
$('#sendBtn').onclick=send;
$('#box').addEventListener('keydown',e=>{if(e.key==='Enter'&&!e.shiftKey){e.preventDefault();send();}});
$('#box').addEventListener('input',function(){this.style.height='44px';this.style.height=Math.min(this.scrollHeight,120)+'px';});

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
