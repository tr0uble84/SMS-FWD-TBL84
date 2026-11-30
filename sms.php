<?php
/* =========================================================================
   TG200 SMS Portal  — single-file threaded SMS web client
   - Inbox grouped into conversations (by phone number)
   - Open a thread, read it, reply inline
   - Compose a new message to any number
   - Auto-refresh (AJAX polling) so new inbound texts appear by themselves
   - Receives inbound via webhook (TG200 "SMS to HTTP"), sends via TG200 HTTP API
   Config lives in config.php (keeps your secrets out of this file).
   ========================================================================= */

@include __DIR__ . '/config.php';
/* ---- fallbacks if config.php is missing a value ---- */
defined('APP_USER')      || define('APP_USER',      'admin');
defined('APP_PASS')      || define('APP_PASS',      'changeme');
defined('TG_IP')         || define('TG_IP',         '192.168.8.100');
defined('TG_API_USER')   || define('TG_API_USER',   'jay');
defined('TG_API_PASS')   || define('TG_API_PASS',   '');
defined('TG_PORT')       || define('TG_PORT',       '1');
defined('WEBHOOK_TOKEN') || define('WEBHOOK_TOKEN', 'bJSMuLedNgph0sX70Il9VJn');
defined('DB_PATH')       || define('DB_PATH', __DIR__ . '/sms.db');

date_default_timezone_set('America/Los_Angeles');
header('X-Content-Type-Options: nosniff');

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
            status TEXT DEFAULT ""        -- sent | failed | ""
        )');
        // migrate older tables that lack the newer columns
        $cols = [];
        $r = $db->query("PRAGMA table_info(messages)");
        while ($row = $r->fetchArray(SQLITE3_ASSOC)) $cols[] = $row['name'];
        if (!in_array('read', $cols))   $db->exec('ALTER TABLE messages ADD COLUMN read INTEGER NOT NULL DEFAULT 0');
        if (!in_array('status', $cols)) $db->exec('ALTER TABLE messages ADD COLUMN status TEXT DEFAULT ""');
    }
    return $db;
}
function norm_number($n) {
    $n = trim((string)$n);
    // keep a leading +, strip spaces/dashes/parens
    $plus = (strlen($n) && $n[0] === '+') ? '+' : '';
    $digits = preg_replace('/[^0-9]/', '', $n);
    return $plus . $digits;
}
function store_msg($dir, $number, $content, $status = '') {
    $st = db()->prepare('INSERT INTO messages(dir,number,content,ts,read,status) VALUES(:d,:n,:c,:t,:r,:s)');
    $st->bindValue(':d', $dir);
    $st->bindValue(':n', norm_number($number));
    $st->bindValue(':c', (string)$content);
    $st->bindValue(':t', time(), SQLITE3_INTEGER);
    $st->bindValue(':r', $dir === 'out' ? 1 : 0, SQLITE3_INTEGER);
    $st->bindValue(':s', $status);
    $st->execute();
    return db()->lastInsertRowID();
}

/* ------------------------------------------------------- TG200 send ---- */
function tg_send($to, $text, &$err = null) {
    $to = norm_number($to);
    $url = 'http://' . TG_IP . '/cgi/WebCGI?1500101=account=' . rawurlencode(TG_API_USER)
         . '&password=' . rawurlencode(TG_API_PASS)
         . '&port=' . rawurlencode(TG_PORT)
         . '&destination=' . rawurlencode($to)
         . '&content=' . rawurlencode($text);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    $resp = curl_exec($ch);
    $errno = curl_errno($ch);
    $cerr  = curl_error($ch);
    curl_close($ch);
    if ($errno) { $err = "connection: $cerr"; return false; }
    $low = strtolower((string)$resp);
    if (strpos($low, 'success') !== false || strpos($low, 'commit') !== false || strpos($low, '"error":0') !== false) {
        return true;
    }
    $err = trim(strip_tags((string)$resp));
    if ($err === '') $err = 'gateway did not confirm (no success/commit in reply)';
    return false;
}

