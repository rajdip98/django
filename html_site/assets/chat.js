// The "Ask us" chat window at the bottom of the website (chat-store.php, chat.php). assets/site.js loads this
// file once a page has finished loading, so the chat never makes a page slower; it is not loaded on the admin,
// on a running exam or on printed pages. The conversation stays while the visitor moves between pages
// (sessionStorage) and goes when the browser tab is closed.
(function () {
  "use strict";
  if (window.scoChat || !document.body || !window.fetch || !window.JSON) return;
  window.scoChat = true;

  var KEY = "sco-chat", HELLO = "sco-chat-hello", MAX = 600;
  var load = function (key) { try { return JSON.parse(sessionStorage.getItem(key) || "null"); } catch (e) { return null; } };
  var keep = function (key, value) { try { sessionStorage.setItem(key, JSON.stringify(value)); } catch (e) {} };
  var state = load(KEY);
  if (!state || !Array.isArray(state.items)) state = { id: "", items: [], open: false };

  var make = function (tag, attrs, kids) {
    var node = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      if (k === "text") node.textContent = attrs[k];
      else node.setAttribute(k, attrs[k]);
    });
    (kids || []).forEach(function (kid) { if (kid) node.appendChild(kid); });
    return node;
  };

  // Links in an answer: only this website's own pages and WhatsApp become links; everything else stays text.
  var addText = function (box, text) {
    var re = /https?:\/\/[^\s<>"'()\[\]]+/g, last = 0, m;
    while ((m = re.exec(text))) {
      var url = m[0].replace(/[.,;:!?]+$/, ""), link = null;
      try {
        var u = new URL(url);
        if (u.host === location.host) link = make("a", { href: location.protocol + "//" + location.host + u.pathname + u.search + u.hash, text: url.replace(/^https?:\/\//, "") });
        else if (u.host === "wa.me") link = make("a", { href: u.href, target: "_blank", rel: "noopener", text: url.replace(/^https?:\/\//, "") });
      } catch (e) {}
      box.appendChild(document.createTextNode(text.slice(last, m.index)));
      box.appendChild(link || document.createTextNode(url));
      last = m.index + url.length;
      re.lastIndex = last;
    }
    box.appendChild(document.createTextNode(text.slice(last)));
  };

  var start = function (h) {
    if (!h || !h.on || document.querySelector(".chat-fab")) return;
    var name = String(h.name || "Ask us");
    var fab = make("button", { type: "button", "class": "chat-fab", "aria-expanded": "false", "aria-controls": "chat-panel", "data-chat-open": "" },
                   [make("span", { "aria-hidden": "true", "class": "chat-fab-icon", text: "💬" }), make("span", { text: name })]);
    var log = make("div", { "class": "chat-log", role: "log", "aria-live": "polite", "aria-label": "The chat", tabindex: "0" });
    var chips = make("div", { "class": "chat-chips", role: "group", "aria-label": "Quick questions" });
    (h.chips || []).forEach(function (c) {
      var b = make("button", { type: "button", text: String(c) });
      b.addEventListener("click", function () { send(String(c)); });
      chips.appendChild(b);
    });
    var input = make("textarea", { id: "chat-input", rows: "1", maxlength: String(MAX), placeholder: "Type your question…", autocomplete: "off", enterkeyhint: "send" });
    var sendBtn = make("button", { type: "submit", "class": "chat-send", "aria-label": "Send", text: "➤" });
    var form = make("form", { "class": "chat-form", novalidate: "" },
                    [make("label", { "for": "chat-input", "class": "visually-hidden", text: "Your question" }), input, sendBtn]);
    var foot = make("p", { "class": "chat-foot" }, [document.createTextNode("AI answers can be wrong. ")]);
    var links = h.links || {}, sep = false;
    [["whatsapp", "WhatsApp"], ["phone", "Call"], ["contact", "Contact page"]].forEach(function (l) {
      var href = String(links[l[0]] || "");
      if (!/^(https:\/\/wa\.me\/\d+|tel:\+?\d+|\/contact\.html)$/.test(href)) return;
      if (sep) foot.appendChild(document.createTextNode(" · "));
      foot.appendChild(make("a", l[0] === "whatsapp" ? { href: href, target: "_blank", rel: "noopener", text: l[1] } : { href: href, text: l[1] }));
      sep = true;
    });
    var close = make("button", { type: "button", "class": "chat-close", "aria-label": "Close the chat", text: "×" });
    var panel = make("section", { id: "chat-panel", "class": "chat-panel", role: "dialog", "aria-labelledby": "chat-title", hidden: "" }, [
      make("header", { "class": "chat-head" }, [
        make("span", { "class": "chat-avatar", "aria-hidden": "true", text: "🤖" }),
        make("div", {}, [make("strong", { id: "chat-title", text: name }),
                         make("span", { "class": "chat-sub", text: h.ai ? "AI help · answers in seconds" : "Leave your question for the team" })]),
        close]),
      log, chips, form, foot]);
    document.body.appendChild(fab);
    document.body.appendChild(panel);

    var busy = false, typing = null;
    var bubble = function (who, text, bad) {
      var b = make("div", { "class": "chat-msg chat-" + (who === "you" ? "you" : "ai") + (bad ? " chat-error" : "") });
      addText(b, String(text));
      log.appendChild(b);
      log.scrollTop = log.scrollHeight;
    };
    var add = function (who, text, bad) {
      bubble(who, text, bad);
      if (!bad) {
        state.items.push({ who: who, text: String(text) });
        state.items = state.items.slice(-80);
      }
      chips.hidden = state.items.length > 0;
      keep(KEY, state);
    };
    var showTyping = function (on) {
      if (on && !typing) {
        typing = make("div", { "class": "chat-msg chat-ai chat-typing", "aria-label": "Writing an answer" }, [make("span"), make("span"), make("span")]);
        log.appendChild(typing);
        log.scrollTop = log.scrollHeight;
      } else if (!on && typing) {
        typing.remove();
        typing = null;
      }
      sendBtn.disabled = on;
    };
    var send = function (text) {
      text = String(text || "").replace(/\s+$/, "").replace(/^\s+/, "").slice(0, MAX);
      if (!text || busy) return;
      busy = true;
      add("you", text);
      input.value = "";
      fit();
      showTyping(true);
      var body = new URLSearchParams();
      body.set("message", text);
      body.set("chat", state.id || "");
      body.set("page", location.pathname);
      var ctl = window.AbortController ? new AbortController() : null;
      var timer = setTimeout(function () { if (ctl) ctl.abort(); }, 70000);
      fetch("/chat.php", { method: "POST", body: body, credentials: "same-origin", headers: { "X-Chat": "1", Accept: "application/json" }, signal: ctl ? ctl.signal : undefined })
        .then(function (r) { return r.json().catch(function () { return { ok: false }; }); })
        .then(function (d) {
          showTyping(false);
          if (d && d.ok && d.reply) {
            if (d.chat) state.id = String(d.chat);
            add("ai", d.reply);
          } else {
            add("ai", (d && d.message) || "Sorry, the chat could not answer just now. Please try again in a minute.", true);
          }
        })
        .catch(function () {
          showTyping(false);
          add("ai", "The website could not be reached. Check your internet connection and try again.", true);
        })
        .then(function () {
          clearTimeout(timer);
          busy = false;
          sendBtn.disabled = false;
          if (!panel.hidden) input.focus();
        });
    };
    var fit = function () {
      input.style.height = "auto";   // one line to start with, then it grows with the text (up to 120px)
      input.style.height = Math.min(input.scrollHeight + input.offsetHeight - input.clientHeight, 120) + "px";
    };
    var open = function (yes, focus) {
      panel.hidden = !yes;
      fab.hidden = yes;
      fab.setAttribute("aria-expanded", yes ? "true" : "false");
      state.open = yes;
      keep(KEY, state);
      if (yes) {
        log.scrollTop = log.scrollHeight;
        if (focus) input.focus();
      } else if (focus) {
        fab.focus();
      }
    };

    bubble("ai", h.hello || "Hi! How can we help?");
    state.items.forEach(function (it) { bubble(it.who, it.text); });
    chips.hidden = state.items.length > 0;
    fab.addEventListener("click", function () { open(true, true); });
    close.addEventListener("click", function () { open(false, true); });
    panel.addEventListener("keydown", function (e) { if (e.key === "Escape") open(false, true); });
    form.addEventListener("submit", function (e) { e.preventDefault(); send(input.value); });
    input.addEventListener("keydown", function (e) {
      if (e.key === "Enter" && !e.shiftKey && !e.isComposing) { e.preventDefault(); send(input.value); }
    });
    input.addEventListener("input", fit);
    document.querySelectorAll("[data-chat-start]").forEach(function (a) {   // "Ask us" links on the pages
      a.addEventListener("click", function (e) { e.preventDefault(); open(true, true); });
    });
    if (state.open && window.innerWidth > 520) open(true, false);   // it stays open on the next page (not on phones, where it covers the page)
  };

  var h = load(HELLO);
  if (h && h.at && Date.now() - h.at < 600000) { start(h); return; }
  fetch("/chat.php", { credentials: "same-origin", headers: { Accept: "application/json" } })
    .then(function (r) { return r.ok ? r.json() : null; })
    .then(function (d) {
      if (!d) return;
      d.at = Date.now();
      keep(HELLO, d);
      start(d);
    })
    .catch(function () {});
})();
