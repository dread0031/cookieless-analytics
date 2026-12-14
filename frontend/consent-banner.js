(function (d, w) {
  var S = d.currentScript || d.querySelector("script[data-consent-cfg]");
  var CV = (S && S.getAttribute("data-cv")) || "2026-01-01";
  var COLLECT_URL = (S && S.getAttribute("data-collect")) || "/_c/collect";
  var AUTO_HIDE = !S || S.getAttribute("data-autohide") !== "0";
  var CVB = CV + ".2", K = "site_consent", WN = "consent=none|", CA_SK = "site_ca_min", TTL = 365 * 864e5;
  var YML = false; // поставьте true, когда подключена сторонняя метрика (например, при выборе yes)

  function normC(v) { return v === "no" ? "essential" : (v === "yes" || v === "essential" || v === "none" ? v : null); }
  function cOk(o) { var ch = o ? normC(o.choice) : null; return o && o.v === CVB && (ch === "yes" || ch === "essential") && +o.ts > 0 && Date.now() - o.ts < TTL ? ch : null; }
  function wnGet() { try { return w.name && w.name.indexOf(WN) === 0 && w.name.slice(WN.length) === CVB ? "none" : null; } catch (e) { return null; } }
  function wnSet(on) { try { if (on) w.name = WN + CVB; else if (w.name && w.name.indexOf(WN) === 0) w.name = ""; } catch (e) {} }
  function caMin() { try { return w.sessionStorage.getItem(CA_SK) === "1"; } catch (e) { return false; } }

  function rc() {
    var wn = wnGet(); if (wn) return wn;
    try { var o = JSON.parse(w.localStorage.getItem(K) || "null"); var r = cOk(o); if (r) return r; } catch (e) {}
    try {
      var m = d.cookie.match(/(?:^|;\s*)site_consent=([^;]*)/);
      if (m) { var x = decodeURIComponent(m[1]).split("|"); return cOk({ choice: x[0], v: x[1], ts: +x[2] }); }
    } catch (e) {}
    return null;
  }

  function clearCookies(re) {
    var h = w.location.hostname.split("."), ds = [""];
    for (var i = 0; i < h.length - 1; i++) { ds.push("; domain=." + h.slice(i).join(".")); ds.push("; domain=" + h.slice(i).join(".")); }
    try {
      d.cookie.split(";").forEach(function (x) {
        var n = x.split("=")[0].replace(/^\s+/, "");
        if (n && re.test(n)) ds.forEach(function (dm) { d.cookie = n + "=; expires=Thu, 01 Jan 1970 00:00:00 GMT; max-age=0; path=/" + dm; });
      });
    } catch (e) {}
  }

  function dropAll() {
    clearCookies(/./);
    try { w.localStorage.clear(); } catch (e) {}
    try { w.sessionStorage.clear(); } catch (e) {}
  }

  function loadThirdPartyMetrics() {
    if (YML) return;
    YML = true;
    // Здесь подключайте сторонние счётчики (если есть), только после выбора "yes"
  }

  // Строго один POST optout: при ошибке сети/блокировке сбрасывает флаг и честно сообщает cb("", true)
  function sendOptOut(cb) {
    if (w.__optSent) return;
    w.__optSent = 1;
    try {
      var u = COLLECT_URL, sc = w.screen || {};
      var ob = JSON.stringify({
        t: "optout",
        p: w.location.pathname || "/",
        w: w.innerWidth || 0,
        sw: sc.width || 0,
        sh: sc.height || 0,
        dpr: Math.round((w.devicePixelRatio || 1) * 10) / 10
      });
      if (w.fetch) {
        fetch(u, { method: "POST", body: ob, keepalive: true, credentials: "same-origin", headers: { "Content-Type": "text/plain" } })
          .then(function (r) {
            if (!r.ok) { w.__optSent = 0; return null; }
            return r.json().catch(function () { return null; });
          })
          .then(function (j) {
            if (j && j.ok && j.code) { cb && cb(String(j.code), false); }
            else if (j && j.ok && j.guest === false) { cb && cb("AUTH", false); }
            else { w.__optSent = 0; cb && cb("", true); }
          }, function () {
            w.__optSent = 0;
            cb && cb("", true);
          });
        return;
      }
      if (navigator.sendBeacon && navigator.sendBeacon(u, new Blob([ob], { type: "text/plain" }))) {
        cb && cb("", false);
        return;
      }
    } catch (e) {}
    w.__optSent = 0;
    cb && cb("", true);
  }

  function syncUi(v) {
    try { d.documentElement.setAttribute("data-consent", v || ""); } catch (e) {}
  }

  function wc(v, cb) {
    v = normC(v) || "essential";
    if (v === "none") {
      dropAll();
      wnSet(true);
      syncUi("none");
      sendOptOut(cb);
      return;
    }
    w.__optSent = 0;
    wnSet(false);
    try { w.sessionStorage.removeItem(CA_SK); } catch (e) {}
    var ts = Date.now();
    try { w.localStorage.setItem(K, JSON.stringify({ v: CVB, choice: v, ts: ts })); } catch (e) {}
    try {
      d.cookie = K + "=" + encodeURIComponent(v + "|" + CVB + "|" + ts) + "; max-age=31536000; path=/; SameSite=Lax" + (w.location.protocol === "https:" ? "; Secure" : "");
    } catch (e) {}
    syncUi(v);
  }
  w.__getConsent = rc;

  var c = d.getElementById("consent"), cAuto = d.getElementById("consent-auto"), cProg = d.getElementById("consent-prog-i"), cSec = d.getElementById("consent-sec");
  var rcptEl = null, rcptReload = false, caLeft = 10000, caT = 0, caLast = 0, caHover = false, caFocus = false;

  function caStop() { clearInterval(caT); caT = 0; if (cAuto) cAuto.hidden = true; if (c) c.classList.remove("is-fading"); }
  function caFinish() { caStop(); if (rc()) return; try { w.sessionStorage.setItem(CA_SK, "1"); } catch (e) {} if (c) c.hidden = true; }
  function caStart() {
    if (!c || !cAuto || c.hidden || rc()) return;
    caStop(); caLeft = 10000; cAuto.hidden = false; caLast = Date.now();
    caT = setInterval(function () {
      var now = Date.now(), dt = now - caLast; caLast = now;
      if (caHover || caFocus || d.hidden) return;
      caLeft = Math.max(0, caLeft - dt);
      if (cProg) cProg.style.width = ((caLeft / 10000) * 100).toFixed(1) + "%";
      if (cSec) cSec.textContent = String(Math.max(1, Math.ceil(caLeft / 1000)));
      if (caLeft <= 0) caFinish();
    }, 100);
  }

  function cHideRcpt() {
    if (!c || !rcptEl) return;
    [].forEach.call(c.children, function (el) {
      if (el !== rcptEl && el.hasAttribute("data-rcpt-hide")) { el.hidden = false; el.removeAttribute("data-rcpt-hide"); }
    });
    rcptEl.hidden = true;
  }
  function cFinishRcpt() {
    var needReload = rcptReload; rcptReload = false;
    cHideRcpt(); if (c) c.hidden = true;
    if (needReload) w.location.reload();
  }
  function cShowRcpt(needReload) {
    if (!c) return;
    caStop(); rcptReload = !!needReload;
    [].forEach.call(c.children, function (el) {
      if (el !== rcptEl && !el.hidden) { el.setAttribute("data-rcpt-hide", "1"); el.hidden = true; }
    });
    if (!rcptEl) {
      rcptEl = d.createElement("div");
      rcptEl.className = "consent-rcpt";
      rcptEl.setAttribute("aria-live", "polite");
      c.appendChild(rcptEl);
    }
    rcptEl.innerHTML =
      '<p id="consent-rcpt-status"><b>Отказ от всех cookie применён.</b> Записи браузера очищены, отправляем сигнал удаления связок на сервер…</p>' +
      '<div class="consent-rcpt-row"><span>Ключ сверки:</span><code class="consent-rcpt-code" id="consent-rcpt-code">формируется…</code><button type="button" class="btn sm" id="consent-rcpt-cp" disabled>Скопировать</button></div>' +
      '<p class="consent-rcpt-warn">Внимание: этот код <b>не сохраняется</b> в вашем браузере (ни в cookie, ни в хранилище). Скопируйте его сейчас, если он нужен для сверки по 152-ФЗ; после закрытия окна он пропадёт.</p>' +
      '<div class="consent-rcpt-act"><button type="button" class="btn sm ghost" id="consent-rcpt-retry" hidden>Повторить отправку</button><button type="button" class="btn sm" id="consent-rcpt-done">' + (rcptReload ? "Понятно и обновить" : "Понятно") + "</button></div>";
    rcptEl.hidden = false; c.hidden = false;
    var cp = d.getElementById("consent-rcpt-cp"), rt = d.getElementById("consent-rcpt-retry"), dn = d.getElementById("consent-rcpt-done");
    if (cp) cp.onclick = function () {
      var x = d.getElementById("consent-rcpt-code"); if (!x) return;
      var val = x.textContent;
      function ok() { cp.textContent = "Скопировано"; setTimeout(function () { cp.textContent = "Скопировать"; }, 1800); }
      if (navigator.clipboard) navigator.clipboard.writeText(val).then(ok, function () {});
      else { var ta = d.createElement("textarea"); ta.value = val; d.body.appendChild(ta); ta.select(); try { d.execCommand("copy"); ok(); } catch (_) {} ta.remove(); }
    };
    if (rt) rt.onclick = function () {
      var st = d.getElementById("consent-rcpt-status"), el = d.getElementById("consent-rcpt-code");
      rt.disabled = true;
      if (st) st.innerHTML = "<b>Повторная отправка сигнала удаления на сервер…</b>";
      if (el) el.textContent = "формируется…";
      w.__optSent = 0;
      sendOptOut(function (code, isErr) { rt.disabled = false; cSetRcptCode(code, isErr); });
    };
    if (dn) { dn.onclick = cFinishRcpt; dn.focus(); }
  }
  function cSetRcptCode(code, isErr) {
    if (!rcptEl) return;
    var st = d.getElementById("consent-rcpt-status"), el = d.getElementById("consent-rcpt-code"), cp = d.getElementById("consent-rcpt-cp"), rt = d.getElementById("consent-rcpt-retry");
    if (code === "AUTH") {
      if (st) st.innerHTML = "<b>Записи браузера очищены.</b> Для авторизованных пользователей счётчик не ведётся — связки визита на сервере не создавались.";
      if (el) el.textContent = "не требуется (вы авторизованы)";
      if (cp) cp.hidden = true;
      if (rt) rt.hidden = true;
    } else if (code) {
      if (st) st.innerHTML = "<b>Отказ от всех cookie и связывания визита применён.</b> Записи браузера очищены, связки визита удалены на сервере.";
      if (el) el.textContent = code;
      if (cp) { cp.hidden = false; cp.disabled = false; }
      if (rt) rt.hidden = true;
    } else if (isErr) {
      if (st) st.innerHTML = "<b>Записи браузера очищены, но сервер не подтвердил удаление.</b> Возможен сбой сети или блокировка запроса расширением браузера.";
      if (el) el.textContent = "нет ответа сервера";
      if (cp) cp.hidden = true;
      if (rt) rt.hidden = false;
    } else {
      if (st) st.innerHTML = "<b>Отказ от всех cookie и связывания визита применён.</b> Сигнал удаления отправлен на сервер.";
      if (el) el.textContent = "отправлено (без ответа браузера)";
      if (cp) cp.hidden = true;
      if (rt) rt.hidden = true;
    }
  }

  var cur = rc(); syncUi(cur);
  if (cur === "yes") loadThirdPartyMetrics();
  else { if (cur === "none") dropAll(); if (!cur && !caMin() && c) { c.hidden = false; if (AUTO_HIDE) caStart(); } }

  if (c) {
    c.addEventListener("mouseenter", function () { caHover = true; });
    c.addEventListener("mouseleave", function () { caHover = false; });
    c.addEventListener("focusin", function () { caFocus = true; });
    c.addEventListener("focusout", function () { caFocus = false; });
  }
  d.addEventListener("keydown", function (e) {
    if (e.key === "Escape" && c && !c.hidden && rc()) {
      if (rcptEl && !rcptEl.hidden) cFinishRcpt(); else { caStop(); c.hidden = true; }
    }
  });
  d.addEventListener("click", function (e) {
    var t = e.target && e.target.closest ? e.target : null; if (!t) return;
    var b = t.closest("[data-consent]");
    if (b) {
      var v = normC(b.getAttribute("data-consent")) || "essential";
      if (v === "none") {
        if (c) { cShowRcpt(YML); wc("none", cSetRcptCode); }
        else { wc("none"); if (YML) w.location.reload(); }
        return;
      }
      wc(v); caStop(); if (c) c.hidden = true;
      if (v === "yes") loadThirdPartyMetrics();
      else if (YML) w.location.reload();
      return;
    }
    if (t.closest("[data-consent-open]") && c) {
      e.preventDefault(); caStop(); cHideRcpt();
      var curV = rc(), msg = c.querySelector(".consent-cur");
      if (msg) {
        msg.textContent = curV === "yes" ? "Сейчас: приняты все cookie." : curV === "essential" ? "Сейчас: только необходимые." : curV === "none" ? "Сейчас: отказ от всех необязательных cookie." : "";
        msg.hidden = !curV;
      }
      c.hidden = false;
    }
  });
})(document, window);