/* ----------------------------------------------- WEBHOOK (inbound) ----- */
/* TG200 -> this endpoint:  /sms.php?webhook=TOKEN&number=...&content=...   */
if (isset($_GET['webhook'])) {
    header('Content-Type: text/plain');
    if (!hash_equals(WEBHOOK_TOKEN, (string)$_GET['webhook'])) { http_response_code(403); echo 'forbidden'; exit; }
    $src = $_REQUEST['sender'] ?? $_REQUEST['number'] ?? $_REQUEST['from'] ?? $_REQUEST['src'] ?? $_REQUEST['phonenumber'] ?? '';
    $msg = $_REQUEST['content'] ?? $_REQUEST['message'] ?? $_REQUEST['text'] ?? $_REQUEST['sms'] ?? $_REQUEST['body'] ?? '';
    if ($src === '' && $msg === '') { echo 'ok (no data)'; exit; }
    store_msg('in', $src, $msg);
    echo 'ok';
    exit;
}

/* --------------------------------------------------------- SESSION ----- */
session_start();
$authed = !empty($_SESSION['authed']);

/* ---- login / logout ---- */
if (isset($_POST['login'])) {
    $u = (string)($_POST['u'] ?? ''); $p = (string)($_POST['p'] ?? '');
    if (hash_equals(APP_USER, $u) && hash_equals(APP_PASS, $p)) {
        session_regenerate_id(true);
        $_SESSION['authed'] = true;
        header('Location: ?'); exit;
    } else { $login_err = 'Wrong username or password.'; }
}
if (isset($_GET['logout'])) { session_destroy(); header('Location: ?'); exit; }

