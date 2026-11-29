/* Portal assistant: chat panel, actions (open a page / confirm a remark), voice in (Gemini transcribes) and voice out (browser speech). */
(function () {
  'use strict';
  var root = document.getElementById('pms-assistant');
  if (!root) return;
  var api = root.dataset.api, csrf = root.dataset.csrf, firstName = root.dataset.name || '', botName = root.dataset.bot || 'Assistant', avatar = root.dataset.avatar || '', hero = root.dataset.hero || avatar;
  var chips = []; try { chips = JSON.parse(root.dataset.chips || '[]'); } catch (e) {}
  var fab = root.querySelector('.ai-fab'), panel = root.querySelector('.ai-panel'), msgs = root.querySelector('.ai-msgs');
  var form = root.querySelector('.ai-input'), ta = form.querySelector('textarea'), mic = form.querySelector('.ai-mic'), send = form.querySelector('.ai-send');
  var recBar = form.querySelector('.ai-rec'), recT = form.querySelector('.ai-rec-t'), recL = form.querySelector('.ai-rec-l');
  var face = root.querySelector('.ai-face'), statusEl = root.querySelector('.ai-status');
  var voiceBtn = root.querySelector('[data-ai="voice"]'), expandBtn = root.querySelector('[data-ai="expand"]');
  var loaded = false, busy = false, pendingGo = null;
  var store = { get: function (k) { try { return localStorage.getItem(k); } catch (e) { return null; } }, set: function (k, v) { try { localStorage.setItem(k, v); } catch (e) {} } };
  var IDLE = 'Online';

  function post(data) {
    var body = data instanceof FormData ? data : (function () { var f = new FormData(); Object.keys(data).forEach(function (k) { f.append(k, data[k]); }); return f; })();
    body.append('_csrf', csrf);
    body.append('page', (document.title || '') + ' (' + location.pathname.split('/').slice(-2).join('/') + ')');
    return fetch(api, { method: 'POST', body: body, credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf, 'Accept': 'application/json' } })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'The server sent an unexpected reply (' + r.status + ').' }; }); })
      .catch(function () { return { ok: false, error: 'No internet connection. Please try again.' }; });
  }

  // ---- safe, tiny markdown: **bold**, *italic*, `code`, [text](internal link), lists, headings, line breaks
  function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function isInternal(h) { return /^\/(?!\/)/.test(h) || /^(admin|officer|student|account)\//.test(h) || h.indexOf(location.origin + '/') === 0; }
  function inline(s) {
    s = esc(s);
    s = s.replace(/\*\*([^*]+)\*\*/g, '<b>$1</b>');
    s = s.replace(/(^|[^*])\*([^*\n]+)\*/g, '$1<i>$2</i>');
    s = s.replace(/`([^`]+)`/g, '<code>$1</code>');
    s = s.replace(/\[([^\]]+)\]\(([^)\s]+)\)/g, function (m, t, href) { var h = href.replace(/&amp;/g, '&'); return isInternal(h) ? '<a href="' + esc(h) + '">' + t + '</a>' : t; });
    return s;
  }
  function md(text) {
    var lines = String(text).split(/\r?\n/), html = '', list = null;
    function close() { if (list) { html += '</' + list + '>'; list = null; } }
    lines.forEach(function (ln) {
      var b = ln.match(/^\s*[-*•]\s+(.*)$/), n = ln.match(/^\s*\d+[.)]\s+(.*)$/);
      if (b || n) { var want = b ? 'ul' : 'ol'; if (list !== want) { close(); html += '<' + want + '>'; list = want; } html += '<li>' + inline((b || n)[1]) + '</li>'; return; }
      close();
      if (/^\s*#{1,4}\s+/.test(ln)) { html += '<p><b>' + inline(ln.replace(/^\s*#{1,4}\s+/, '')) + '</b></p>'; return; }
      if (ln.trim() === '') return;
      html += '<p>' + inline(ln) + '</p>';
    });
    close();
    return html;
  }
  function plain(text) { return String(text).replace(/\[([^\]]+)\]\([^)]+\)/g, '$1').replace(/[*_`#>]/g, '').replace(/^\s*[-•]\s+/gm, '').replace(/\s+/g, ' ').trim(); }

  function scroll() { msgs.scrollTop = msgs.scrollHeight; }
  function row(role, extra) {
    var r = document.createElement('div'); r.className = 'ai-row ' + role + (extra ? ' ' + extra : '');
    if (role !== 'me') { var a = document.createElement('img'); a.className = 'ai-ava'; a.src = avatar; a.alt = ''; r.appendChild(a); }
    var m = document.createElement('div'); m.className = 'ai-msg'; r.appendChild(m);
    msgs.appendChild(r); return m;
  }
  function bubble(role, text, extra) {
    var m = row(role === 'user' ? 'me' : 'bot', extra);
    if (role === 'user') m.textContent = text; else m.innerHTML = md(text);
    scroll(); return m;
  }
  function welcome() {
    msgs.innerHTML = '';
    var w = document.createElement('div'); w.className = 'ai-welcome';
    w.innerHTML = '<img class="ai-hero" src="' + esc(hero) + '" alt="">' +
      '<h3>Hello' + (firstName ? ', ' + esc(firstName) : '') + '</h3>' +
      '<p>I am <b>' + esc(botName) + '</b>, the ScholarshipHive portal assistant. Ask about your students, pending work or reports, or say <i>"Open my sheet"</i>. You can type or use the microphone.</p>';
    var c = document.createElement('div'); c.className = 'ai-chips';
    chips.forEach(function (t) {
      var ico = Array.isArray(t) ? t[0] : '💬', txt = Array.isArray(t) ? t[1] : t;
      var b = document.createElement('button'); b.type = 'button'; b.innerHTML = '<span>' + esc(ico) + '</span>' + esc(txt);
      b.addEventListener('click', function () { ask(txt); }); c.appendChild(b);
    });
    w.appendChild(c); msgs.appendChild(w); msgs.scrollTop = 0;
  }
  function typing(on) {
    var t = msgs.querySelector('.ai-typing');
    if (on && !t) { var m = row('bot', 'ai-typing'); m.innerHTML = '<i></i><i></i><i></i>'; m.setAttribute('aria-label', 'Preparing an answer'); t = m.parentNode; scroll(); }
    if (!on && t) t.remove();
  }
  function setBusy(b, label) {
    busy = b; send.disabled = b; ta.disabled = b && !recording; root.classList.toggle('is-busy', b);
    statusEl.textContent = b ? (label || 'Working on it') : IDLE;
  }

  // ---- actions under a reply
  function actionsFor(msgEl, actions, fresh) {
    if (!actions || !actions.length) return;
    var box = document.createElement('div'); box.className = 'ai-acts'; msgEl.appendChild(box);
    actions.forEach(function (a, i) {
      if (a.type === 'open' || a.type === 'link') box.appendChild(openCard(a, fresh && a.type === 'open' && i === 0));
      else if (a.type === 'confirm') box.appendChild(confirmCard(a));
    });
    scroll();
  }
  function openCard(a, autoGo) {
    var c = document.createElement('div'); c.className = 'ai-act' + (autoGo ? ' is-open' : '');
    c.innerHTML = '<span class="ai-act-ico">↗</span><span class="ai-act-txt"><b></b><small></small></span>';
    c.querySelector('b').textContent = a.label || 'Page';
    c.querySelector('small').textContent = autoGo ? 'Opening…' : 'Open this page';
    var go = document.createElement('a'); go.className = 'ai-btn'; go.href = a.url; go.textContent = 'Open';
    go.addEventListener('click', keepOpen);
    c.appendChild(go);
    if (autoGo) {
      var stop = document.createElement('button'); stop.type = 'button'; stop.className = 'ai-btn ghost'; stop.textContent = 'Stop';
      stop.addEventListener('click', function () { cancelGo(); c.classList.add('is-stopped'); c.querySelector('small').textContent = 'Stopped. Use Open when you are ready.'; stop.remove(); });
      c.appendChild(stop);
      cancelGo();
      var wait = speaking() ? 2600 : 1600; c.style.setProperty('--ai-go', wait + 'ms');
      pendingGo = setTimeout(function () { pendingGo = null; keepOpen(); location.href = a.url; }, wait);
    }
    return c;
  }
  // on a computer the chat stays open on the next page; on a phone the page itself is shown
  function keepOpen() { store.set('ai-open', window.innerWidth > 900 ? '1' : '0'); }
  function cancelGo() { if (pendingGo) { clearTimeout(pendingGo); pendingGo = null; } }
  function confirmCard(a) {
    var c = document.createElement('div'); c.className = 'ai-act is-confirm';
    if (a.done || !a.token) {
      c.classList.add('is-done');
      c.innerHTML = '<span class="ai-act-ico">✎</span><span class="ai-act-txt"><b></b><small>This request is closed.</small><q></q></span>';
      c.querySelector('b').textContent = a.label || 'Remark';
      c.querySelector('q').textContent = a.preview || '';
      return c;
    }
    c.innerHTML = '<span class="ai-act-ico">✎</span><span class="ai-act-txt"><b></b><small>Not saved yet. Press Confirm to save.</small><q></q></span>';
    c.querySelector('b').textContent = a.label || 'Confirm';
    c.querySelector('q').textContent = a.preview || '';
    var ok = document.createElement('button'); ok.type = 'button'; ok.className = 'ai-btn'; ok.textContent = '✓ Confirm';
    var no = document.createElement('button'); no.type = 'button'; no.className = 'ai-btn ghost'; no.textContent = 'Cancel';
    ok.addEventListener('click', function () {
      ok.disabled = no.disabled = true; ok.textContent = 'Saving…';
      post({ action: 'confirm', token: a.token }).then(function (r) {
        c.classList.add('is-done'); ok.remove(); no.remove();
        c.querySelector('small').textContent = r.ok ? '✓ Saved' : (r.error || 'Not saved');
        if (r.ok) { var m = bubble('bot', r.message || 'Done.'); if (r.url) actionsFor(m, [{ type: 'link', url: r.url, label: 'View remarks' }], false); }
        else bubble('bot', r.error || 'The remark was not saved.', 'err');
      });
    });
    no.addEventListener('click', function () { c.classList.add('is-done'); ok.remove(); no.remove(); c.querySelector('small').textContent = 'Cancelled. Nothing was saved.'; });
    c.appendChild(ok); c.appendChild(no);
    return c;
  }

  // ---- voice out (browser speech): on when the person turns it on, or when they asked by voice
  var synth = window.speechSynthesis, voiceOn = store.get('ai-voice') === '1', spokeByVoice = false;
  function speaking() { return !!(synth && synth.speaking); }
  function pickVoice(text) {
    if (!synth) return null;
    var urdu = /[\u0600-\u06FF]/.test(text || '');
    var vs = synth.getVoices() || [], pref = urdu ? ['ur-PK', 'ur', 'hi-IN', 'en-IN'] : ['en-GB', 'en-IN', 'en-US', 'en'];
    for (var i = 0; i < pref.length; i++) for (var j = 0; j < vs.length; j++) if ((vs[j].lang || '').toLowerCase().indexOf(pref[i].toLowerCase()) === 0) return vs[j];
    return vs[0] || null;
  }
  function speak(text) {
    if (!synth || !(voiceOn || spokeByVoice)) return;
    spokeByVoice = false;
    try {
      synth.cancel();
      var u = new SpeechSynthesisUtterance(plain(text).slice(0, 600)), v = pickVoice(text);
      if (v) { u.voice = v; u.lang = v.lang; }
      u.rate = 1.02; u.pitch = 1.0;
      u.onstart = function () { face.classList.add('is-talking'); };
      u.onend = u.onerror = function () { face.classList.remove('is-talking'); };
      synth.speak(u);
    } catch (e) {}
  }
  function setVoice(on) { voiceOn = on; store.set('ai-voice', on ? '1' : '0'); voiceBtn.setAttribute('aria-pressed', on ? 'true' : 'false'); if (!on && synth) { synth.cancel(); face.classList.remove('is-talking'); } }
  if (!synth) voiceBtn.hidden = true; else { setVoice(voiceOn); if (synth.onvoiceschanged !== undefined) synth.onvoiceschanged = function () {}; }
  voiceBtn.addEventListener('click', function () { setVoice(!voiceOn); });

  function ask(text) {
    text = (text || '').trim();
    if (!text || busy) return;
    cancelGo();
    var w = msgs.querySelector('.ai-welcome'); if (w) w.remove();
    bubble('user', text); ta.value = ''; autosize();
    setBusy(true); typing(true);
    post({ action: 'chat', message: text }).then(function (r) {
      typing(false); setBusy(false);
      if (r.ok) { var m = bubble('bot', r.reply); actionsFor(m, r.actions, true); speak(r.reply); }
      else bubble('bot', r.error || 'Something went wrong. Please try again.', 'err');
      if (!('ontouchstart' in window)) ta.focus();
    });
  }

  // ---- history: shows earlier messages with their buttons; if an answer is still being prepared
  // (the person moved to another page while it was thinking), show the dots and wait for it
  var pollT = null, pollUntil = 0;
  function renderHistory(r) {
    msgs.innerHTML = '';
    (r.messages || []).forEach(function (m) {
      if (m.role === 'user') bubble('user', m.text);
      else { var el = bubble('bot', m.text, m.error ? 'err' : ''); actionsFor(el, m.actions, false); }
    });
    if (!(r.messages || []).length) welcome();
  }
  function loadHistory() {
    post({ action: 'history' }).then(function (r) {
      if (!r.ok) return;
      if (r.messages && r.messages.length) renderHistory(r);
      if (r.pending) waitForAnswer();
    });
  }
  function waitForAnswer() {
    if (!pollUntil) pollUntil = Date.now() + 150000;
    setBusy(true); typing(true);
    clearTimeout(pollT);
    pollT = setTimeout(function () {
      post({ action: 'history' }).then(function (r) {
        if (r.ok && !r.pending) {
          pollUntil = 0; setBusy(false); renderHistory(r);
          var last = (r.messages || [])[r.messages.length - 1];
          if (last && last.role !== 'user' && !last.error) speak(last.text);
        } else if (Date.now() < pollUntil) waitForAnswer();
        else { pollUntil = 0; typing(false); setBusy(false); }
      });
    }, 2500);
  }

  function open() {
    panel.hidden = false; root.classList.add('is-open'); root.classList.remove('is-greet'); fab.setAttribute('aria-expanded', 'true'); store.set('ai-open', '1');
    if (!loaded) {
      loaded = true; welcome(); loadHistory();
    }
    setTimeout(function () { autosize(); if (!('ontouchstart' in window)) ta.focus(); if (msgs.querySelector('.ai-welcome')) msgs.scrollTop = 0; else scroll(); }, 60);
  }
  function close() { panel.hidden = true; root.classList.remove('is-open'); fab.setAttribute('aria-expanded', 'false'); store.set('ai-open', '0'); cancelGo(); if (recording) stopRec(true); if (synth) synth.cancel(); }
  fab.addEventListener('click', function () { panel.hidden ? open() : close(); });
  root.querySelector('[data-ai="close"]').addEventListener('click', close);
  root.querySelector('[data-ai="clear"]').addEventListener('click', function () { if (busy) return; cancelGo(); post({ action: 'clear' }).then(function () { welcome(); }); });
  function setWide(on) { root.classList.toggle('is-wide', on); store.set('ai-wide', on ? '1' : '0'); expandBtn.title = on ? 'Make smaller' : 'Expand'; }
  expandBtn.addEventListener('click', function () { setWide(!root.classList.contains('is-wide')); scroll(); });
  if (store.get('ai-wide') === '1') setWide(true);
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !panel.hidden) close(); });

  function autosize() { ta.style.height = 'auto'; ta.style.height = Math.min(ta.scrollHeight, 140) + 'px'; }
  ta.addEventListener('input', autosize);
  ta.addEventListener('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); ask(ta.value); } });
  form.addEventListener('submit', function (e) { e.preventDefault(); ask(ta.value); });

  // ---- voice in: record -> Gemini transcribes -> sent straight away (and the reply is spoken)
  var recording = false, recorder = null, chunks = [], stream = null, t0 = 0, timer = null, cancelled = false;
  var MAX_SEC = 90;
  function pickMime() {
    var opts = ['audio/webm;codecs=opus', 'audio/webm', 'audio/ogg;codecs=opus', 'audio/mp4'];
    for (var i = 0; i < opts.length; i++) if (window.MediaRecorder && MediaRecorder.isTypeSupported && MediaRecorder.isTypeSupported(opts[i])) return opts[i];
    return '';
  }
  function startRec() {
    if (!navigator.mediaDevices || !window.MediaRecorder) { bubble('bot', 'Voice input is not supported in this browser. Please use Chrome or Edge.', 'err'); return; }
    if (synth) synth.cancel();
    navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true } }).then(function (s) {
      stream = s; chunks = []; cancelled = false;
      var mime = pickMime(); recorder = mime ? new MediaRecorder(s, { mimeType: mime }) : new MediaRecorder(s);
      recorder.ondataavailable = function (e) { if (e.data && e.data.size) chunks.push(e.data); };
      recorder.onstop = function () {
        stream.getTracks().forEach(function (t) { t.stop(); });
        if (cancelled) return;
        transcribe(new Blob(chunks, { type: recorder.mimeType || 'audio/webm' }));
      };
      recorder.start(); recording = true; t0 = Date.now(); root.classList.add('is-rec'); recBar.hidden = false; recL.textContent = 'Listening — tap the mic to stop';
      statusEl.textContent = 'Listening';
      mic.setAttribute('aria-label', 'Stop recording'); tick(); timer = setInterval(tick, 250);
    }).catch(function () { bubble('bot', 'Microphone permission was not given. Please allow the microphone in your browser and try again.', 'err'); });
  }
  function tick() {
    var s = Math.floor((Date.now() - t0) / 1000); recT.textContent = Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2);
    if (s >= MAX_SEC) stopRec(false);
  }
  function stopRec(cancel) {
    if (!recording) return; cancelled = !!cancel; recording = false; clearInterval(timer);
    root.classList.remove('is-rec'); mic.setAttribute('aria-label', 'Speak your question');
    if (cancel) { recBar.hidden = true; statusEl.textContent = IDLE; } else recL.textContent = 'Converting your voice to text…';
    try { recorder.stop(); } catch (e) {}
  }
  function transcribe(blob) {
    setBusy(true, 'Listening'); root.classList.add('is-stt');
    var f = new FormData(); f.append('action', 'transcribe'); f.append('mime', blob.type || 'audio/webm'); f.append('audio', blob, 'voice.webm');
    post(f).then(function (r) {
      setBusy(false); root.classList.remove('is-stt'); recBar.hidden = true;
      if (r.ok && r.text) { spokeByVoice = true; ask((ta.value ? ta.value.trim() + ' ' : '') + r.text); }
      else bubble('bot', r.error || 'Your voice was not clear. Please try again.', 'err');
    });
  }
  mic.addEventListener('click', function () { if (busy && !recording) return; recording ? stopRec(false) : startRec(); });

  // ---- after "add a student" the assistant lands on the students page with #ai-add-student: open the Add Student form
  if (location.hash === '#ai-add-student') {
    setTimeout(function () { var b = document.querySelector('[data-qa-open]'); if (b) b.click(); try { history.replaceState(null, '', location.pathname + location.search); } catch (e) {} }, 300);
  }
  if (store.get('ai-open') === '1' && window.innerWidth > 900) open();
  else {
    var greeted = null; try { greeted = sessionStorage.getItem('ai-greeted'); } catch (e) {}
    if (!greeted) { setTimeout(function () { root.classList.add('is-greet'); setTimeout(function () { root.classList.remove('is-greet'); }, 4500); }, 1500); try { sessionStorage.setItem('ai-greeted', '1'); } catch (e) {} }
  }
})();
