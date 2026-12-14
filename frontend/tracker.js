(function (d, w) {
  try {
    var cs = d.currentScript;
    var cfg = d.querySelector("script[data-consent-cfg]");
    var U = (cs && cs.getAttribute("data-collect")) || (cfg && cfg.getAttribute("data-collect")) || "/_c/collect";
    var STRICT_BLOCK = (cs && cs.getAttribute("data-strict") === "block") || (cfg && cfg.getAttribute("data-strict") === "block");
    if (cs && cs.parentNode) cs.parentNode.removeChild(cs);

    function isOptedOut() {
      try {
        if (d.documentElement.getAttribute("data-consent") === "none") return true;
        if (w.name && w.name.indexOf("consent=none|") === 0) return true;
        if (w.__getConsent && w.__getConsent() === "none") return true;
      } catch (e) {}
      return false;
    }
    if (isOptedOut()) return;
    if (STRICT_BLOCK && !(w.__getConsent && w.__getConsent() === "yes")) return;

    var SC = w.screen || {};
    var IS_404 = false; // поставьте true на шаблоне страницы 404

    function send(o) {
      if (isOptedOut()) return;
      o.w = w.innerWidth || 0;
      o.sw = SC.width || 0;
      o.sh = SC.height || 0;
      o.dpr = Math.round((w.devicePixelRatio || 1) * 10) / 10;
      var body = JSON.stringify(o);
      try {
        if (navigator.sendBeacon && navigator.sendBeacon(U, new Blob([body], { type: "text/plain" }))) return;
      } catch (e) {}
      try {
        fetch(U, { method: "POST", body: body, keepalive: true, credentials: "same-origin", headers: { "Content-Type": "text/plain" } });
      } catch (e) {}
    }

    var ref = "";
    try {
      if (d.referrer) {
        var a = d.createElement("a");
        a.href = d.referrer;
        if (a.host !== location.host) ref = d.referrer;
      }
    } catch (e) {}

    var P = location.pathname;
    var EN = (!d.referrer || ref !== "") ? 1 : 0;
    var botHint = navigator.webdriver ? "webdriver"
      : (w.__nightmare || w._phantom || w.callPhantom ? "phantom"
      : (w.outerWidth === 0 && w.outerHeight === 0 ? "zero_win" : ""));
    if (botHint) { send({ t: "bot", p: P, k: botHint }); return; }

    var TZ = "";
    try { TZ = Intl.DateTimeFormat().resolvedOptions().timeZone || ""; } catch (e) {}
    send({ t: IS_404 ? "nf" : "v", p: P, q: location.search, r: ref, en: EN, tz: IS_404 ? "" : TZ });
    if (IS_404) return;

    var lastGoalAt = {}, visStart = d.visibilityState !== "hidden" ? +new Date : 0, visTotal = 0, isInternal = 0;

    function detectGoal(el) {
      var g = el.closest("[data-goal]");
      if (g) return g.getAttribute("data-goal");
      var a = el.closest("a[href]");
      if (!a) return "";
      var h = a.getAttribute("href") || "";
      if (/^tel:/i.test(h)) return "click_phone";
      if (/^mailto:/i.test(h)) return "click_email";
      if (/(wa\.me|whatsapp\.com)\//i.test(h)) return "click_whatsapp";
      if (/(t\.me|telegram\.me)\//i.test(h)) return "click_telegram";
      if (/(yandex\.[a-z]+\/maps|google\.[a-z.]+\/maps|2gis\.)/i.test(h)) return "click_map";
      return "";
    }

    d.addEventListener("click", function (e) {
      var t = e.target;
      if (!t || !t.closest) return;
      if (t.closest("[data-consent=yes]")) {
        setTimeout(function () {
          if (w.__conSent) return;
          w.__conSent = 1;
          send({ t: "v", p: P, q: location.search, r: ref, en: EN, tz: TZ, c: 1 });
        }, 80);
        return;
      }
      if (t.closest("[data-consent=essential]")) {
        w.__conSent = 0;
        send({ t: "clear", p: P });
        return;
      }
      if (t.closest("[data-consent=none]")) {
        w.__conSent = 0;
        // Задержка 80 мс: сначала отрабатывает fetch из контроллера баннера (ставит w.__optSent = 1) и показывает ключ DEL-…
        setTimeout(function () {
          if (w.__optSent) return;
          w.__optSent = 1;
          try {
            var ob = JSON.stringify({ t: "optout", p: P, w: w.innerWidth || 0, sw: SC.width || 0, sh: SC.height || 0, dpr: Math.round((w.devicePixelRatio || 1) * 10) / 10 });
            if (w.fetch) {
              fetch(U, { method: "POST", body: ob, keepalive: true, credentials: "same-origin", headers: { "Content-Type": "text/plain" } })
                .then(function (r) { if (!r.ok) w.__optSent = 0; }, function () { w.__optSent = 0; });
            } else if (!navigator.sendBeacon || !navigator.sendBeacon(U, new Blob([ob], { type: "text/plain" }))) {
              w.__optSent = 0;
            }
          } catch (er) { w.__optSent = 0; }
        }, 80);
        return;
      }
      var la = t.closest("a[href]");
      if (la && la.host === location.host && la.target !== "_blank" && !e.metaKey && !e.ctrlKey && !/^#|^(tel|mailto):/i.test(la.getAttribute("href") || "")) {
        isInternal = 1;
      }
      var k = detectGoal(t);
      if (!k) return;
      var now = +new Date;
      if (lastGoalAt[k] && now - lastGoalAt[k] < 1500) return;
      lastGoalAt[k] = now;
      send({ t: "e", k: k, p: P });
    }, true);

    d.addEventListener("submit", function (e) {
      var f = e.target;
      if (!f || !f.closest) return;
      if (f.closest("[role=search],.search,#login-form,.auth-form")) return;
      var ac = f.getAttribute("action") || "";
      if (/(login|reset|auth|password)/i.test(ac) || /^\/(login|auth)(\/|$)/i.test(P)) return;
      send({ t: "e", k: "form_submit", p: P });
    }, true);

    var art = d.querySelector("article.prose, main article"), maxDepth = 0;
    function calcDepth() {
      if (!art) return;
      var r = art.getBoundingClientRect(), h = art.offsetHeight;
      if (h < w.innerHeight * 1.5) { maxDepth = -1; return; }
      var v = Math.min(1, Math.max(0, (w.innerHeight - r.top) / h));
      if (v > maxDepth) maxDepth = v;
    }
    if (art) { w.addEventListener("scroll", calcDepth, { passive: true }); calcDepth(); }

    var cwvs = { lcp: -1, cls: 0, inp: -1, ttfb: -1 };
    try { var nav = performance.getEntriesByType("navigation")[0]; if (nav) cwvs.ttfb = Math.round(nav.responseStart); } catch (e) {}
    function observe(type, fn, extra) {
      try { var po = new PerformanceObserver(function (list) { list.getEntries().forEach(fn); }); var opts = extra || {}; opts.type = type; opts.buffered = true; po.observe(opts); } catch (e) {}
    }
    observe("largest-contentful-paint", function (e) { cwvs.lcp = Math.round(e.startTime); });
    observe("layout-shift", function (e) { if (!e.hadRecentInput) cwvs.cls += e.value; });
    observe("event", function (e) { if (e.interactionId && e.duration > cwvs.inp) cwvs.inp = Math.round(e.duration); }, { durationThreshold: 40 });

    var sentExit = 0;
    function bye() {
      if (sentExit) return;
      sentExit = 1;
      calcDepth();
      var now = +new Date, vt = visTotal + (visStart ? now - visStart : 0);
      send({
        t: "x", p: P,
        d: art && maxDepth >= 0 ? Math.round(maxDepth * 100) : -1,
        dur: Math.min(1800, Math.max(0, Math.round(vt / 1000))),
        ex: isInternal ? 0 : 1,
        lcp: cwvs.lcp, cls: Math.round(cwvs.cls * 1000) / 1000, inp: cwvs.inp, ttfb: cwvs.ttfb
      });
    }
    d.addEventListener("visibilitychange", function () {
      var now = +new Date;
      if (d.visibilityState === "hidden") { if (visStart) { visTotal += now - visStart; visStart = 0; } bye(); }
      else if (!visStart) { visStart = now; isInternal = 0; }
    });
    w.addEventListener("pagehide", function () { var now = +new Date; if (visStart) { visTotal += now - visStart; visStart = 0; } bye(); });
  } catch (e) {}
})(document, window);
