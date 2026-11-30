@extends('layouts.app')
@section('title', 'Inbox')

@section('content')
<div class="flex items-center justify-between mb-4">
    <h1 class="text-xl font-semibold">Inbox</h1>
    <div class="flex items-center gap-3">
        @if ($devices->count() > 1)
            <select id="deviceSel" class="text-sm rounded-lg border-slate-300">
                @foreach ($devices as $d)
                    <option value="{{ $d->id }}">{{ $d->name ?: 'Device '.$d->id }}</option>
                @endforeach
            </select>
        @elseif ($devices->count() === 1)
            <span class="text-sm text-slate-500">{{ $devices->first()->name ?: 'Device '.$devices->first()->id }}</span>
            <input type="hidden" id="deviceSel" value="{{ $devices->first()->id }}">
        @endif
        <button id="newBtn" class="text-sm font-medium rounded-lg bg-indigo-600 text-white px-3 py-2 hover:bg-indigo-700">✎ New message</button>
    </div>
</div>

@if ($devices->isEmpty())
    <div class="mb-4 rounded-lg bg-amber-50 border border-amber-200 px-4 py-3 text-sm text-amber-800">
        No device is registered yet. Install the app and sign in — the phone with the SIM is what sends and receives. You can read this inbox now, but sending needs a device.
    </div>
@endif

<div class="bg-white rounded-xl border border-slate-200 overflow-hidden flex" style="height:70vh">
    <!-- conversation list -->
    <div class="w-full sm:w-80 border-r border-slate-200 flex flex-col" id="sideCol">
        <div class="px-4 py-2 text-xs uppercase tracking-wide text-slate-400 border-b border-slate-100">Conversations</div>
        <div id="threads" class="flex-1 overflow-y-auto"></div>
    </div>
    <!-- conversation -->
    <div class="flex-1 flex-col min-w-0 hidden sm:flex" id="mainCol">
        <div id="emptyPane" class="flex-1 flex items-center justify-center text-slate-400 text-sm px-6 text-center">
            Pick a conversation, or start one with ✎ New message.
        </div>
        <div id="conv" class="flex-1 flex-col min-h-0 hidden">
            <div class="px-4 py-3 border-b border-slate-200 flex items-center gap-2">
                <button id="backBtn" class="sm:hidden rounded-lg bg-slate-100 px-2 py-1">‹</button>
                <div class="font-semibold" id="convNum"></div>
            </div>
            <div id="msgs" class="flex-1 overflow-y-auto p-4 space-y-2 bg-slate-50"></div>
            <div class="border-t border-slate-200 p-3 flex gap-2">
                <textarea id="box" rows="1" placeholder="Type a message…"
                    class="flex-1 resize-none rounded-xl border-slate-300 text-sm" style="max-height:120px"></textarea>
                <button id="sendBtn" class="rounded-xl bg-indigo-600 text-white px-5 font-medium hover:bg-indigo-700">Send</button>
            </div>
        </div>
    </div>
</div>

<!-- New-message modal (in-page; no browser prompt) -->
<div id="newModal" class="fixed inset-0 bg-black/50 hidden items-center justify-center z-30">
    <div class="bg-white rounded-xl p-5 w-80 max-w-[90vw]">
        <h3 class="font-semibold mb-4">New message</h3>
        <label class="block text-xs uppercase tracking-wide text-slate-400 mb-1">To</label>
        <input id="newNum" placeholder="Phone number, e.g. +968…" inputmode="tel" autocomplete="off"
            class="w-full rounded-lg border-slate-300 text-sm mb-4">
        <div class="flex justify-end gap-2">
            <button id="newCancel" class="rounded-lg bg-slate-100 px-4 py-2 text-sm font-medium">Cancel</button>
            <button id="newStart" class="rounded-lg bg-indigo-600 text-white px-4 py-2 text-sm font-medium">Start</button>
        </div>
    </div>
</div>

