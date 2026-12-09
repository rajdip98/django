/*!
 * LeadVoice widget v2 — add to any page, just before </body>:
 *   <script src="https://YOUR-LEADVOICE-SERVER/widget.js" defer></script>
 *
 * Optional attributes on the <script> tag:
 *   data-position="bottom-center" | "bottom-right" | "bottom-left"   (default bottom-center)
 *   data-label="Talk to us"         launcher text
 *   data-open="true"                open the panel on page load
 *   data-color="#4f46e5"            accent colour (overrides server setting)
 */
(function () {
  "use strict";
  if (window.__leadvoiceLoaded) return;
  window.__leadvoiceLoaded = true;

  var script =
    document.currentScript ||
    document.querySelector('script[src*="widget.js"]');
  var API = new URL(script.src, location.href).origin;
  var opts = {
    position: script.getAttribute("data-position") || "bottom-center",
    label: script.getAttribute("data-label") || "Talk to us",
    open: script.getAttribute("data-open") === "true",
    color: script.getAttribute("data-color") || "",
  };

  var SESSION_KEY = "leadvoice_session";
  var state = {
    sessionId: sessionStorage.getItem(SESSION_KEY) || "",
    config: null,
    voiceOn: localStorage.getItem("leadvoice_voice") !== "off",
    listening: false,
    handsFree: false,
    busy: false,
    audio: null,
    recognition: null,
  };

  var ICONS = {
    mic: '<svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor"><path d="M12 14a3 3 0 0 0 3-3V5a3 3 0 0 0-6 0v6a3 3 0 0 0 3 3zm5-3a5 5 0 0 1-10 0H5a7 7 0 0 0 6 6.92V21h2v-3.08A7 7 0 0 0 19 11h-2z"/></svg>',
    send: '<svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor"><path d="M2 21l21-9L2 3v7l15 2-15 2z"/></svg>',
    close: '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor"><path d="M19 6.4 17.6 5 12 10.6 6.4 5 5 6.4 10.6 12 5 17.6 6.4 19 12 13.4 17.6 19 19 17.6 13.4 12z"/></svg>',
    speaker: '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor"><path d="M3 9v6h4l5 5V4L7 9H3zm13.5 3A4.5 4.5 0 0 0 14 8v8a4.5 4.5 0 0 0 2.5-4zM14 3.2v2.1a7 7 0 0 1 0 13.4v2.1a9 9 0 0 0 0-17.6z"/></svg>',
    mute: '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor"><path d="M16.5 12A4.5 4.5 0 0 0 14 8v2.2l2.45 2.45c.03-.2.05-.42.05-.65zM19 12c0 .94-.2 1.82-.54 2.64l1.51 1.51A8.8 8.8 0 0 0 21 12a9 9 0 0 0-7-8.8v2.1A7 7 0 0 1 19 12zM4.27 3 3 4.27 7.73 9H3v6h4l5 5v-6.73l4.25 4.25c-.67.52-1.42.93-2.25 1.18v2.06a9 9 0 0 0 3.69-1.81L19.73 21 21 19.73l-9-9L4.27 3zM12 4 9.91 6.09 12 8.18V4z"/></svg>',
    whatsapp: '<svg viewBox="0 0 24 24" width="18" height="18" fill="currentColor"><path d="M17.5 14.4c-.3-.1-1.8-.9-2-1-.3-.1-.5-.1-.7.1-.2.3-.8 1-.9 1.2-.2.2-.3.2-.6.1a8.2 8.2 0 0 1-4-3.5c-.3-.5.3-.5.9-1.6.1-.2 0-.4 0-.5l-.9-2.2c-.2-.6-.5-.5-.7-.5h-.6c-.2 0-.5.1-.8.4-.3.3-1 1-1 2.5s1.1 2.9 1.2 3.1c.1.2 2.1 3.2 5.1 4.5 1.9.8 2.7.9 3.6.7.6-.1 1.8-.7 2-1.4.3-.7.3-1.3.2-1.4-.1-.1-.3-.2-.6-.3zM12 2a10 10 0 0 0-8.6 15L2 22l5.1-1.3A10 10 0 1 0 12 2zm0 18.3c-1.5 0-3-.4-4.3-1.2l-.3-.2-3 .8.8-3-.2-.3A8.3 8.3 0 1 1 12 20.3z"/></svg>',
  };

  // ---------- DOM (Shadow DOM keeps site CSS out) ----------
  var host = document.createElement("div");
  host.id = "leadvoice-widget";
  var root = host.attachShadow({ mode: "open" });
  root.innerHTML =
    "<style>" +
    ":host{all:initial}" +
    "*{box-sizing:border-box;font-family:system-ui,-apple-system,'Segoe UI',Roboto,sans-serif}" +
    ".wrap{position:fixed;bottom:16px;z-index:2147483000;display:flex;flex-direction:column;align-items:center;gap:10px}" +
    ".pos-bottom-center{left:50%;transform:translateX(-50%)}" +
    ".pos-bottom-right{right:16px;align-items:flex-end}" +
    ".pos-bottom-left{left:16px;align-items:flex-start}" +
    ".launcher{display:flex;align-items:center;gap:10px;border:0;cursor:pointer;color:#fff;background:var(--c);padding:12px 20px;border-radius:999px;font-size:15px;font-weight:600;box-shadow:0 8px 24px rgba(0,0,0,.18)}" +
    ".launcher:hover{filter:brightness(1.08)}" +
    ".dot{width:10px;height:10px;border-radius:50%;background:#34d399;box-shadow:0 0 0 0 rgba(52,211,153,.7);animation:pulse 2s infinite}" +
    "@keyframes pulse{70%{box-shadow:0 0 0 10px rgba(52,211,153,0)}100%{box-shadow:0 0 0 0 rgba(52,211,153,0)}}" +
    ".panel{width:min(380px,calc(100vw - 24px));height:min(520px,calc(100vh - 110px));background:#fff;color:#111827;border-radius:18px;box-shadow:0 16px 48px rgba(0,0,0,.22);display:none;flex-direction:column;overflow:hidden}" +
    ".panel.open{display:flex}" +
    ".head{background:var(--c);color:#fff;padding:14px 16px;display:flex;align-items:center;gap:10px}" +
    ".head .t{flex:1;font-weight:700;font-size:15px}.head .s{font-size:12px;opacity:.85;font-weight:400}" +
    ".icon{background:transparent;border:0;color:inherit;cursor:pointer;padding:6px;border-radius:8px;display:flex}" +
    ".icon:hover{background:rgba(255,255,255,.18)}" +
    ".msgs{flex:1;overflow-y:auto;padding:14px;display:flex;flex-direction:column;gap:8px;background:#f9fafb}" +
    ".m{max-width:85%;padding:9px 13px;border-radius:16px;font-size:14px;line-height:1.45;white-space:pre-wrap;word-wrap:break-word}" +
    ".bot{background:#fff;border:1px solid #e5e7eb;align-self:flex-start;border-bottom-left-radius:4px}" +
    ".me{background:var(--c);color:#fff;align-self:flex-end;border-bottom-right-radius:4px}" +
    ".typing{align-self:flex-start;color:#6b7280;font-size:13px;padding:4px 6px}" +
    ".bar{display:flex;gap:8px;padding:10px;border-top:1px solid #e5e7eb;background:#fff;align-items:center}" +
    ".bar input{flex:1;border:1px solid #d1d5db;border-radius:999px;padding:10px 14px;font-size:14px;outline:none;color:#111827;background:#fff}" +
    ".bar input:focus{border-color:var(--c)}" +
    ".btn{width:40px;height:40px;border-radius:50%;border:0;cursor:pointer;display:flex;align-items:center;justify-content:center;background:#eef2ff;color:var(--c);flex:none}" +
    ".btn.primary{background:var(--c);color:#fff}" +
    ".btn.live{background:#ef4444;color:#fff;animation:pulse 1.5s infinite}" +
    "[hidden]{display:none!important}" +
    ".foot{display:flex;justify-content:space-between;align-items:center;padding:0 12px 10px;font-size:11px;color:#9ca3af;background:#fff}" +
    ".wa{display:inline-flex;align-items:center;gap:4px;color:#16a34a;text-decoration:none;font-weight:600;font-size:12px}" +
    "</style>" +
    '<div class="wrap pos-' + opts.position + '">' +
    '  <div class="panel" role="dialog" aria-label="Chat assistant">' +
    '    <div class="head"><div class="t"><span class="name">Assistant</span><div class="s">Usually replies instantly</div></div>' +
    '      <button class="icon voice" title="Toggle voice replies"></button>' +
    '      <button class="icon close" title="Close">' + ICONS.close + "</button></div>" +
    '    <div class="msgs" aria-live="polite"></div>' +
    '    <form class="bar"><input type="text" placeholder="Type or tap the mic…" maxlength="1000" aria-label="Message"/>' +
    '      <button type="button" class="btn mic" title="Speak">' + ICONS.mic + "</button>" +
    '      <button type="submit" class="btn primary" title="Send">' + ICONS.send + "</button></form>" +
    '    <div class="foot"><span>AI assistant · may make mistakes</span><a class="wa" target="_blank" rel="noopener" hidden>' + ICONS.whatsapp + "WhatsApp</a></div>" +
    "  </div>" +
    '  <button class="launcher"><span class="dot"></span><span class="lbl"></span>' + ICONS.mic + "</button>" +
    "</div>";

  var $ = function (s) { return root.querySelector(s); };
  var wrap = $(".wrap"), panel = $(".panel"), msgs = $(".msgs"), form = $(".bar"),
      input = $(".bar input"), micBtn = $(".mic"), voiceBtn = $(".voice"),
      launcher = $(".launcher"), wa = $(".wa");
  $(".lbl").textContent = opts.label;

  function setColor(c) { wrap.style.setProperty("--c", c || "#4f46e5"); }
  setColor(opts.color);

  function renderVoiceBtn() {
    voiceBtn.innerHTML = state.voiceOn ? ICONS.speaker : ICONS.mute;
    voiceBtn.title = state.voiceOn ? "Voice replies on" : "Voice replies off";
  }

  function add(text, who) {
    var d = document.createElement("div");
    d.className = "m " + (who === "me" ? "me" : "bot");
    d.textContent = text;
    msgs.appendChild(d);
    msgs.scrollTop = msgs.scrollHeight;
  }

  var typingEl = null;
  function typing(on) {
    if (on && !typingEl) {
      typingEl = document.createElement("div");
      typingEl.className = "typing";
      typingEl.textContent = "…typing";
      msgs.appendChild(typingEl);
      msgs.scrollTop = msgs.scrollHeight;
    } else if (!on && typingEl) {
      typingEl.remove();
      typingEl = null;
    }
  }

  // ---------- voice output (ElevenLabs via server) ----------
  function stopAudio() {
    if (state.audio) { state.audio.pause(); state.audio = null; }
  }

  function speak(text) {
    if (!state.voiceOn || !state.config || !state.config.voice) return Promise.resolve();
    stopAudio();
    return fetch(API + "/api/tts", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ text: text }),
    })
      .then(function (r) { if (!r.ok) throw new Error("tts " + r.status); return r.blob(); })
      .then(function (blob) {
        return new Promise(function (resolve) {
          var url = URL.createObjectURL(blob);
          var a = new Audio(url);
          state.audio = a;
          a.onended = a.onerror = function () { URL.revokeObjectURL(url); if (state.audio === a) state.audio = null; resolve(); };
          a.play().catch(function () { resolve(); });
        });
      })
      .catch(function () {});
  }

  // ---------- voice input (browser speech recognition) ----------
  var SR = window.SpeechRecognition || window.webkitSpeechRecognition;
  if (!SR) micBtn.hidden = true;

  function listen() {
    if (!SR || state.listening || state.busy) return;
    stopAudio();
    var rec = new SR();
    rec.lang = (state.config && state.config.language) || navigator.language || "en-US";
    rec.interimResults = true;
    rec.maxAlternatives = 1;
    var finalText = "";
    rec.onresult = function (e) {
      var interim = "";
      for (var i = e.resultIndex; i < e.results.length; i++) {
        if (e.results[i].isFinal) finalText += e.results[i][0].transcript;
        else interim += e.results[i][0].transcript;
      }
      input.value = finalText || interim;
    };
    rec.onerror = function (e) {
      if (e.error === "not-allowed" || e.error === "service-not-allowed") {
        state.handsFree = false;
        add("Microphone access is blocked. You can type your message instead.", "bot");
      }
    };
    rec.onend = function () {
      state.listening = false;
      micBtn.classList.remove("live");
      var t = (finalText || input.value).trim();
      if (t) send(t);
      else state.handsFree = false;
    };
    state.recognition = rec;
    state.listening = true;
    micBtn.classList.add("live");
    try { rec.start(); } catch (_) { state.listening = false; micBtn.classList.remove("live"); }
  }

  function stopListening() {
    state.handsFree = false;
    if (state.recognition && state.listening) state.recognition.stop();
  }

  // ---------- chat ----------
  function send(text) {
    text = (text || "").trim();
    if (!text || state.busy) return;
    input.value = "";
    add(text, "me");
    state.busy = true;
    typing(true);
    fetch(API + "/api/chat", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ message: text, sessionId: state.sessionId, pageUrl: location.href }),
    })
      .then(function (r) {
        return r.json().then(function (j) { if (!r.ok) throw new Error(j.error || "Error"); return j; });
      })
      .then(function (j) {
        state.sessionId = j.sessionId;
        sessionStorage.setItem(SESSION_KEY, j.sessionId);
        typing(false);
        add(j.reply, "bot");
        state.busy = false;
        return speak(j.reply).then(function () {
          if (state.handsFree && panel.classList.contains("open")) listen();
        });
      })
      .catch(function (err) {
        typing(false);
        state.busy = false;
        state.handsFree = false;
        add(err.message || "Something went wrong. Please try again.", "bot");
      });
  }

  var greeted = false;
  function openPanel() {
    panel.classList.add("open");
    launcher.style.display = "none";
    if (!greeted && state.config) {
      greeted = true;
      add(state.config.greeting, "bot");
    }
    setTimeout(function () { input.focus(); }, 50);
  }
  function closePanel() {
    panel.classList.remove("open");
    launcher.style.display = "";
    stopListening();
    stopAudio();
  }

  launcher.addEventListener("click", function () {
    openPanel();
    if (SR) { state.handsFree = true; listen(); }
  });
  $(".close").addEventListener("click", closePanel);
  form.addEventListener("submit", function (e) { e.preventDefault(); send(input.value); });
  micBtn.addEventListener("click", function () {
    if (state.listening) stopListening();
    else { state.handsFree = true; listen(); }
  });
  voiceBtn.addEventListener("click", function () {
    state.voiceOn = !state.voiceOn;
    localStorage.setItem("leadvoice_voice", state.voiceOn ? "on" : "off");
    if (!state.voiceOn) stopAudio();
    renderVoiceBtn();
  });
  renderVoiceBtn();

  // ---------- boot ----------
  function mount() {
    document.body.appendChild(host);
    fetch(API + "/api/config")
      .then(function (r) { return r.json(); })
      .then(function (c) {
        state.config = c;
        $(".name").textContent = c.businessName || "Assistant";
        if (!opts.color) setColor(c.accentColor);
        if (!c.voice) voiceBtn.hidden = true;
        if (c.whatsappNumber) {
          wa.href = "https://wa.me/" + c.whatsappNumber;
          wa.hidden = false;
        }
        if (opts.open) openPanel();
      })
      .catch(function () {
        state.config = { greeting: "Hi! How can I help?", voice: false };
        voiceBtn.hidden = true;
      });
  }
  if (document.body) mount();
  else document.addEventListener("DOMContentLoaded", mount);
})();