/* ------------------------------------------------------- JSON API ------ */
/* All API calls require an authenticated session. */
if (isset($_GET['api'])) {
    header('Content-Type: application/json');
    if (!$authed) { http_response_code(401); echo json_encode(['error' => 'auth']); exit; }
    $api = $_GET['api'];

    if ($api === 'threads') {
        // one row per number: latest message + unread count
        $rows = [];
        $res = db()->query('
            SELECT m.number,
                   (SELECT content FROM messages WHERE number=m.number ORDER BY id DESC LIMIT 1) AS last_content,
                   (SELECT dir     FROM messages WHERE number=m.number ORDER BY id DESC LIMIT 1) AS last_dir,
                   (SELECT ts      FROM messages WHERE number=m.number ORDER BY id DESC LIMIT 1) AS last_ts,
                   SUM(CASE WHEN dir="in" AND read=0 THEN 1 ELSE 0 END) AS unread,
                   MAX(id) AS maxid
            FROM messages m GROUP BY m.number ORDER BY maxid DESC');
        while ($r = $res->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = [
                'number'  => $r['number'],
                'last'    => mb_substr((string)$r['last_content'], 0, 120),
                'dir'     => $r['last_dir'],
                'ts'      => (int)$r['last_ts'],
                'unread'  => (int)$r['unread'],
            ];
        }
        echo json_encode(['threads' => $rows, 'maxid' => (int)(db()->querySingle('SELECT MAX(id) FROM messages'))]);
        exit;
    }

    if ($api === 'thread') {
        $num = norm_number($_GET['number'] ?? '');
        $st = db()->prepare('SELECT id,dir,content,ts,status FROM messages WHERE number=:n ORDER BY id ASC');
        $st->bindValue(':n', $num);
        $res = $st->execute();
        $msgs = [];
        while ($r = $res->fetchArray(SQLITE3_ASSOC)) {
            $msgs[] = ['id'=>(int)$r['id'],'dir'=>$r['dir'],'content'=>$r['content'],'ts'=>(int)$r['ts'],'status'=>$r['status']];
        }
        // mark inbound as read
        $u = db()->prepare('UPDATE messages SET read=1 WHERE number=:n AND dir="in" AND read=0');
        $u->bindValue(':n', $num); $u->execute();
        echo json_encode(['number'=>$num, 'messages'=>$msgs]);
        exit;
    }

    if ($api === 'poll') {
        // anything newer than the id the client already has
        $after = (int)($_GET['after'] ?? 0);
        $st = db()->prepare('SELECT id,dir,number,content,ts,status FROM messages WHERE id>:a ORDER BY id ASC');
        $st->bindValue(':a', $after, SQLITE3_INTEGER);
        $res = $st->execute();
        $msgs = [];
        while ($r = $res->fetchArray(SQLITE3_ASSOC)) {
            $msgs[] = ['id'=>(int)$r['id'],'dir'=>$r['dir'],'number'=>$r['number'],'content'=>$r['content'],'ts'=>(int)$r['ts'],'status'=>$r['status']];
        }
        echo json_encode(['messages'=>$msgs, 'maxid'=>(int)(db()->querySingle('SELECT MAX(id) FROM messages'))]);
        exit;
    }

    if ($api === 'send' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $to   = norm_number($_POST['number'] ?? '');
        $text = (string)($_POST['content'] ?? '');
        if ($to === '' || $text === '') { echo json_encode(['ok'=>false,'error'=>'number and message required']); exit; }
        $err = null;
        $ok  = tg_send($to, $text, $err);
        $id  = store_msg('out', $to, $text, $ok ? 'sent' : 'failed');
        echo json_encode(['ok'=>$ok, 'id'=>$id, 'error'=>$err, 'ts'=>time()]);
        exit;
    }

    http_response_code(400); echo json_encode(['error'=>'bad api']); exit;
}

/* ---------------------------------------------------- LOGIN PAGE ------- */
if (!$authed) {
    ?><!doctype html><html><head><meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>SMS Portal — Sign in</title>
    <style>
      body{margin:0;height:100vh;display:flex;align-items:center;justify-content:center;
           background:#0b0f17;color:#e5e7eb;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif}
      form{background:#111827;padding:32px;border-radius:14px;width:300px;box-shadow:0 10px 40px rgba(0,0,0,.5)}
      h1{font-size:18px;margin:0 0 18px;font-weight:600}
      input{width:100%;box-sizing:border-box;margin:7px 0;padding:11px 12px;border-radius:9px;
            border:1px solid #273449;background:#0b0f17;color:#e5e7eb;font-size:14px}
      button{width:100%;margin-top:12px;padding:11px;border:0;border-radius:9px;background:#2563eb;
             color:#fff;font-size:14px;font-weight:600;cursor:pointer}
      .err{color:#f87171;font-size:13px;margin-top:8px}
    </style></head><body>
    <form method="post">
      <h1>📱 SMS Portal</h1>
      <input name="u" placeholder="Username" autocomplete="username" autofocus>
      <input name="p" type="password" placeholder="Password" autocomplete="current-password">
      <button name="login" value="1">Sign in</button>
      <?php if (!empty($login_err)) echo '<div class="err">'.htmlspecialchars($login_err).'</div>'; ?>
    </form></body></html><?php
    exit;
}

/* ---------------------------------------------------- MAIN APP (UI) ---- */
?><!doctype html><html><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>SMS Portal</title>
<style>
  :root{--bg:#0b0f17;--panel:#111827;--panel2:#0f1522;--line:#1f2a3b;--txt:#e5e7eb;--mut:#8b97a8;
        --blue:#2563eb;--green:#16a34a;--in:#1f2937;--out:#2563eb}
  *{box-sizing:border-box}
  body{margin:0;height:100vh;display:flex;background:var(--bg);color:var(--txt);
       font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;overflow:hidden}
  /* sidebar */
  #side{width:320px;min-width:320px;border-right:1px solid var(--line);display:flex;flex-direction:column;background:var(--panel2)}
  #side header{padding:14px 16px;border-bottom:1px solid var(--line);display:flex;align-items:center;gap:8px}
  #side header b{font-size:15px;flex:1}
  #side header a,#side header button{background:#1b2740;border:0;color:var(--txt);border-radius:8px;
       padding:7px 10px;font-size:12px;cursor:pointer;text-decoration:none}
  #newBtn{background:var(--blue)!important}
  #threads{flex:1;overflow-y:auto}
  .thread{padding:12px 16px;border-bottom:1px solid var(--line);cursor:pointer;display:flex;flex-direction:column;gap:3px}
  .thread:hover{background:#13203a}
  .thread.active{background:#17263f}
  .thread .top{display:flex;justify-content:space-between;align-items:baseline;gap:8px}
  .thread .num{font-weight:600;font-size:14px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
  .thread .time{font-size:11px;color:var(--mut);white-space:nowrap}
  .thread .prev{font-size:12.5px;color:var(--mut);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
  .badge{background:var(--green);color:#fff;border-radius:11px;font-size:11px;padding:1px 7px;margin-left:6px}
  /* conversation */
  #main{flex:1;display:flex;flex-direction:column;min-width:0}
  #conhead{padding:14px 18px;border-bottom:1px solid var(--line);display:flex;align-items:center;gap:10px;background:var(--panel)}
  #conhead .num{font-weight:600;font-size:15px}
  #conhead .sub{font-size:12px;color:var(--mut)}
  #msgs{flex:1;overflow-y:auto;padding:18px;display:flex;flex-direction:column;gap:8px}
  .bubble{max-width:72%;padding:9px 13px;border-radius:15px;font-size:14px;line-height:1.35;word-wrap:break-word;white-space:pre-wrap}
  .bubble .m{font-size:10.5px;color:rgba(255,255,255,.55);margin-top:4px;text-align:right}
  .in{align-self:flex-start;background:var(--in);border-bottom-left-radius:4px}
  .out{align-self:flex-end;background:var(--out);border-bottom-right-radius:4px}
  .out.failed{background:#7f1d1d}
  #composer{border-top:1px solid var(--line);padding:12px 14px;display:flex;gap:10px;background:var(--panel)}
  #composer textarea{flex:1;resize:none;height:44px;max-height:120px;padding:11px 13px;border-radius:12px;
       border:1px solid var(--line);background:var(--bg);color:var(--txt);font-size:14px;font-family:inherit}
  #composer button{background:var(--blue);border:0;color:#fff;border-radius:12px;padding:0 20px;font-size:14px;font-weight:600;cursor:pointer}
  #composer button:disabled{opacity:.5;cursor:default}
  .empty{flex:1;display:flex;align-items:center;justify-content:center;color:var(--mut);font-size:14px;text-align:center;padding:20px}
  #toast{position:fixed;bottom:18px;left:50%;transform:translateX(-50%);background:#1e293b;border:1px solid var(--line);
       padding:10px 16px;border-radius:10px;font-size:13px;opacity:0;transition:.25s;pointer-events:none;z-index:20}
  #toast.show{opacity:1}
  @media(max-width:720px){
    #side{width:100%;min-width:0}
    body.viewing #side{display:none}
    body:not(.viewing) #main{display:none}
  }
</style></head><body>
  <div id="side">
    <header>
      <b>📱 SMS Portal</b>
      <button id="newBtn" title="New message">✎ New</button>
      <a href="?logout=1" title="Sign out">⎋</a>
    </header>
    <div id="threads"></div>
  </div>
  <div id="main">
    <div class="empty" id="emptyPane">Select a conversation, or start a new one with ✎ New.</div>
    <div id="conv" style="display:none;flex:1;flex-direction:column;min-height:0">
      <div id="conhead"><button id="backBtn" style="display:none;background:#1b2740;border:0;color:#fff;border-radius:8px;padding:7px 10px;cursor:pointer">‹</button>
        <div><div class="num" id="convNum"></div><div class="sub" id="convSub"></div></div></div>
      <div id="msgs"></div>
      <div id="composer">
        <textarea id="box" placeholder="Type a message…" rows="1"></textarea>
        <button id="sendBtn">Send</button>
      </div>
    </div>
  </div>
  <div id="toast"></div>
<script>
const $ = s => document.querySelector(s);
let current = null;      // current thread number
let lastMaxId = 0;       // highest message id we've seen (for polling)
let threadsCache = [];

function toast(t){ const el=$('#toast'); el.textContent=t; el.classList.add('show'); setTimeout(()=>el.classList.remove('show'),2600); }
function fmt(ts){ if(!ts) return ''; const d=new Date(ts*1000), n=new Date();
  const sameDay=d.toDateString()===n.toDateString();
  return sameDay ? d.toLocaleTimeString([], {hour:'2-digit',minute:'2-digit'})
                 : d.toLocaleDateString([], {month:'short',day:'numeric'})+' '+d.toLocaleTimeString([], {hour:'2-digit',minute:'2-digit'}); }
function esc(s){ const d=document.createElement('div'); d.textContent=s; return d.innerHTML; }

async function loadThreads(){
  const r = await fetch('?api=threads'); if(r.status===401){location='?';return;}
  const j = await r.json(); threadsCache=j.threads; lastMaxId=Math.max(lastMaxId,j.maxid||0);
  const box=$('#threads'); box.innerHTML='';
  if(!j.threads.length){ box.innerHTML='<div class="empty" style="padding:30px">No messages yet.</div>'; }
  for(const t of j.threads){
    const d=document.createElement('div'); d.className='thread'+(t.number===current?' active':'');
    d.onclick=()=>openThread(t.number);
    const pfx = t.dir==='out' ? 'You: ' : '';
    d.innerHTML=`<div class="top"><span class="num">${esc(t.number||'(unknown)')}</span><span class="time">${fmt(t.ts)}</span></div>
      <div class="prev">${esc(pfx)}${esc(t.last||'')}${t.unread?`<span class="badge">${t.unread}</span>`:''}</div>`;
    box.appendChild(d);
  }
}

async function openThread(num){
  current=num; document.body.classList.add('viewing');
  $('#emptyPane').style.display='none'; $('#conv').style.display='flex';
  $('#convNum').textContent=num||'(unknown)'; $('#convSub').textContent='';
  $('#backBtn').style.display = window.innerWidth<=720 ? 'block':'none';
  const r=await fetch('?api=thread&number='+encodeURIComponent(num)); const j=await r.json();
  renderMsgs(j.messages); loadThreads();
}

function renderMsgs(msgs){
  const m=$('#msgs'); m.innerHTML='';
  for(const x of msgs){ m.appendChild(bubble(x)); if(x.id>lastMaxId) lastMaxId=x.id; }
  m.scrollTop=m.scrollHeight;
}
function bubble(x){
  const b=document.createElement('div');
  b.className='bubble '+(x.dir==='out'?('out'+(x.status==='failed'?' failed':'')):'in');
  b.dataset.id=x.id;
  const meta = x.dir==='out'
     ? fmt(x.ts)+(x.status==='failed'?' · failed':(x.status==='sent'?' · sent':''))
     : fmt(x.ts);
  b.innerHTML=esc(x.content)+`<div class="m">${esc(meta)}</div>`;
  return b;
}

async function send(){
  const box=$('#box'); const text=box.value.trim(); if(!text||current===null) return;
  $('#sendBtn').disabled=true;
  const fd=new FormData(); fd.append('number',current); fd.append('content',text);
  try{
    const r=await fetch('?api=send',{method:'POST',body:fd}); const j=await r.json();
    box.value=''; box.style.height='44px';
    // optimistic append
    $('#msgs').appendChild(bubble({id:j.id,dir:'out',content:text,ts:j.ts,status:j.ok?'sent':'failed'}));
    $('#msgs').scrollTop=$('#msgs').scrollHeight;
    if(j.id>lastMaxId) lastMaxId=j.id;
    if(!j.ok) toast('Send failed: '+(j.error||'gateway error'));
    loadThreads();
  }catch(e){ toast('Network error'); }
  $('#sendBtn').disabled=false; box.focus();
}

async function poll(){
  try{
    const r=await fetch('?api=poll&after='+lastMaxId); if(r.status===401) return;
    const j=await r.json();
    if(j.messages && j.messages.length){
      let newInbound=false;
      for(const x of j.messages){
        if(x.id>lastMaxId) lastMaxId=x.id;
        if(current!==null && x.number===current){
          // append to open thread if not already shown
          if(!$('#msgs').querySelector('[data-id="'+x.id+'"]')){
            $('#msgs').appendChild(bubble(x)); $('#msgs').scrollTop=$('#msgs').scrollHeight;
          }
          if(x.dir==='in'){ fetch('?api=thread&number='+encodeURIComponent(current)); } // mark read
        }
        if(x.dir==='in') newInbound=true;
      }
      loadThreads();
      if(newInbound) toast('New message received');
    } else if(j.maxid>lastMaxId){ lastMaxId=j.maxid; loadThreads(); }
  }catch(e){}
}

/* new message composer */
$('#newBtn').onclick=()=>{
  const n=prompt('Send to (phone number, e.g. +968… or 0096…):');
  if(n && n.trim()){ openThread(n.trim()); setTimeout(()=>$('#box').focus(),100); }
};
$('#backBtn').onclick=()=>{ document.body.classList.remove('viewing'); current=null; loadThreads(); };
$('#sendBtn').onclick=send;
$('#box').addEventListener('keydown',e=>{ if(e.key==='Enter'&&!e.shiftKey){e.preventDefault();send();} });
$('#box').addEventListener('input',function(){ this.style.height='44px'; this.style.height=Math.min(this.scrollHeight,120)+'px'; });

loadThreads();
setInterval(poll, 5000);   // auto-refresh every 5s
</script>
</body></html>