<div id="toast" class="fixed bottom-5 left-1/2 -translate-x-1/2 bg-slate-800 text-white text-sm px-4 py-2 rounded-lg opacity-0 transition pointer-events-none z-40"></div>

<script>
const CSRF = '{{ csrf_token() }}';
const URL_THREADS = '{{ route('inbox.threads') }}';
const URL_THREAD  = '{{ route('inbox.thread') }}';
const URL_POLL    = '{{ route('inbox.poll') }}';
const URL_SEND    = '{{ route('inbox.send') }}';
const HAS_DEVICE  = {{ $devices->isEmpty() ? 'false' : 'true' }};

const $ = s => document.querySelector(s);
let current = null;   // current peer
let lastMaxId = 0;

function deviceId(){ const el = document.getElementById('deviceSel'); return el ? el.value : null; }
function toast(t){ const e=$('#toast'); e.textContent=t; e.style.opacity='1'; setTimeout(()=>e.style.opacity='0',2600); }
function esc(s){ const d=document.createElement('div'); d.textContent=s??''; return d.innerHTML; }
function fmt(ts){ if(!ts) return ''; const d=new Date(ts*1000),n=new Date(); const sd=d.toDateString()===n.toDateString();
  return sd ? d.toLocaleTimeString([], {hour:'2-digit',minute:'2-digit'})
            : d.toLocaleDateString([], {month:'short',day:'numeric'})+' '+d.toLocaleTimeString([], {hour:'2-digit',minute:'2-digit'}); }

async function loadThreads(){
  const r = await fetch(URL_THREADS, {headers:{'Accept':'application/json'}});
  if(r.status===419||r.status===401){ location.reload(); return; }
  const j = await r.json(); lastMaxId = Math.max(lastMaxId, j.maxid||0);
  const box = $('#threads'); box.innerHTML='';
  if(!j.threads.length){ box.innerHTML='<div class="p-6 text-sm text-slate-400 text-center">No conversations yet.</div>'; return; }
  for(const t of j.threads){
    const active = t.peer===current;
    const d=document.createElement('div');
    d.className='px-4 py-3 border-b border-slate-100 cursor-pointer '+(active?'bg-indigo-50':'hover:bg-slate-50');
    d.onclick=()=>openThread(t.peer);
    const pfx = t.dir==='out' ? 'You: ' : '';
    d.innerHTML=`<div class="flex justify-between items-baseline gap-2">
        <span class="font-medium text-sm truncate">${esc(t.peer||'(unknown)')}</span>
        <span class="text-xs text-slate-400 whitespace-nowrap">${fmt(t.ts)}</span></div>
      <div class="text-xs text-slate-500 truncate">${esc(pfx)}${esc(t.last)}
        ${t.unread?`<span class="ml-1 inline-block bg-emerald-500 text-white rounded-full px-2 text-[11px]">${t.unread}</span>`:''}</div>`;
    box.appendChild(d);
  }
}

async function openThread(peer){
  current = peer;
  $('#emptyPane').classList.add('hidden');
  $('#conv').classList.remove('hidden'); $('#conv').classList.add('flex');
  $('#mainCol').classList.remove('hidden'); $('#mainCol').classList.add('flex');
  if(window.innerWidth < 640){ $('#sideCol').classList.add('hidden'); }
  $('#convNum').textContent = peer || '(unknown)';
  const r = await fetch(URL_THREAD+'?peer='+encodeURIComponent(peer), {headers:{'Accept':'application/json'}});
  const j = await r.json(); renderMsgs(j.messages); loadThreads();
}

