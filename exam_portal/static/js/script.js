/* Exam page behaviour: countdown timer, auto-submit, answer tracking,
   and saving answers in the browser so a page refresh does not lose them. */
(function () {
  "use strict";

  const form = document.getElementById("exam-form");
  if (!form) return;

  const storageKey = form.dataset.storageKey;
  const endTime = Date.now() + parseInt(form.dataset.secondsLeft, 10) * 1000;
  const timerBox = document.getElementById("timer");
  const timerText = document.getElementById("timer-text");
  const cards = Array.from(form.querySelectorAll("[data-question]"));
  const total = cards.length;
  let submitting = false;

  // ---- answers: restore, track, persist ---------------------------------
  function loadSaved() {
    try { return JSON.parse(localStorage.getItem(storageKey)) || {}; }
    catch (e) { return {}; }
  }

  function saveAnswers() {
    const data = {};
    form.querySelectorAll("input[type=radio]:checked").forEach(function (r) {
      data[r.name] = r.value;
    });
    form.querySelectorAll("input.blank-answer").forEach(function (t) {
      if (t.value.trim()) data[t.name] = t.value;
    });
    try { localStorage.setItem(storageKey, JSON.stringify(data)); } catch (e) { /* storage full or disabled */ }
  }

  function refreshProgress() {
    let answered = 0;
    cards.forEach(function (card) {
      const qid = card.dataset.question;
      const blank = card.querySelector("input.blank-answer");
      const isAnswered = blank ? blank.value.trim() !== "" : !!card.querySelector("input[type=radio]:checked");
      if (isAnswered) answered++;
      const nav = document.querySelector('.qnav-btn[data-question="' + qid + '"]');
      if (nav) nav.classList.toggle("answered", isAnswered);
    });
    document.getElementById("answered-count").textContent = answered;
    document.getElementById("modal-answered").textContent = answered;
    const unanswered = total - answered;
    document.getElementById("modal-unanswered").textContent = unanswered;
    document.getElementById("modal-unanswered-warning").hidden = unanswered === 0;
  }

  const saved = loadSaved();
  Object.keys(saved).forEach(function (name) {
    const blank = form.querySelector('input.blank-answer[name="' + CSS.escape(name) + '"]');
    if (blank) { blank.value = saved[name]; return; }
    const input = form.querySelector('input[name="' + CSS.escape(name) + '"][value="' + CSS.escape(saved[name]) + '"]');
    if (input) input.checked = true;
  });

  form.addEventListener("change", function () { saveAnswers(); refreshProgress(); });
  form.addEventListener("input", function (e) {
    if (e.target.classList.contains("blank-answer")) { saveAnswers(); refreshProgress(); }
  });
  // Enter in an answer box must not submit the exam without the confirmation step.
  form.addEventListener("keydown", function (e) {
    if (e.key === "Enter" && e.target.classList.contains("blank-answer")) e.preventDefault();
  });

  form.querySelectorAll(".clear-answer").forEach(function (btn) {
    btn.addEventListener("click", function () {
      const card = btn.closest(".card");
      card.querySelectorAll("input[type=radio]").forEach(function (r) { r.checked = false; });
      card.querySelectorAll("input.blank-answer").forEach(function (t) { t.value = ""; });
      saveAnswers();
      refreshProgress();
    });
  });

  refreshProgress();

  // ---- language: switch at any time; answers stay because choice ids do not change
  const languageSelect = document.getElementById("exam-language");
  const languageInput = document.getElementById("language-input");
  const uiStringsEl = document.getElementById("exam-ui-strings");
  const uiStrings = uiStringsEl ? JSON.parse(uiStringsEl.textContent) : {};
  const languageKey = storageKey + "-language";

  function showLanguage(code) {
    form.querySelectorAll("[data-lang]").forEach(function (el) { el.hidden = el.dataset.lang !== code; });
    const words = uiStrings[code] || {};
    document.querySelectorAll("[data-ui]").forEach(function (el) {
      if (words[el.dataset.ui]) el.textContent = words[el.dataset.ui];
    });
    form.querySelectorAll("[data-ui-placeholder]").forEach(function (el) {
      if (words[el.dataset.uiPlaceholder]) el.placeholder = words[el.dataset.uiPlaceholder];
    });
    document.documentElement.lang = code;
    if (languageInput) languageInput.value = code;
    try { localStorage.setItem(languageKey, code); } catch (e) { /* ignore */ }
  }

  if (languageSelect) {
    let savedLanguage = null;
    try { savedLanguage = localStorage.getItem(languageKey); } catch (e) { /* ignore */ }
    if (savedLanguage && languageSelect.querySelector('option[value="' + CSS.escape(savedLanguage) + '"]')) {
      languageSelect.value = savedLanguage;
    }
    languageSelect.addEventListener("change", function () { showLanguage(languageSelect.value); });
    showLanguage(languageSelect.value);
  } else if (form.dataset.language) {
    showLanguage(form.dataset.language);
  }

  // ---- submitting ---------------------------------------------------------
  function submitExam() {
    if (submitting) return;
    submitting = true;
    try { localStorage.removeItem(storageKey); localStorage.removeItem(languageKey); } catch (e) { /* ignore */ }
    form.submit();
  }

  document.getElementById("confirm-submit-btn").addEventListener("click", function () {
    this.disabled = true;
    this.textContent = "Submitting…";
    submitExam();
  });

  window.addEventListener("beforeunload", function (e) {
    if (!submitting) { e.preventDefault(); e.returnValue = ""; }
  });

  // ---- countdown ----------------------------------------------------------
  function pad(n) { return String(n).padStart(2, "0"); }

  function tick() {
    const left = Math.max(0, Math.round((endTime - Date.now()) / 1000));
    const h = Math.floor(left / 3600);
    const m = Math.floor((left % 3600) / 60);
    const s = left % 60;
    timerText.textContent = (h ? h + ":" + pad(m) : pad(m)) + ":" + pad(s);
    timerBox.classList.toggle("warning", left <= 300 && left > 60);
    timerBox.classList.toggle("danger", left <= 60);

    if (left === 0) {
      clearInterval(interval);
      timerText.textContent = "Time up!";
      submitExam();
    }
  }

  const interval = setInterval(tick, 1000);
  tick();
})();
