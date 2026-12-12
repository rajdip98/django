/* AI control centre: voice input, read-aloud and live updates of a running conversation. */
(function () {
  "use strict";
  const store = {
    get: (k, d) => { try { return localStorage.getItem("ai-control-" + k) ?? d; } catch (e) { return d; } },
    set: (k, v) => { try { localStorage.setItem("ai-control-" + k, v); } catch (e) { /* private mode */ } },
  };

  const form = document.getElementById("ai-composer");
  const textarea = document.getElementById("ai-message");
  const langSelect = document.getElementById("voice-lang");
  const readAloud = document.getElementById("read-aloud");
  const autoSend = document.getElementById("voice-autosend");

  // ---- example buttons and Ctrl+Enter ----------------------------------------
  document.querySelectorAll(".example").forEach((btn) => btn.addEventListener("click", () => {
    if (textarea) { textarea.value = btn.textContent.trim(); textarea.focus(); }
  }));
  if (textarea) {
    textarea.addEventListener("keydown", (e) => {
      if (e.key === "Enter" && (e.ctrlKey || e.metaKey)) { e.preventDefault(); form.requestSubmit(); }
    });
    form.addEventListener("submit", () => {
      const btn = document.getElementById("send-btn");
      if (btn) { btn.disabled = true; btn.innerHTML = '<span class="spinner-border spinner-border-sm"></span>'; }
    });
  }

  // ---- voice options -------------------------------------------------------
  const Recognition = window.SpeechRecognition || window.webkitSpeechRecognition;
  const canSpeak = "speechSynthesis" in window;
  if (form && (Recognition || canSpeak)) {
    document.getElementById("voice-options").hidden = false;
    langSelect.value = store.get("lang", "bn-IN");
    langSelect.addEventListener("change", () => store.set("lang", langSelect.value));
    autoSend.checked = store.get("autosend", "0") === "1";
    autoSend.addEventListener("change", () => store.set("autosend", autoSend.checked ? "1" : "0"));
    readAloud.checked = store.get("read", "0") === "1";
    readAloud.addEventListener("change", () => {
      store.set("read", readAloud.checked ? "1" : "0");
      if (!readAloud.checked && canSpeak) speechSynthesis.cancel();
    });
    if (!Recognition) autoSend.closest("label").hidden = true;
    if (!canSpeak) readAloud.closest("label").hidden = true;
  }

  if (form && Recognition) {
    const mic = document.getElementById("mic-btn");
    const statusEl = document.getElementById("voice-status");
    mic.hidden = false;
    let recognition = null;
    let base = "";
    mic.addEventListener("click", () => {
      if (recognition) { recognition.stop(); return; }
      recognition = new Recognition();
      recognition.lang = langSelect.value;
      recognition.interimResults = true;
      recognition.continuous = false;
      base = textarea.value ? textarea.value.trimEnd() + " " : "";
      recognition.onresult = (event) => {
        let text = "";
        for (const result of event.results) text += result[0].transcript;
        textarea.value = base + text;
      };
      recognition.onerror = (event) => {
        statusEl.textContent = event.error === "not-allowed" ? "Microphone permission was refused." : "Could not hear you. Try again.";
      };
      recognition.onend = () => {
        recognition = null;
        mic.classList.remove("btn-danger");
        mic.innerHTML = '<i class="bi bi-mic"></i>';
        if (statusEl.textContent === "Listening…") statusEl.textContent = "";
        if (autoSend.checked && textarea.value.trim()) form.requestSubmit();
      };
      statusEl.textContent = "Listening…";
      mic.classList.add("btn-danger");
      mic.innerHTML = '<i class="bi bi-stop-fill"></i>';
      recognition.start();
    });
  }

  function speak(text) {
    if (!canSpeak || !readAloud || !readAloud.checked || !text) return;
    speechSynthesis.cancel();
    const utterance = new SpeechSynthesisUtterance(text.slice(0, 1500));
    utterance.lang = langSelect ? langSelect.value : "en-IN";
    speechSynthesis.speak(utterance);
  }

  // ---- live updates while the assistant works --------------------------------
  const transcript = document.getElementById("transcript");
  if (!transcript) return;
  const scrollDown = () => { transcript.scrollTop = transcript.scrollHeight; };
  scrollDown();
  let busy = transcript.dataset.busy === "1";
  async function poll() {
    try {
      const response = await fetch(transcript.dataset.statusUrl, { headers: { Accept: "application/json" } });
      if (response.ok) {
        const data = await response.json();
        transcript.innerHTML = data.html;
        scrollDown();
        if (busy && !data.busy) {
          const replies = transcript.querySelectorAll(".chat-ai .ai-text");
          if (replies.length) speak(replies[replies.length - 1].innerText);
        }
        busy = data.busy;
      }
    } catch (e) { /* network hiccup: try again */ }
    if (busy) setTimeout(poll, 2000);
  }
  if (busy) setTimeout(poll, 1500);
})();