function renderMsgs(msgs){ const m=$('#msgs'); m.innerHTML=''; for(const x of msgs){ m.appendChild(bubble(x)); if(x.id>lastMaxId)lastMaxId=x.id; } m.scrollTop=m.scrollHeight; }
function bubble(x){
  const out = x.dir==='out';
  const w=document.createElement('div'); w.className='flex '+(out?'justify-end':'justify-start'); w.dataset.id=x.id;
  const failed = x.status==='failed';
  const base = out ? (failed?'bg-rose-600 text-white':'bg-indigo-600 text-white') : 'bg-white border border-slate-200 text-slate-800';
  let meta = fmt(x.ts);
  if(out){ meta += x.status==='failed'?' · failed' : x.status==='sent'?' · sent' : x.status==='queued'||x.status==='sending'?' · sending…' : ''; }
  w.innerHTML=`<div class="max-w-[72%] rounded-2xl px-3 py-2 text-sm whitespace-pre-wrap ${base}">
      ${esc(x.body)}<div class="text-[10px] opacity-70 mt-1 text-right">${esc(meta)}</div></div>`;
  return w;
}

async function send(){
  const box=$('#box'); const text=box.value.trim(); if(!text||!current) return;
  if(!HAS_DEVICE){ toast('No device registered — sign in on the app first.'); return; }
  $('#sendBtn').disabled=true;
  try{
    const r=await fetch(URL_SEND,{method:'POST',headers:{'X-CSRF-TOKEN':CSRF,'Accept':'application/json','Content-Type':'application/json'},
      body:JSON.stringify({to:current, body:text, device_id:deviceId()})});
    const j=await r.json();
    if(j.ok){ box.value=''; box.style.height='auto'; $('#msgs').appendChild(bubble(j.message)); $('#msgs').scrollTop=$('#msgs').scrollHeight; if(j.message.id>lastMaxId)lastMaxId=j.message.id; loadThreads(); }
    else { toast(j.error||'Could not queue message'); }
  }catch(e){ toast('Network error'); }
  $('#sendBtn').disabled=false; box.focus();
}

async function poll(){
  try{
    const r=await fetch(URL_POLL+'?after='+lastMaxId, {headers:{'Accept':'application/json'}}); if(!r.ok) return;
    const j=await r.json();
    if(j.messages && j.messages.length){
      let newIn=false;
      for(const x of j.messages){
        if(x.id>lastMaxId)lastMaxId=x.id;
        if(current!==null && x.peer===current && !$('#msgs').querySelector('[data-id="'+x.id+'"]')){
          $('#msgs').appendChild(bubble(x)); $('#msgs').scrollTop=$('#msgs').scrollHeight;
        }
        if(x.dir==='in')newIn=true;
      }
      loadThreads();
      if(newIn)toast('New message received');
    } else if(j.maxid>lastMaxId){ lastMaxId=j.maxid; loadThreads(); }
  }catch(e){}
}

// new-message modal
function openNew(){ $('#newNum').value=''; $('#newModal').classList.remove('hidden'); $('#newModal').classList.add('flex'); setTimeout(()=>$('#newNum').focus(),50); }
function closeNew(){ $('#newModal').classList.add('hidden'); $('#newModal').classList.remove('flex'); }
function startNew(){ const n=$('#newNum').value.trim(); if(!n){ $('#newNum').focus(); return; } closeNew(); openThread(n); setTimeout(()=>$('#box').focus(),100); }

$('#newBtn').onclick=openNew;
$('#newCancel').onclick=closeNew;
$('#newStart').onclick=startNew;
$('#newNum').addEventListener('keydown',e=>{ if(e.key==='Enter'){ e.preventDefault(); startNew(); }});
$('#newModal').addEventListener('click',e=>{ if(e.target===$('#newModal')) closeNew(); });
const backBtn=$('#backBtn'); if(backBtn) backBtn.onclick=()=>{ current=null; $('#sideCol').classList.remove('hidden'); $('#conv').classList.add('hidden'); loadThreads(); };
$('#sendBtn').onclick=send;
$('#box').addEventListener('keydown',e=>{ if(e.key==='Enter'&&!e.shiftKey){ e.preventDefault(); send(); }});
$('#box').addEventListener('input',function(){ this.style.height='auto'; this.style.height=Math.min(this.scrollHeight,120)+'px'; });

loadThreads();
setInterval(poll, 5000);
</script>
@endsection
