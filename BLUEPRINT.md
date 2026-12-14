# Автономный cookie-free трекер веб-аналитики, Cookie-баннер, радар алярмов и журналы 152-ФЗ (Blueprint + готовый код)

> [!NOTE]
> Документ полностью обезличен и подготовлен как пошаговый переносимый шаблон (blueprint) для внедрения на любой веб-проект (PHP 8+, а также легко адаптируется под Node.js, Python, Go и любую CMS). Никаких привязок к конкретному домену, организации, реквизитам, CMS или внешним ключам внутри нет.
>
> **Юрисдикция:** решение ориентировано **только на РФ (152-ФЗ и Приказ РКН № 179)** при размещении сервера и БД в России и **не адаптировано под Европу (GDPR / ePrivacy)**.

---

## 0. Карта внедрения для любой нейросети (6 шагов)

Если этот файл передаётся ИИ-ассистенту для внедрения на новый сайт, выполнять строго по порядку:

1. **База данных (Раздел 3):** создать 5 таблиц (`stat_key`, `stat_seen`, `stat_agg`, `stat_dv`, `stat_dp`).
2. **Cookie-баннер + клиентский трекер (Раздел 4):** вставить HTML/CSS/JS баннера и клиентский JS-сниппет трекера перед `</body>`. Проверить связку единого `POST`: кнопка `[data-consent="none"]` выставляет `window.__optSent = 1`, делает `fetch` на нейтральный `POST /_c/collect` (`data-collect`), гасит 80-мс резервный таймер в сниппете, показывает окно-квитанцию с ключом `DEL-…`, **откладывает** `location.reload()` (если грузилась внешняя метрика) до клика «Понятно и обновить», а при сбое сети/блокировке сбрасывает `w.__optSent` и показывает кнопку **«Повторить отправку»**.
3. **Серверный коллектор (Раздел 5):** подключить `CookielessTracker` на `GET` HTML-ответа (`trackServerGet`) и на эндпоинт `POST /_c/collect` (`handleCollect`). Поддерживаются `$strictOptIn`, `$trustedProxies`, rate-limit (`60 POST/мин`, `12/мин` на `optout`) и фильтрация статических расширений. Обратить внимание: `hit(): ?array` возвращает `['ok' => true, 'code' => $code]` **только** при `optout` (и `return null;` во всех остальных ветках), а `handleCollect(): void` отдаёт `200 JSON` только с полем `code` (без числа удалённых строк `deleted`) или `204`.
4. **Журналы согласий и уничтожения (Раздел 6):** подключить `logConsent()` к обработчикам форм, а `logStatDestruction()` — к ветке `optout`; включить защищённый каталог `logs/{consent,destruction}/` с `#<?php die('Forbidden.'); ?>`, поиск по ключу `DEL-…` и печатный Акт на 1 лист A4 (`?act=1`).
5. **Дашборд, визуал и радар алярмов (Раздел 7):** подключить закрытый маршрут отчёта `/admin/stats` (редирект `302` на `/` при истёкшей сессии или для гостей), выжимку периода, мобильный CSS таблиц, раскрывающиеся блоки `<details class="sec-fold">` и модальный поп-ап аномалий `<dialog id="anom-dlg">`.
6. **Проверить чек-лист граблей (Раздел 8):** убедиться в прохождении `php -l`, отсутствии лишних `return` в `: void` методах, отсутствии дубля `optout`-запроса и отсутствии записи `DEL-…` в браузере.

---

## 1. Архитектура и возможности из коробки

Система состоит из четырёх связных слоёв: **Cookie-баннер с квитанцией отказа** ↔ **клиентский JS-сниппет (~3 КБ, ES5)** → **один HTTP-эндпоинт + серверный GET-перехватчик ботов** → **5 таблиц БД + 36-месячные файловые журналы + дашборд с радаром алярмов**.

1. **Нулевые cookie и хранилища для аналитики:** ни `document.cookie`, ни `localStorage`, ни `sessionStorage` трекером не используются. После нажатия «Отказаться от всех» (`none`) браузер вообще ничего не записывает (даже отказ держится только в `window.name` текущей вкладки), а автосворачивание баннера по таймеру `10 с` пишется только в `sessionStorage` вкладки без установки годовых cookie.
2. **Уникальные посетители по схеме `IP (основной) + ОС + тип устройства + разрешение экрана`:**
   - Основной признак — `IP` (`norm(IP)`, для IPv6 — только подсеть `/64`), уточнение — **ОС, устойчивый тип устройства (`phone`/`tablet`/`desktop`) и экран**: `HMAC-SHA256(norm(IP) | OS | dev | screen, secret_периода)`.
   - Исходный IP и UA **никогда** не сохраняются в БД аналитики и не уходят во внешние API.
3. **Защита от цифрового отпечатка (Anti-Fingerprinting):** экран, DPR, браузер, ОС, гео, часовой пояс не склеиваются в досье пользователя, а считаются изолированно через собственные ключи дедупликации (`|scr`, `|br`, `|geo`, `|tz`). Экраны `> 4096×2560` округляются до кратных `16 px`.
4. **Путь к обращению и многодневная атрибуция месяца:** связки `stat_dv` (суточный + месячный источник `mYYYY-MM`) и `stat_dp` (страницы за сутки) позволяют видеть первый источник, фразу `utm_term` и страницы до клика по цели — и физически стираются по смене суток/месяца (crypto-shredding при удалении `stat_key`).
5. **Детализация AI-источников и целей:** автоперехват `tel:`, `mailto:`, мессенджеров, карт, `[data-goal]` и отправки форм; выделение ИИ-трафика (`ai:chatgpt`, `ai:perplexity`, `ai:claude`, `ai:gemini`, `ai:alice`, `ai:deepseek`, `ai:gigachat`, `ai:copilot`, `ai:grok`, `ai:other`) с кликабельным раскрытием в отчёте.
6. **Контент, 404 и Core Web Vitals (`LCP`, `INP`, `CLS`, `TTFB`):** глубина дочитывания (`0/25/50/90+%`), чистое активное время в фокусе вкладки, реальные точки выхода, битые 404 с внешним источником и корзины скорости по устройствам.
7. **Боты + Headless-детект:** серверный фильтр UA + заголовков (`Accept-Language` / `Sec-Fetch-Mode`) + клиентский `navigator.webdriver`/`window 0×0`. Боты не портят конверсию людей и видны в отдельной витрине.
8. **Офлайн-геолокация + кросс-проверка часового пояса:** локальный бинарный `geo.dat` (`O(log N)`) + `Intl.DateTimeFormat().resolvedOptions().timeZone` выявляют реальную географию даже при VPN/мобильном IP.
9. **Тихий `opt-out` + ключ сверки `DEL-ГГГГММДД-XXXXXXXX` (без утечек!):**
   - При отказе от всех отправляется **ровно 1** запрос `optout`, тег трекера удаляется, дальнейшие `POST` прекращаются навсегда в сессии, а `stat_dv`/`stat_dp` физически стираются.
   - Сервер генерирует случайный ключ `DEL-YYYYMMDD-XXXXXXXX`, пишет акт в 36-месячный файл уничтожения **без IP и ПДн** и возвращает браузеру **только** `{"ok": true, "code": "DEL-..."}` (поле `deleted` наружу **не** отдаётся, чтобы через UI/Network нельзя было увидеть активность других пользователей за общим Wi-Fi/NAT).
   - Посетитель видит ключ и предупреждение прямо в окне баннера; код не пишется в `cookie`/`localStorage`/`sessionStorage`/`window.name`.
10. **Радар проверок и алярмов + визуал дашборда + 1-страничный Акт A4:**
    - Агрегированный подсчёт всплесков (`opth` отказов + `legh` юр. страниц + `both` сканеров/headless/404) с поп-апом `<dialog id="anom-dlg">`.
    - Адаптивный отчёт от 390px смартфона (без обрезки колонок «Доля» / «Средн. время») до 4K/5K дисплеев, текстовая выжимка, сворачивающиеся секции и Акт РКН № 179 на **ровно 1 лист A4** с поиском по ключу `DEL-…` и выгрузкой CSV.

---

## 2. Чем этот подход лучше классического Umami и SaaS-метрик

| Критерий | Классический Umami | Этот подход |
|---|---|---|
| **Среда** | Отдельный Node.js-сервис + прокси | Работает в том же бэкенде и БД сайта |
| **Блокировщики** | Часто режется фильтрами по `/api/send` | Same-origin `POST` (`text/plain`) на нейтральный URL |
| **Отказ от cookie и сверка 152-ФЗ** | При жёстком opt-out аналитика молчит и нет квитанции удаления | Связки `dv`/`dp` удаляются в БД, выдаётся разовый ключ `DEL-…`, пишется акт по Приказу № 179, `POST` отключаются |
| **Защита от утечек при отказе** | Часто остаётся session-таблица или клиентский токен | На клиенте не пишется даже ключ `DEL-…`; в JSON ответа не утекает счётчик строк |
| **AI-трафик и многодневная атрибуция** | ИИ смешиваются с обычным рефералом | Ветка `ai:*` с раскрытием + атрибуция месяца `lmd` без истории страниц |
| **Радар алярмов** | Нет | Посуточная и почасовая корреляция отказов, юр. страниц, сканеров и 404 с `<dialog>`-предупреждением |
| **Размер БД** | Растёт линейно на каждое событие | Инкрементные счётчики `stat_agg`: единицы МБ за годы |
| **Мобильный отчёт и печать Акта** | Таблицы требуют доработки | Адаптив от 390px до 5K + печать Акта строго на 1 лист A4 |

---

## 3. Схема базы данных (MySQL / MariaDB и PostgreSQL)

Всего 5 компактных таблиц. Единственное долгоживущее хранилище — агрегатная таблица `stat_agg`.

```sql
-- 1. Секретные ключи периодов (dYYYY-MM-DD, wYYYY-MM-DD, mYYYY-MM).
CREATE TABLE stat_key (
    per    VARCHAR(16) NOT NULL PRIMARY KEY,
    secret VARCHAR(64) NOT NULL
);

-- 2. Дедупликация в пределах активного периода (очищается при смене дня/недели/месяца).
CREATE TABLE stat_seen (
    h   CHAR(40)    NOT NULL PRIMARY KEY,
    per VARCHAR(16) NOT NULL
);
CREATE INDEX idx_stat_seen_per ON stat_seen (per);

-- 3. Долгосрочные числовые агрегаты (без IP, UA и идентификаторов людей).
CREATE TABLE stat_agg (
    day DATE         NOT NULL,
    dim VARCHAR(8)   NOT NULL,
    k   VARCHAR(190) NOT NULL,
    n   INTEGER      NOT NULL DEFAULT 0,
    PRIMARY KEY (day, dim, k)
);

-- 4. Временная связка источника/устройства для пути к лиду и атрибуции месяца.
--    Суточные удаляются в полночь, месячные — 1-го числа, при optout — немедленно.
CREATE TABLE stat_dv (
    h    CHAR(40)     NOT NULL PRIMARY KEY,
    per  VARCHAR(16)  NOT NULL,
    src  VARCHAR(80)  NOT NULL,
    dev  VARCHAR(8)   NOT NULL,
    ret  SMALLINT     NOT NULL DEFAULT 0,
    kw   VARCHAR(100) NOT NULL DEFAULT '',
    zone VARCHAR(16)  NOT NULL DEFAULT ''
);
CREATE INDEX idx_stat_dv_per ON stat_dv (per);

-- 5. Просмотренные за текущие сутки страницы (удаляются в полночь или при optout).
CREATE TABLE stat_dp (
    h   CHAR(40)     NOT NULL,
    p   VARCHAR(190) NOT NULL,
    per VARCHAR(16)  NOT NULL,
    PRIMARY KEY (h, p)
);
CREATE INDEX idx_stat_dp_per ON stat_dp (per);
```

### Справочник измерений `dim`
- **Трафик**: `pv`, `pu`, `uv`, `uw`, `um`, `ret`, `retm`, `eng`.
- **Поведение/качество**: `hr`, `lhr`, `durn`, `durs`, `rd`, `ext`, `nf`, `nfr`, `wv`, `wvp`.
- **Аудитория (раздельно)**: `src`, `src2`, `cmp`, `kw`, `dev`, `geo`, `geoc`, `tz`, `zone`, `scr`, `dpr`, `br`, `os`.
- **Конверсии и атрибуция**: `ev`, `eu`, `evp`, `lu`, `lsrc`, `ldev`, `lret`, `lkw`, `lzone`, `lmd`, `lmdsrc`, `lp`.
- **Боты и радар проверок**: `bot`, `botu`, `botp`, `botr`, `opt`, `optp`, `opth`, `legh`, `both`, `nfh`.

---

## 4. Объединение с Cookie-баннером, квитанция удаления (`DEL-…`) и клиентский JS

### 4.1. HTML-разметка баннера и кнопки повторного вызова в футере

```html
<!-- Кнопка в футере для повторного изменения выбора -->
<button type="button" data-consent-open>Настройки cookie</button>

<!-- Баннер согласия (добавьте перед </body>) -->
<div class="consent" id="consent" role="region" aria-label="Согласие на cookie" hidden>
  <p>
    Мы используем необходимые cookie для работы сайта. Вы можете принять все cookie и внешнюю аналитику,
    оставить только необходимые или отказаться от всех (данные о визите в браузере не сохраняются).
    <a href="/cookie">Подробнее о cookie</a>
  </p>
  <p class="consent-cur" hidden></p>
  <div class="consent-act">
    <button type="button" class="btn sm" data-consent="yes">Принять все</button>
    <button type="button" class="btn sm ghost" data-consent="essential">Только необходимые</button>
    <button type="button" class="btn sm ghost" data-consent="none">Отказаться от всех</button>
  </div>
  <div class="consent-auto" id="consent-auto" hidden>
    <span class="consent-prog"><span class="consent-prog-i" id="consent-prog-i"></span></span>
    <span class="consent-sec">Свернётся через <b id="consent-sec">10</b> с</span>
  </div>
</div>
```

### 4.2. CSS баннера и окна квитанции

```css
.consent{position:fixed;z-index:80;left:50%;bottom:1rem;transform:translateX(-50%);width:min(94vw,38rem);background:#fff;color:#1f2a26;border:1px solid #d9d6c9;border-radius:1rem;padding:1rem 1.15rem;box-shadow:0 18px 40px -16px rgba(31,42,38,.28);font-size:.9rem;line-height:1.45;transition:opacity .25s ease}
.consent[hidden]{display:none}
.consent.is-fading{opacity:0}
.consent-act{display:flex;flex-wrap:wrap;gap:.5rem;margin-top:.75rem}
.consent-auto{display:flex;align-items:center;gap:.65rem;margin-top:.55rem}
.consent-auto[hidden]{display:none}
.consent-prog{flex:1 1 4rem;height:.3rem;border-radius:999px;background:#e8e3d9;overflow:hidden}
.consent-prog-i{display:block;width:100%;height:100%;border-radius:999px;background:#4f6b5d;transition:width .12s linear}
.consent-sec{font-size:.78rem;color:#66706b;white-space:nowrap}
.consent-rcpt{display:flex;flex-direction:column;gap:.45rem}
.consent-rcpt[hidden]{display:none}
.consent-rcpt-row{display:flex;flex-wrap:wrap;align-items:center;gap:.45rem}
.consent-rcpt-code{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:.84rem;font-weight:600;background:#f7f6f1;border:1px solid #d4d0c3;border-radius:.45rem;padding:.2rem .5rem;user-select:all}
.consent-rcpt-warn{font-size:.78rem;color:#66706b;margin:0}
.consent-rcpt-act{display:flex;gap:.45rem;flex-wrap:wrap;margin-top:.1rem}
```

### 4.3. JS-контроллер баннера + единый `optout` с квитанцией (`site.js`, ES5)

> [!IMPORTANT]
> Ключ `DEL-…` отображается **только в DOM** и никогда не пишется в `document.cookie`, `localStorage`, `sessionStorage` или `window.name`. Если ранее была загружена внешняя метрика (`YML === true`), перезагрузка страницы (`location.reload()`) **откладывается** до нажатия кнопки «Понятно и обновить» или `Escape`, чтобы пользователь успел скопировать код.

```html
<script data-consent-cfg data-cv="2026-01-01" data-collect="/_c/collect" data-autohide="1" data-strict="0">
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
</script>
```

### 4.4. Клиентский JS-сниппет трекера (`ES5`, без зависимостей)

Вставляется сразу после скрипта баннера перед `</body>`. Содержит 80-мс резервный обработчик `optout` (сработает только если на странице по какой-то причине нет `sendOptOut` из раздела 4.3).

```html
<script>
(function (d, w) {
  try {
    var cs = d.currentScript;
    var cfg = d.querySelector("script[data-consent-cfg]");
    var U = (cs && cs.getAttribute("data-collect")) || (cfg && cfg.getAttribute("data-collect")) || "/_c/collect";
    var STRICT = (cs && cs.getAttribute("data-strict") === "1") || (cfg && cfg.getAttribute("data-strict") === "1");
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
    if (STRICT && !(w.__getConsent && w.__getConsent() === "yes")) return;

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
    var botHint = navigator.webdriver ? "webdriver"
      : (w.__nightmare || w._phantom || w.callPhantom ? "phantom"
      : (w.outerWidth === 0 && w.outerHeight === 0 ? "zero_win" : ""));
    if (botHint) { send({ t: "bot", p: P, k: botHint }); return; }

    var TZ = "";
    try { TZ = Intl.DateTimeFormat().resolvedOptions().timeZone || ""; } catch (e) {}
    send({ t: IS_404 ? "nf" : "v", p: P, q: location.search, r: ref, tz: IS_404 ? "" : TZ });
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
      if (t.closest("[data-consent=none]")) {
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
</script>
```

---

## 5. Серверный коллектор на PHP (`PDO`, MySQL/MariaDB и PostgreSQL)

Ниже — полный самодостаточный класс `CookielessTracker` (привязан только к `\PDO` и журнальному каталогу `$logDir`). Включает:
- `trackServerGet($requestUri, $isGuest)` — вызывать на HTML `GET`;
- `handleCollect($isGuest)` — вызывать на `POST /_c/collect` (отдаёт `200 JSON` только с ключом `code` на `optout` и `204` на все остальные сигналы);
- `logConsent(...)` — запись согласия при отправке форм;
- `logStatDestruction(...)` и `logBatchDestruction(...)` — запись акта уничтожения (без IP/ПДн для `stat_optout`).

```php
<?php

declare(strict_types=1);

final class CookielessTracker
{
    private const BOT_RE = '~bot|crawl|spider|slurp|preview|headless|lighthouse|pagespeed|python|curl|wget|httpclient|java/|go-http|phantom|selenium|puppeteer|playwright|yandex\.com/bots|yandexrender|facebookexternalhit|facebook|meta-externalagent|vkshare|telegrambot|whatsapp|monitor|uptime|check|bytespider|gptbot|chatgpt-user|oai-searchbot|claudebot|claude-web|anthropic|perplexity|ccbot|google-inspectiontool|googleother|adsbot|bingpreview|applebot|petalbot|amazonbot|ahrefs|semrush|mj12bot|dotbot|serpstat|dataforseo|barkrowler|cfnetwork|aiohttp|httpx|urllib|scrapy|node-fetch|undici|axios|okhttp|postman|insomnia~i';

    private const GOALS = ['click_phone', 'click_telegram', 'click_whatsapp', 'click_email', 'click_book', 'click_map', 'form_submit'];
    private const LEADS = ['click_phone', 'click_telegram', 'click_whatsapp', 'click_email', 'click_book', 'form_submit'];

    private \PDO $db;
    private bool $isPg;
    private \DateTimeZone $tz;
    private string $geoDatPath;
    private string $logBaseDir;
    private string $homeCity;
    private string $homeTz;
    private array $regionCities;
    private int $keepMonths;
    private array $trustedProxies;
    private bool $strictOptIn;
    private int $rateLimitPerMin;
    private string $keyDir;
    private array $keyCache = [];

    public function __construct(
        \PDO $db,
        string $timezone = 'Europe/Moscow',
        string $geoDatPath = __DIR__ . '/geo.dat',
        string $logBaseDir = __DIR__ . '/logs',
        string $homeCity = 'Москва',
        string $homeTz = 'Europe/Moscow',
        array $regionCities = [],
        int $keepMonths = 24,
        array $trustedProxies = [],
        bool $strictOptIn = true,
        int $rateLimitPerMin = 60,
        string $keyDir = ''
    ) {
        $this->db = $db;
        $this->isPg = stripos((string) $db->getAttribute(\PDO::ATTR_DRIVER_NAME), 'pgsql') !== false;
        $this->tz = new \DateTimeZone($timezone);
        $this->geoDatPath = $geoDatPath;
        $this->logBaseDir = rtrim($logBaseDir, '/\\');
        $this->homeCity = $homeCity;
        $this->homeTz = $homeTz;
        $this->regionCities = $regionCities;
        $this->keepMonths = max(1, $keepMonths);
        $this->trustedProxies = $trustedProxies;
        $this->strictOptIn = $strictOptIn;
        $this->rateLimitPerMin = max(10, $rateLimitPerMin);
        $this->keyDir = $keyDir !== '' ? rtrim($keyDir, '/\\') : ($this->logBaseDir . '/keys');
    }

    public function trackServerGet(string $requestUri, bool $isHtmlGuest = true): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
            return;
        }
        $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $path = $this->cleanPath($requestUri);
        if ($path === '') {
            return;
        }
        if ($this->isBotRequest($ua) !== '') {
            $this->recordBot($ua, $path, '');
            return;
        }
        $secPurp = (string) ($_SERVER['HTTP_SEC_PURPOSE'] ?? ($_SERVER['HTTP_PURPOSE'] ?? ''));
        if ($isHtmlGuest && stripos($secPurp, 'prefetch') === false) {
            try {
                $this->recordServerGetView($ua, $path);
            } catch (\Throwable $e) {
            }
        }
    }

    /** Обработчик POST /analytics/collect. На optout отвечает 200 {"ok":true,"code":"DEL-..."}, иначе 204. */
    public function handleCollect(bool $isGuestUser = true): void
    {
        $res = null;
        try {
            $res = $this->hit($isGuestUser);
        } catch (\Throwable $e) {
        }
        header('Cache-Control: no-store');
        if ($res !== null) {
            http_response_code(200);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return;
        }
        http_response_code(204);
    }

    private function hit(bool $isGuestUser): ?array
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            return null;
        }
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $orig = (string) ($_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? ''));
        $origHost = strtolower((string) parse_url($orig, PHP_URL_HOST) . (parse_url($orig, PHP_URL_PORT) ? ':' . parse_url($orig, PHP_URL_PORT) : ''));
        if ($host === '' || $orig === '' || $origHost !== $host) {
            return null;
        }

        $raw = (string) file_get_contents('php://input', false, null, 0, 4096);
        $in = json_decode($raw, true);
        if (!\is_array($in)) {
            return null;
        }
        $type = (string) ($in['t'] ?? '');
        if (!$isGuestUser) {
            return $type === 'optout' ? ['ok' => true, 'guest' => false] : null;
        }
        $path = $this->cleanPath((string) ($in['p'] ?? ''));
        if ($path === '') {
            return null;
        }
        $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');

        if ($type === 'bot' || $this->isBotRequest($ua) !== '') {
            $this->recordBot($ua, $path, $type === 'bot' ? (string) ($in['k'] ?? 'headless') : '');
            return null;
        }
        $ip = $this->clientIp();
        if ($ip === '' || !$this->hitRateLimit($ip, $type)) {
            return null;
        }
        if ($this->strictOptIn && $type !== 'optout' && $type !== 'bot' && !$this->hasStrictConsent()) {
            return null;
        }

        $now = new \DateTime('now', $this->tz);
        $day = $now->format('Y-m-d');
        if ($this->strictOptIn && !$this->hasStrictConsent()) {
            $this->agg($day, 'pv', '');
            $this->agg($day, 'pv', $path);
            return;
        }
        $per = 'd' . $day;
        $kD = $this->periodKey($per);
        $base = $this->visitorBase($ip, $ua, $in);
        $hD = $this->hmac($kD, $base);
        $baseGet = $this->visitorBase($ip, $ua, []);
        $hGet = $this->hmac($kD, $baseGet);
        $mon = $now->format('Y-m');
        $wk = (clone $now)->modify('monday this week')->format('Y-m-d');
        $hk = $now->format('N') . '|' . $now->format('G');

        if ($type !== 'optout' && $type !== 'v' && $this->isOptedOut($kD, $baseGet)) {
            return null;
        }

        if ($type === 'optout') {
            $kM = $this->periodKey('m' . $mon);
            $hM = $this->hmac($kM, $base);
            $hMg = $this->hmac($kM, $baseGet);
            $delDv = array_values(array_unique([$hD, $hGet, $hM, $hMg]));
            $delDp = array_values(array_unique([$hD, $hGet]));
            $nDv = 0;
            $nDp = 0;
            try {
                $st1 = $this->db->prepare('DELETE FROM stat_dv WHERE h IN (' . implode(',', array_fill(0, count($delDv), '?')) . ')');
                $st1->execute($delDv);
                $nDv = $st1->rowCount();
                $st2 = $this->db->prepare('DELETE FROM stat_dp WHERE h IN (' . implode(',', array_fill(0, count($delDp), '?')) . ')');
                $st2->execute($delDp);
                $nDp = $st2->rowCount();
            } catch (\Throwable $e) {
            }
            if ($this->seen($this->hmac($kD, $baseGet . '|opt'), $per)) {
                $this->agg($day, 'opt', '');
                $this->agg($day, 'optp', $path);
                $this->agg($day, 'opth', str_pad((string) $now->format('G'), 2, '0', STR_PAD_LEFT) . ':00');
            }
            $code = 'DEL-' . $now->format('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
            $this->logStatDestruction($code, $nDv, $nDp, $path);
            // ВАЖНО: наружу отдаём ТОЛЬКО случайный ключ сверки, без числа удалённых строк!
            return ['ok' => true, 'code' => $code];
        }

        if ($type === 'nf') {
            [$src] = $this->parseSource((string) ($in['r'] ?? ''), (string) ($in['q'] ?? ''));
            if ($this->seen($this->hmac($kD, $base . '|nf|' . $path), $per)) {
                $this->agg($day, 'nf', $path);
                $this->agg($day, 'nfr', $path . '|' . $src);
                $this->agg($day, 'nfh', str_pad((string) $now->format('G'), 2, '0', STR_PAD_LEFT) . ':00');
            }
            return null;
        }

        if ($type === 'x') {
            $w = (int) ($in['w'] ?? 0);
            $dev = $w <= 0 ? 'unknown' : ($w < 768 ? 'phone' : ($w < 1100 ? 'tablet' : 'desktop'));
            $dd = (int) ($in['d'] ?? -1);
            if ($dd >= 0 && $dd <= 100 && $this->seen($this->hmac($kD, $base . '|x|' . $path), $per)) {
                $b = $dd >= 90 ? '100' : ($dd >= 50 ? '50' : ($dd >= 25 ? '25' : '0'));
                $this->agg($day, 'rd', $path . '|' . $b);
            }
            $dur = $in['dur'] ?? -1;
            if (is_numeric($dur)) {
                $dur = (int) round((float) $dur);
                if ($dur >= 0 && $dur <= 1800) {
                    if ($this->seen($this->hmac($kD, $base . '|dur|' . $path), $per)) {
                        $this->agg($day, 'durn', $path);
                        if ($dur > 0) $this->agg($day, 'durs', $path, $dur);
                    }
                    if ($dur >= 15 && $this->seen($this->hmac($kD, $baseGet . '|eng'), $per)) {
                        $this->agg($day, 'eng', '');
                    }
                }
            }
            if (!empty($in['ex']) && $this->seen($this->hmac($kD, $base . '|ex|' . $path), $per)) {
                $this->agg($day, 'ext', $path);
            }
            $limits = ['lcp' => [2500, 4000, 60000], 'inp' => [200, 500, 30000], 'ttfb' => [800, 1800, 60000], 'cls' => [0.1, 0.25, 50]];
            if ($this->seen($this->hmac($kD, $base . '|wv|' . $path), $per)) {
                foreach ($limits as $m => [$good, $ni, $max]) {
                    $v = $in[$m] ?? null;
                    if (!is_numeric($v) || $v < 0 || $v > $max) continue;
                    $b = ((float) $v) <= $good ? 'g' : (((float) $v) <= $ni ? 'n' : 'p');
                    $this->agg($day, 'wv', $m . '|' . $dev . '|' . $b);
                    if ($b === 'p' && \in_array($m, ['lcp', 'inp'], true)) $this->agg($day, 'wvp', $m . '|' . $path);
                }
            }
            return null;
        }

        if ($type === 'e') {
            $k = (string) ($in['k'] ?? '');
            if (!\in_array($k, self::GOALS, true)) return null;
            $this->agg($day, 'ev', $k);
            $this->agg($day, 'evp', $k . '|' . $path);
            if ($this->seen($this->hmac($kD, $base . '|g|' . $k), $per)) $this->agg($day, 'eu', $k);
            if ($this->seen($this->hmac($kD, $baseGet . '|eng'), $per)) $this->agg($day, 'eng', '');
            if (\in_array($k, self::LEADS, true) && $this->seen($this->hmac($kD, $base . '|lead'), $per)) {
                $this->agg($day, 'lu', '');
                $this->agg($day, 'lhr', $hk);
                $st = $this->db->prepare('SELECT src, dev, ret, kw, zone FROM stat_dv WHERE h = ?');
                $st->execute([$hD]);
                $v = $st->fetch(\PDO::FETCH_NUM);
                if (!$v && $hD !== $hGet) { $st->execute([$hGet]); $v = $st->fetch(\PDO::FETCH_NUM); }
                if ($v) {
                    [$lSrc, $lDev, $lRet, $lKw, $lZone] = [(string) $v[0], (string) $v[1], (int) $v[2], (string) ($v[3] ?? ''), (string) ($v[4] ?? '')];
                    $isMd = false;
                    if ($lSrc === 'direct') {
                        $kM = $this->periodKey('m' . $mon);
                        $sm = $this->db->prepare('SELECT src, kw, zone FROM stat_dv WHERE h = ?');
                        $sm->execute([$this->hmac($kM, $base)]);
                        $mv = $sm->fetch(\PDO::FETCH_NUM);
                        if (!$mv && $base !== $baseGet) { $sm->execute([$this->hmac($kM, $baseGet)]); $mv = $sm->fetch(\PDO::FETCH_NUM); }
                        if ($mv && (string) $mv[0] !== '' && (string) $mv[0] !== 'direct') {
                            $lSrc = (string) $mv[0];
                            if ($lKw === '' && (string) ($mv[1] ?? '') !== '') $lKw = (string) $mv[1];
                            if ($lZone === '' && (string) ($mv[2] ?? '') !== '') $lZone = (string) $mv[2];
                            $isMd = true;
                        }
                    }
                    $this->agg($day, 'lsrc', $lSrc);
                    $this->agg($day, 'ldev', $lDev);
                    if ($lRet === 1) $this->agg($day, 'lret', '');
                    if ($lKw !== '') $this->agg($day, 'lkw', $lKw);
                    if ($lZone !== '') $this->agg($day, 'lzone', $lZone);
                    if ($isMd) { $this->agg($day, 'lmd', ''); $this->agg($day, 'lmdsrc', $lSrc); }
                }
                $sp = $this->db->prepare('SELECT p FROM stat_dp WHERE h = ?');
                $sp->execute([$hD]);
                $ps = $sp->fetchAll(\PDO::FETCH_COLUMN);
                if (!$ps && $hD !== $hGet) { $sp->execute([$hGet]); $ps = $sp->fetchAll(\PDO::FETCH_COLUMN); }
                foreach ($ps as $pp) $this->agg($day, 'lp', (string) $pp);
            }
            return null;
        }

        if ($type !== 'v') return null;
        try {
            $this->db->prepare('DELETE FROM stat_seen WHERE h = ?')->execute([$this->hmac($kD, $baseGet . '|opt')]);
        } catch (\Throwable $e) {
        }

        $w = (int) ($in['w'] ?? 0);
        $dev = $w <= 0 ? 'unknown' : ($w < 768 ? 'phone' : ($w < 1100 ? 'tablet' : 'desktop'));
        [$src, $cmp, $kw] = $this->parseSource((string) ($in['r'] ?? ''), (string) ($in['q'] ?? ''));
        $tzRaw = trim((string) ($in['tz'] ?? ''));
        [$country, $city] = $this->geoLookup($ip, $tzRaw);
        $zone = $this->geoZone($country, $city, $tzRaw);
        if (($country !== '' || $city !== '') && $this->seen($this->hmac($kD, $baseGet . '|geo'), $per)) {
            if ($country !== '') $this->agg($day, 'geoc', $country);
            if ($city !== '') $this->agg($day, 'geo', $city);
        }
        if ($zone !== '' && $this->seen($this->hmac($kD, $baseGet . '|zone'), $per)) $this->agg($day, 'zone', $zone);
        if ($tzRaw !== '' && \strlen($tzRaw) <= 64 && preg_match('~^[A-Za-z0-9_/+.-]{2,64}$~', $tzRaw) && $this->seen($this->hmac($kD, $baseGet . '|tz'), $per)) $this->agg($day, 'tz', $tzRaw);
        [$scr, $dprL] = $this->screenInfo((int) ($in['sw'] ?? 0), (int) ($in['sh'] ?? 0), (float) ($in['dpr'] ?? 0));
        if ($this->seen($this->hmac($kD, $base . '|scr'), $per)) {
            if ($scr !== '') $this->agg($day, 'scr', $scr);
            if ($dprL !== '') $this->agg($day, 'dpr', $dprL);
        }
        $getWasNew = $this->seen($hGet, $per);
        $scrIsNew = $scr !== '' && $this->seen($hD, $per);
        if ($getWasNew || ($scrIsNew && !$this->seen($this->hmac($kD, $baseGet . '|fscr'), $per))) {
            $newW = $this->seen($this->hmac($this->periodKey('w' . $wk), $base), 'w' . $wk);
            $newM = $this->seen($this->hmac($this->periodKey('m' . $mon), $base), 'm' . $mon);
            $ret = $newM ? 0 : 1;
            if ($newW) $this->agg($wk, 'uw', '');
            if ($newM) $this->agg($mon . '-01', 'um', '');
            else { $this->agg($day, 'ret', ''); $this->agg($mon . '-01', 'retm', ''); }
            $this->agg($day, 'uv', '');
            $this->agg($day, 'ent', $path);
            $this->agg($day, 'src', $src);
            $this->agg($day, 'dev', $dev);
            if ($cmp !== '') $this->agg($day, 'cmp', $cmp);
            if ($kw !== '') $this->agg($day, 'kw', $kw);
        } else {
            $sr = $this->db->prepare('SELECT ret FROM stat_dv WHERE h = ?');
            $sr->execute([$hGet]);
            $ret = (int) ($sr->fetchColumn() ?: 0);
        }
        try {
            $sqlDv = $this->isPg
                ? 'INSERT INTO stat_dv (h, per, src, dev, ret, kw, zone) VALUES (?, ?, ?, ?, ?, ?, ?) ON CONFLICT DO NOTHING'
                : 'INSERT IGNORE INTO stat_dv (h, per, src, dev, ret, kw, zone) VALUES (?, ?, ?, ?, ?, ?, ?)';
            $this->db->prepare($sqlDv)->execute([$hD, $per, $src, $dev, $ret, $kw, $zone]);
            $sqlDp = $this->isPg
                ? 'INSERT INTO stat_dp (h, p, per) VALUES (?, ?, ?) ON CONFLICT DO NOTHING'
                : 'INSERT IGNORE INTO stat_dp (h, p, per) VALUES (?, ?, ?)';
            $this->db->prepare($sqlDp)->execute([$hD, $path, $per]);
            if ($src !== 'direct') {
                $kM = $this->periodKey('m' . $mon);
                $this->saveTouchM('m' . $mon, $this->hmac($kM, $base), $src, $dev, $kw, $zone);
                if ($base !== $baseGet) $this->saveTouchM('m' . $mon, $this->hmac($kM, $baseGet), $src, $dev, $kw, $zone);
            }
        } catch (\Throwable $e) {
        }

        return null;
    }

    private function saveTouchM(string $perM, string $hM, string $src, string $dev, string $kw, string $zone): void
    {
        if ($src === '' || $src === 'direct') return;
        $sql = $this->isPg
            ? 'INSERT INTO stat_dv (h, per, src, dev, ret, kw, zone) VALUES (?, ?, ?, ?, 1, ?, ?) ON CONFLICT (h) DO UPDATE SET src = EXCLUDED.src, dev = EXCLUDED.dev, kw = EXCLUDED.kw, zone = CASE WHEN EXCLUDED.zone <> \'\' THEN EXCLUDED.zone ELSE stat_dv.zone END'
            : 'INSERT INTO stat_dv (h, per, src, dev, ret, kw, zone) VALUES (?, ?, ?, ?, 1, ?, ?) ON DUPLICATE KEY UPDATE src = VALUES(src), dev = VALUES(dev), kw = VALUES(kw), zone = IF(VALUES(zone) <> \'\', VALUES(zone), zone)';
        $this->db->prepare($sql)->execute([$hM, $perM, $src, $dev, $kw, $zone]);
    }

    private function recordServerGetView(string $ua, string $path): void
    {
        $ip = $this->clientIp();
        if ($ip === '') return;
        $now = new \DateTime('now', $this->tz);
        $day = $now->format('Y-m-d');
        if ($this->strictOptIn && !$this->hasStrictConsent()) {
            $this->agg($day, 'pv', '');
            $this->agg($day, 'pv', $path);
            return;
        }
        $per = 'd' . $day;
        $kD = $this->periodKey($per);
        $baseGet = $this->visitorBase($ip, $ua, []);
        if ($this->isOptedOut($kD, $baseGet)) {
            $this->agg($day, 'pv', '');
            $this->agg($day, 'pv', $path);
            return;
        }
        $hGet = $this->hmac($kD, $baseGet);
        $mon = $now->format('Y-m');
        $wk = (clone $now)->modify('monday this week')->format('Y-m-d');
        $hk = $now->format('N') . '|' . $now->format('G');

        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $ref = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        if ($ref !== '') {
            $rh = strtolower((string) parse_url($ref, PHP_URL_HOST) . (parse_url($ref, PHP_URL_PORT) ? ':' . parse_url($ref, PHP_URL_PORT) : ''));
            if ($rh === '' || $rh === $host) $ref = '';
        }
        $qs = (string) ($_SERVER['QUERY_STRING'] ?? '');
        [$src, $cmp, $kw] = $this->parseSource($ref, $qs !== '' ? '?' . $qs : '');
        [, $os] = $this->browserOs($ua);
        $dev = $this->visitorDevice($ua, $os, 0, 0);

        $this->agg($day, 'pv', '');
        $this->agg($day, 'pv', $path);
        if ($this->isLegalPath($path)) $this->agg($day, 'legh', str_pad((string) $now->format('G'), 2, '0', STR_PAD_LEFT) . ':00');
        if ($this->seen($this->hmac($kD, $baseGet . '|h|' . $hk), $per)) $this->agg($day, 'hr', $hk);
        $isNewPage = $this->seen($this->hmac($kD, $baseGet . '|p|' . $path), $per);
        if ($isNewPage) {
            $this->agg($day, 'pu', $path);
            try {
                $sql = $this->isPg ? 'INSERT INTO stat_dp (h, p, per) VALUES (?, ?, ?) ON CONFLICT DO NOTHING' : 'INSERT IGNORE INTO stat_dp (h, p, per) VALUES (?, ?, ?)';
                $this->db->prepare($sql)->execute([$hGet, $path, $per]);
            } catch (\Throwable $e) {}
        }
        [$country, $city] = $this->geoLookup($ip, '');
        $zone = $this->geoZone($country, $city, '');
        if (($country !== '' || $city !== '') && $this->seen($this->hmac($kD, $baseGet . '|geo'), $per)) {
            if ($country !== '') $this->agg($day, 'geoc', $country);
            if ($city !== '') $this->agg($day, 'geo', $city);
        }
        if ($zone !== '' && $this->seen($this->hmac($kD, $baseGet . '|zone'), $per)) $this->agg($day, 'zone', $zone);
        if ($this->seen($this->hmac($kD, $baseGet . '|br'), $per)) {
            [$br, $os] = $this->browserOs($ua);
            $this->agg($day, 'br', $br);
            $this->agg($day, 'os', $os);
        }
        if ($this->seen($hGet, $per)) {
            $newW = $this->seen($this->hmac($this->periodKey('w' . $wk), $baseGet), 'w' . $wk);
            $newM = $this->seen($this->hmac($this->periodKey('m' . $mon), $baseGet), 'm' . $mon);
            $ret = $newM ? 0 : 1;
            if ($newW) $this->agg($wk, 'uw', '');
            if ($newM) $this->agg($mon . '-01', 'um', '');
            else { $this->agg($day, 'ret', ''); $this->agg($mon . '-01', 'retm', ''); }
            $this->agg($day, 'uv', '');
            $this->agg($day, 'ent', $path);
            $this->agg($day, 'src', $src);
            $this->agg($day, 'dev', $dev);
            if ($cmp !== '') $this->agg($day, 'cmp', $cmp);
            if ($kw !== '') $this->agg($day, 'kw', $kw);
            try {
                $sql = $this->isPg ? 'INSERT INTO stat_dv (h, per, src, dev, ret, kw, zone) VALUES (?, ?, ?, ?, ?, ?, ?) ON CONFLICT DO NOTHING' : 'INSERT IGNORE INTO stat_dv (h, per, src, dev, ret, kw, zone) VALUES (?, ?, ?, ?, ?, ?, ?)';
                $this->db->prepare($sql)->execute([$hGet, $per, $src, $dev, $ret, $kw, $zone]);
            } catch (\Throwable $e) {}
        } else {
            if ($isNewPage && $this->seen($this->hmac($kD, $baseGet . '|eng'), $per)) $this->agg($day, 'eng', '');
            if ($src !== 'direct') $this->agg($day, 'src2', $src);
        }
    }

    private function isBotRequest(string $ua): string
    {
        if ($ua === '') return 'empty_ua';
        if (preg_match(self::BOT_RE, $ua)) return 'ua';
        if (trim((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')) === '' && trim((string) ($_SERVER['HTTP_SEC_FETCH_MODE'] ?? '')) === '') {
            return 'no_hdr';
        }
        return '';
    }

    private function botGroup(string $ua, string $hint = ''): string
    {
        if ($hint !== '' || preg_match('~headless|puppeteer|playwright|selenium|phantom~i', $ua)) return $hint === 'zero_win' ? 'Headless (0x0)' : 'Headless / Automation';
        if (preg_match('~lighthouse|pagespeed~i', $ua)) return 'Speed tools';
        if (preg_match('~gptbot|chatgpt-user|oai-searchbot|claudebot|claude-web|anthropic|perplexity|bytespider|ccbot~i', $ua)) return 'AI crawlers';
        if (preg_match('~yandex|googlebot|bingbot|applebot|slurp|duckduckbot~i', $ua)) return 'Search bots';
        if (preg_match('~ahrefs|semrush|mj12bot|dotbot|serpstat|dataforseo~i', $ua)) return 'SEO scrapers';
        if (preg_match('~telegrambot|whatsapp|vkshare|facebookexternalhit|meta-externalagent~i', $ua)) return 'Social previews';
        if ($ua === '') return 'Empty UA';
        if (trim((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')) === '' && trim((string) ($_SERVER['HTTP_SEC_FETCH_MODE'] ?? '')) === '') return 'No browser headers';
        return 'Other bots / scripts';
    }

    private function recordBot(string $ua, string $path, string $hint): void
    {
        $ip = $this->clientIp();
        if ($ip === '') return;
        $now = new \DateTime('now', $this->tz);
        $day = $now->format('Y-m-d');
        $per = 'd' . $day;
        $kD = $this->periodKey($per);
        $grp = $this->botGroup($ua, $hint);
        $this->agg($day, 'bot', $grp);
        if ($this->seen($this->hmac($kD, $this->ipNorm($ip) . '|' . $ua . '|bot|' . $grp), $per)) $this->agg($day, 'botu', $grp);
        $this->agg($day, 'botp', $path);
        $this->agg($day, 'botr', mb_substr($grp . '|' . $path, 0, 190));
        if (\in_array($grp, ['Headless (0x0)', 'Headless / Automation', 'Speed tools', 'SEO scrapers', 'Empty UA', 'No browser headers', 'Other bots / scripts'], true)) {
            $this->agg($day, 'both', str_pad((string) $now->format('G'), 2, '0', STR_PAD_LEFT) . ':00');
        }
    }

    private function guardDir(string $dir, int $mode = 0755): void
    {
        if (!is_dir($dir)) @mkdir($dir, $mode, true);
        if (is_dir($dir)) {
            if (!is_file($dir . '/index.html')) @file_put_contents($dir . '/index.html', '<!DOCTYPE html><title></title>');
            if (!is_file($dir . '/.htaccess')) @file_put_contents($dir . '/.htaccess', "Require all denied\n");
        }
    }

    private function readKeyFile(string $file): string
    {
        $raw = @file_get_contents($file);
        if ($raw !== false && preg_match('~([0-9a-f]{64})~i', $raw, $m)) {
            return strtolower($m[1]);
        }
        return '';
    }

    private function periodKey(string $per): string
    {
        if (isset($this->keyCache[$per])) return $this->keyCache[$per];
        $safePer = preg_replace('~[^a-zA-Z0-9_-]~', '', $per);
        $file = $this->keyDir !== '' && $safePer !== '' ? ($this->keyDir . '/key-' . $safePer . '.php') : '';
        if ($file !== '' && is_file($file)) {
            $k = $this->readKeyFile($file);
            if (\strlen($k) === 64) return $this->keyCache[$per] = $k;
        }
        $st = $this->db->prepare('SELECT secret FROM stat_key WHERE per = ?');
        $st->execute([$per]);
        $dbKey = strtolower((string) ($st->fetchColumn() ?: ''));
        $new = \strlen($dbKey) === 64 ? $dbKey : bin2hex(random_bytes(32));
        if ($file !== '') {
            $this->guardDir($this->keyDir, 0700);
            $fh = @fopen($file, 'c+');
            if ($fh) {
                $ok = false;
                try {
                    if (@flock($fh, LOCK_EX)) {
                        $raw = (string) stream_get_contents($fh);
                        if (preg_match('~([0-9a-f]{64})~i', $raw, $m)) {
                            $new = strtolower($m[1]);
                            $ok = true;
                        } else {
                            ftruncate($fh, 0);
                            rewind($fh);
                            fwrite($fh, "#<?php die('Forbidden.'); ?>\n" . $new . "\n");
                            fflush($fh);
                            @chmod($file, 0600);
                            $ok = true;
                        }
                        @flock($fh, LOCK_UN);
                    }
                } finally {
                    fclose($fh);
                }
                if ($ok) {
                    if ($dbKey !== '') {
                        try { $this->db->prepare('DELETE FROM stat_key WHERE per = ?')->execute([$per]); } catch (\Throwable $e) {}
                    } else {
                        try { $this->cleanup(); } catch (\Throwable $e) {}
                    }
                    return $this->keyCache[$per] = $new;
                }
            }
        }
        if (\strlen($dbKey) === 64) return $this->keyCache[$per] = $dbKey;
        try {
            $sql = $this->isPg ? 'INSERT INTO stat_key (per, secret) VALUES (?, ?) ON CONFLICT DO NOTHING' : 'INSERT IGNORE INTO stat_key (per, secret) VALUES (?, ?)';
            $this->db->prepare($sql)->execute([$per, $new]);
            $this->cleanup();
        } catch (\Throwable $e) {}
        $st->execute([$per]);
        return $this->keyCache[$per] = (string) ($st->fetchColumn() ?: $new);
    }

    private function seen(string $h, string $per): bool
    {
        $sql = $this->isPg ? 'INSERT INTO stat_seen (h, per) VALUES (?, ?) ON CONFLICT DO NOTHING' : 'INSERT IGNORE INTO stat_seen (h, per) VALUES (?, ?)';
        $st = $this->db->prepare($sql);
        $st->execute([$h, $per]);
        return $st->rowCount() > 0;
    }

    private function agg(string $day, string $dim, string $k, int $delta = 1): void
    {
        $k = mb_substr($k, 0, 190);
        $sql = $this->isPg
            ? 'INSERT INTO stat_agg (day, dim, k, n) VALUES (?, ?, ?, ?) ON CONFLICT (day, dim, k) DO UPDATE SET n = stat_agg.n + EXCLUDED.n'
            : 'INSERT INTO stat_agg (day, dim, k, n) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE n = n + VALUES(n)';
        $this->db->prepare($sql)->execute([$day, $dim, $k, $delta]);
    }

    public function cleanup(): void
    {
        $now = new \DateTime('now', $this->tz);
        $curD = 'd' . $now->format('Y-m-d');
        $curW = 'w' . (clone $now)->modify('monday this week')->format('Y-m-d');
        $curM = 'm' . $now->format('Y-m');
        $this->db->prepare('DELETE FROM stat_key WHERE per NOT IN (?, ?, ?)')->execute([$curD, $curW, $curM]);
        if ($this->keyDir !== '' && is_dir($this->keyDir)) {
            $keep = ['key-' . $curD . '.php', 'key-' . $curW . '.php', 'key-' . $curM . '.php'];
            foreach (glob($this->keyDir . '/key-*.php') ?: [] as $kf) {
                if (!\in_array(basename($kf), $keep, true)) @unlink($kf);
            }
        }
        $this->db->prepare('DELETE FROM stat_seen WHERE per NOT IN (?, ?, ?)')->execute([$curD, $curW, $curM]);
        $this->db->prepare('DELETE FROM stat_dv WHERE per NOT IN (?, ?)')->execute([$curD, $curM]);
        $this->db->prepare('DELETE FROM stat_dp WHERE per <> ?')->execute([$curD]);
        $lim = (clone $now)->modify('-' . $this->keepMonths . ' months')->format('Y-m-d');
        $this->db->prepare('DELETE FROM stat_agg WHERE day < ?')->execute([$lim]);
    }

    private function hmac(string $key, string $s): string { return substr(hash_hmac('sha256', $s, $key), 0, 40); }

    private function ipNorm(string $ip): string
    {
        $bin = @inet_pton($ip);
        if ($bin !== false && \strlen($bin) === 16) {
            $masked = inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8));
            if ($masked !== false) return $masked . '/64';
        }
        return $ip;
    }

    private function clientIp(): string
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        $isTrusted = $ip === ''
            || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
            || \in_array($ip, $this->trustedProxies, true);
        if ($isTrusted) {
            foreach (['HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR'] as $h) {
                $raw = (string) ($_SERVER[$h] ?? '');
                if ($raw === '') continue;
                $firstValid = '';
                foreach (explode(',', $raw) as $part) {
                    $v = trim($part);
                    if ($v === '' || !filter_var($v, FILTER_VALIDATE_IP)) continue;
                    if ($firstValid === '') $firstValid = $v;
                    if (filter_var($v, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return $v;
                }
                if ($firstValid !== '') return $firstValid;
            }
        }
        return $ip;
    }

    private function hitRateLimit(string $ip, string $type): bool
    {
        $limit = $type === 'optout' ? 12 : $this->rateLimitPerMin;
        $bucket = $type === 'optout' ? 'opt' : 'hit';
        $dir = rtrim(sys_get_temp_dir(), '/\\') . '/cl_rl';
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        if (!is_dir($dir)) return true;
        $min = gmdate('YmdHi');
        $file = $dir . '/' . substr(hash('sha256', __FILE__ . '|' . $min . '|' . $bucket . '|' . $ip), 0, 24) . '.cnt';
        $fh = @fopen($file, 'c+');
        if (!$fh) return true;
        $ok = true;
        try {
            if (@flock($fh, LOCK_EX)) {
                $n = (int) trim((string) stream_get_contents($fh));
                if ($n >= $limit) {
                    $ok = false;
                } else {
                    ftruncate($fh, 0);
                    rewind($fh);
                    fwrite($fh, (string) ($n + 1));
                }
                @flock($fh, LOCK_UN);
            }
        } finally {
            fclose($fh);
        }
        if (random_int(1, 100) === 1) {
            $cutoff = time() - 180;
            foreach (glob($dir . '/*.cnt') ?: [] as $old) {
                if ((@filemtime($old) ?: time()) < $cutoff) @unlink($old);
            }
        }
        return $ok;
    }

    private function hasStrictConsent(): bool
    {
        $raw = (string) ($_COOKIE['site_consent'] ?? '');
        return strpos($raw, 'yes|') === 0;
    }

    private function cleanPath(string $p): string
    {
        if ($p === '' || $p[0] !== '/' || strpos($p, '//') === 0) return '';
        $p = rawurldecode(preg_replace('~[?#].*$~s', '', $p));
        $p = preg_replace('~[\x00-\x1F\x7F]~u', '', $p) ?? '';
        if ($p === '' || !mb_check_encoding($p, 'UTF-8') || preg_match('~^/(admin|analytics/collect|_c/collect)~i', $p)) return '';
        if (preg_match('~\.(css|js|map|png|jpe?g|gif|webp|avif|svg|ico|woff2?|ttf|eot|env|git|sql|bak)$~i', $p)) return '';
        return \strlen($p) > 1 ? mb_substr(rtrim($p, '/'), 0, 190) : '/';
    }

    private function parseSource(string $ref, string $qs): array
    {
        $q = [];
        if ($qs !== '' && $qs[0] === '?') parse_str(substr($qs, 1, 1000), $q);
        $us = strtolower(trim((string) ($q['utm_source'] ?? '')));
        $um = strtolower(trim((string) ($q['utm_medium'] ?? '')));
        $uc = mb_substr(trim((string) ($q['utm_campaign'] ?? '')), 0, 60);
        if (isset($q['yclid']) || isset($q['gclid']) || ($us !== '' && preg_match('~cpc|ppc|cpm|paid~', $um))) {
            $kw = mb_substr(preg_replace('~\s+~u', ' ', mb_strtolower(trim(preg_replace('~[^\p{L}\p{N} \-+!"]+~u', ' ', (string) ($q['utm_term'] ?? '')) ?? ''))) ?? '', 0, 90);
            return [$us ?: 'paid', $uc !== '' ? $us . ': ' . $uc : 'paid', $kw];
        }
        if ($us !== '') return ['utm:' . mb_substr(preg_replace('~[^\w.\-]+~u', '', $us), 0, 40), $uc !== '' ? $us . ': ' . $uc : '', ''];
        if ($ref === '') return ['direct', '', ''];
        $h = preg_replace('~^(www\.|m\.)~', '', strtolower((string) parse_url($ref, PHP_URL_HOST)));
        $p = strtolower((string) parse_url($ref, PHP_URL_PATH));
        if ($h === '') return ['direct', '', ''];
        $map = [
            '~(^|\.)(chatgpt\.com|openai\.com)$~' => 'ai:chatgpt',
            '~(^|\.)perplexity\.(ai|com)$~' => 'ai:perplexity',
            '~(^|\.)claude\.ai$~' => 'ai:claude',
            '~(^|\.)(gemini|bard|aistudio)\.google\.com$~' => 'ai:gemini',
            '~(^|\.)(alice|alicepro|neuro)\.yandex\.[a-z.]+$~' => 'ai:alice',
            '~(^|\.)deepseek\.(com|ai)$~' => 'ai:deepseek',
            '~(^|\.)(giga\.chat|gigachat\.[a-z.]+)$~' => 'ai:gigachat',
            '~(^|\.)copilot\.microsoft\.com$~' => 'ai:copilot',
            '~(^|\.)(grok\.com|x\.ai)$~' => 'ai:grok',
            '~(^|\.)(yandex\.[a-z.]+|ya\.ru)$~' => strpos($p, '/maps') === 0 ? 'yamaps' : ((strpos($p, '/neuro') === 0 || strpos($p, '/alice') === 0) ? 'ai:alice' : 'yandex'),
            '~(^|\.)google\.[a-z.]+$~' => strpos($p, '/maps') === 0 ? 'gmaps' : 'google',
            '~(^|\.)(vk\.com|vk\.ru)$~' => 'vk',
            '~(^|\.)(t\.me|telegram\.org)$~' => 'telegram',
        ];
        foreach ($map as $re => $v) if (preg_match($re, $h)) return [$v, '', ''];
        return ['ref:' . mb_substr($h, 0, 60), '', ''];
    }

    private function geoLookup(string $ip, string $tz): array
    {
        $bin = @inet_pton($ip);
        if ($bin !== false && \strlen($bin) === 4 && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) && is_file($this->geoDatPath)) {
            $ipU = unpack('N', $bin)[1];
            $fh = @fopen($this->geoDatPath, 'rb');
            if ($fh) {
                try {
                    $hdr = fread($fh, 12);
                    if (\strlen($hdr) === 12 && substr($hdr, 0, 4) === 'GEO1') {
                        $meta = unpack('Vnr/Vdl', substr($hdr, 4));
                        [$nr, $dl] = [(int) $meta['nr'], (int) $meta['dl']];
                        $tbl = 12 + $dl;
                        [$lo, $hi, $id] = [0, $nr - 1, 0];
                        while ($lo <= $hi) {
                            $mid = ($lo + $hi) >> 1;
                            fseek($fh, $tbl + $mid * 6);
                            $rec = fread($fh, 6);
                            if (\strlen($rec) < 6) break;
                            $r = unpack('Vip/vid', $rec);
                            if ($r['ip'] <= $ipU) { $id = (int) $r['id']; $lo = $mid + 1; }
                            else { $hi = $mid - 1; }
                        }
                        if ($id > 0 && $dl > 0) {
                            fseek($fh, 12);
                            $val = explode("\n", (string) fread($fh, $dl))[$id] ?? '';
                            if ($val !== '') return strpos($val, '|') !== false ? explode('|', $val, 2) : [$val, ''];
                        }
                    }
                } finally { fclose($fh); }
            }
        }
        if ($tz !== '' && $tz === $this->homeTz) return ['Local (timezone)', $this->homeCity . ' (пояс)'];
        return ['', ''];
    }

    private function geoZone(string $country, string $city, string $tz): string
    {
        if (strpos($city, $this->homeCity) === 0) return 'home_city';
        foreach ($this->regionCities as $rc) if (strpos($city, $rc) !== false) return 'region';
        if (trim($tz) === $this->homeTz) return 'region';
        return $country !== '' ? 'other' : '';
    }

    private function screenInfo(int $sw, int $sh, float $dpr): array
    {
        $scr = '';
        if ($sw >= 240 && $sw <= 10000 && $sh >= 240 && $sh <= 10000) {
            if ($sw > 4096 || $sh > 2560) { $sw = (int) (round($sw / 16) * 16); $sh = (int) (round($sh / 16) * 16); }
            $scr = $sw . 'x' . $sh;
        }
        $dprLbl = $dpr <= 0 ? '' : ($dpr <= 1.05 ? '1x' : ($dpr <= 1.6 ? '1.25-1.5x' : ($dpr <= 2.2 ? '2x Retina' : '3x+ HiDPI')));
        return [$scr, $dprLbl];
    }

    private function browserOs(string $ua): array
    {
        $br = preg_match('~Edg/~', $ua) ? 'Edge' : (preg_match('~OPR/|Opera~', $ua) ? 'Opera' : (preg_match('~Firefox|FxiOS~', $ua) ? 'Firefox' : (preg_match('~Chrome|CriOS~', $ua) ? 'Chrome' : (stripos($ua, 'Safari') !== false ? 'Safari' : 'Other'))));
        $os = stripos($ua, 'Android') !== false ? 'Android' : (preg_match('~iPhone|iPad|iPod|CriOS|FxiOS~i', $ua) ? 'iOS' : (stripos($ua, 'Windows NT') !== false ? 'Windows' : (preg_match('~Macintosh|Mac OS X~i', $ua) ? 'macOS' : (preg_match('~Linux|X11~i', $ua) ? 'Linux' : 'Other'))));
        return [$br, $os];
    }

    private function visitorDevice(string $ua, string $os, int $sw, int $w): string
    {
        if (preg_match('~iPad|Tablet|PlayBook|Silk~i', $ua) || ($os === 'Android' && stripos($ua, 'Mobile') === false && ($sw <= 0 || $sw >= 600))) return 'tablet';
        if ($os === 'iOS' || $os === 'Android' || preg_match('~Mobile|IEMobile|Opera Mini~i', $ua)) return 'phone';
        if (\in_array($os, ['Windows', 'macOS', 'Linux'], true)) return 'desktop';
        $px = $sw > 0 ? $sw : $w;
        return $px <= 0 ? 'unknown' : ($px < 768 ? 'phone' : ($px < 1100 ? 'tablet' : 'desktop'));
    }

    private function isLegalPath(string $path): bool
    {
        return (bool) preg_match('~^/(politika|privacy|cookie|soglasie|terms|polzovatelskoe-soglashenie)~i', $path);
    }

    private function isOptedOut(string $kD, string $baseGet): bool
    {
        $st = $this->db->prepare('SELECT 1 FROM stat_seen WHERE h = ? LIMIT 1');
        $st->execute([$this->hmac($kD, $baseGet . '|opt')]);
        return (bool) $st->fetchColumn();
    }

    private function visitorBase(string $ip, string $ua, array $in): string
    {
        [, $os] = $this->browserOs($ua);
        $sw = (int) ($in['sw'] ?? 0); $sh = (int) ($in['sh'] ?? 0); $w = (int) ($in['w'] ?? 0);
        [$scr] = $this->screenInfo($sw, $sh, (float) ($in['dpr'] ?? 0));
        return $this->ipNorm($ip) . '|' . $os . '|' . $this->visitorDevice($ua, $os, $sw, $w) . '|' . $scr;
    }

    /* ──────────────── 36-месячные защищённые журналы согласий и уничтожения (152-ФЗ / Приказ № 179) ──────────────── */

    private function ensureSecureLogFile(string $subDir, string $prefix): string
    {
        $dir = $this->logBaseDir . '/' . $subDir;
        $this->guardDir($dir, 0755);
        $file = $dir . '/' . $prefix . '-' . gmdate('Y-m') . '.php';
        if (!is_file($file)) @file_put_contents($file, "#<?php die('Forbidden.'); ?>\n", LOCK_EX);
        return $file;
    }

    /** Журнал согласий форм (ч. 3 ст. 9 152-ФЗ). */
    public function logConsent(string $form, array $consents, string $docVersion, array $docHashes, string $subjectRef = '', bool $anon = false): void
    {
        try {
            $loc = (new \DateTime('now', $this->tz))->format('c');
            $rec = [
                'ts'          => $loc,
                'ts_utc'      => gmdate('c'),
                'form'        => $form,
                'consents'    => array_values($consents),
                'doc_version' => $docVersion,
                'doc_hash'    => $docHashes,
                'anon'        => $anon,
                'subject_ref' => $subjectRef,
                'ip'          => $this->clientIp(),
                'ua'          => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 120),
            ];
            $file = $this->ensureSecureLogFile('consent', 'consent');
            @file_put_contents($file, gmdate('Y-m-d\TH:i:s\Z') . "\t" . json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
        } catch (\Throwable $e) {
        }
    }

    /** Журнал немедленного удаления связок при отказе (Приказ РКН № 179; без IP и ПДн!). */
    private function logStatDestruction(string $code, int $nDv, int $nDp, string $path): void
    {
        try {
            $loc = (new \DateTime('now', $this->tz))->format('c');
            $rec = [
                'ts'               => $loc,
                'ts_utc'           => gmdate('c'),
                'ispdn'            => 'Сайт (' . ($_SERVER['HTTP_HOST'] ?? 'example.com') . ')',
                'event'            => 'stat_optout',
                'receipt'          => $code,
                'subject_category' => 'Посетитель сайта (отказ «Отказаться от всех»)',
                'pdn_categories'   => 'Временные суточные/месячные связующие записи визита (stat_dv, stat_dp); дальнейшее связывание прекращено',
                'reason'           => 'Реализация права на отказ от обработки (ч. 2 ст. 21 152-ФЗ)',
                'method'           => 'Программное удаление записей из БД (stat_dv, stat_dp) без возможности восстановления',
                'count'            => $nDv + $nDp,
                'refs'             => [$code, 'dv:' . $nDv, 'dp:' . $nDp, 'page:' . $path],
            ];
            $file = $this->ensureSecureLogFile('destruction', 'destruction');
            @file_put_contents($file, gmdate('Y-m-d\TH:i:s\Z') . "\t" . json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
        } catch (\Throwable $e) {
        }
    }
}
```

---

## 6. Чтение журналов, UI-рендеры дашборда и печатный Акт РКН № 179 (1 лист A4)

### 6.1. Чтение защищённых файлов журналов (`complianceSummary`)

Файлы журналов лежат в `$logBaseDir . '/consent/consent-YYYY-MM.php'` и `$logBaseDir . '/destruction/destruction-YYYY-MM.php'`. При чтении пропускается первая строка `#<?php die('Forbidden.'); ?>`, строки декодируются в обратном порядке (свежие сверху):

```php
function complianceSummary(string $logBaseDir, string $operatorRequisites): array
{
    $cDir = rtrim($logBaseDir, '/\\') . '/consent';
    $cTotal = 0; $cFiles = 0; $cVer = ''; $cTs = '';
    $cForms = ['contact' => 0, 'review' => 0];
    $cRows = [];
    if (is_dir($cDir)) {
        $files = glob($cDir . '/consent-*.php') ?: [];
        sort($files);
        $cFiles = \count($files);
        foreach ($files as $cf) {
            foreach (@file($cf, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $ln) {
                if ($ln === '' || $ln[0] === '#') continue;
                $parts = explode("\t", $ln, 2);
                $j = json_decode($parts[1] ?? $ln, true);
                if (!\is_array($j)) continue;
                $cTotal++;
                $fm = (string) ($j['form'] ?? '');
                if ($fm !== '') $cForms[$fm] = ($cForms[$fm] ?? 0) + 1;
                $cVer = (string) ($j['doc_version'] ?? $cVer);
                $cTs  = (string) ($j['ts'] ?? $cTs);
                $cRows[] = $j;
            }
        }
        $cRows = array_reverse($cRows);
    }

    $dDir = rtrim($logBaseDir, '/\\') . '/destruction';
    $dRows = [];
    if (is_dir($dDir)) {
        $files = glob($dDir . '/destruction-*.php') ?: [];
        rsort($files);
        foreach ($files as $df) {
            $lines = @file($df, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            foreach (array_reverse($lines) as $ln) {
                if ($ln === '' || $ln[0] === '#') continue;
                $parts = explode("\t", $ln, 2);
                $j = json_decode($parts[1] ?? $ln, true);
                if (\is_array($j)) $dRows[] = $j;
            }
        }
    }

    return [
        'consent_total'      => $cTotal,
        'consent_files'      => $cFiles,
        'consent_latest_ver' => $cVer,
        'consent_latest_ts'  => $cTs,
        'consent_by_form'    => $cForms,
        'consent_rows'       => $cRows,
        'destr_total'        => \count($dRows),
        'destr_rows'         => $dRows,
        'operator'           => $operatorRequisites,
    ];
}
```

### 6.2. Хелпер форматирования `31 строка БД` и расшифровки `dv`/`dp`

```php
function formatDestrMeta(array $r, callable $e, bool $compact = false): string
{
    $cnt = (int) ($r['count'] ?? 0);
    $cntLabel = $cnt . ' ' . (($cnt % 10 === 1 && $cnt % 100 !== 11)
        ? 'строка БД'
        : (($cnt % 10 >= 2 && $cnt % 10 <= 4 && ($cnt % 100 < 12 || $cnt % 100 > 14)) ? 'строки БД' : 'строк БД'));
    $pretty = [];
    foreach ((array) ($r['refs'] ?? []) as $rf) {
        $s = (string) $rf;
        if (strpos($s, 'dv:') === 0) $pretty[] = 'визит (dv): ' . substr($s, 3);
        elseif (strpos($s, 'dp:') === 0) $pretty[] = 'стр. за сутки (dp): ' . substr($s, 3);
        elseif (strpos($s, 'page:') === 0) $pretty[] = 'страница отказа: ' . substr($s, 5);
        elseif ($s !== '') $pretty[] = $s;
    }
    $det = implode(', ', $pretty);
    return $compact
        ? '<b>' . $cntLabel . '</b>' . ($det !== '' ? '<small>' . $e($det) . '</small>' : '')
        : '<b>' . $cntLabel . '</b>' . ($det !== '' ? '<br><span class="muted">' . $e($det) . '</span>' : '');
}
```

### 6.3. UI-рендер в дашборде: содержательный журнал согласий + таблица отказов с поиском

Этот блок вставляется в HTML закрытого дашборда. Внутри:
- сводка в заголовке `<details class="sec-fold" id="compliance-logs">` (число согласий + редакция + число актов удаления);
- кнопки открытия Акта (`?act=1`) и скачивания CSV (`?act=1&fmt=csv`);
- **содержательный журнал согласий** (последние 50 записей: дата, форма, кликабельные теги галочек с `SHA-256`, субъект, IP + User-Agent);
- **раскрывающийся журнал уничтожения ПДн** с полем мгновенного поиска `#destr-q` по ключу `DEL-…`, ID или странице.

```php
function renderGroupedLogDays(array $rows, string $theadHtml, callable $buildRow, \DateTimeZone $tz, callable $e, string $wrapId = ''): string
{
    $groups = [];
    foreach (array_slice($rows, 0, 200) as $r) {
        $tsStr = (string) ($r['ts'] ?? ($r['ts_utc'] ?? ''));
        $dayKey = 'unknown';
        $dayLbl = 'Без даты';
        $hourKey = '—';
        $timeFmt = $tsStr;
        if ($tsStr !== '') {
            try {
                $dt = (new \DateTime($tsStr))->setTimezone($tz);
                $dayKey = $dt->format('Y-m-d');
                $dayLbl = $dt->format('d.m.Y');
                $hourKey = $dt->format('H') . ':00';
                $timeFmt = $dt->format('H:i:s');
            } catch (\Throwable $ex) {
            }
        }
        [$cellsHtml, $dbDelta] = $buildRow($r, $timeFmt);
        if (!isset($groups[$dayKey])) {
            $groups[$dayKey] = ['label' => $dayLbl, 'total' => 0, 'db' => 0, 'hours' => [], 'rows' => []];
        }
        $groups[$dayKey]['total']++;
        $groups[$dayKey]['db'] += (int) $dbDelta;
        $groups[$dayKey]['hours'][$hourKey] = ($groups[$dayKey]['hours'][$hourKey] ?? 0) + 1;
        $groups[$dayKey]['rows'][] = ['hr' => $hourKey, 'cells' => $cellsHtml];
    }
    if (!$groups) {
        return '';
    }
    $out = '<div class="log-days"' . ($wrapId !== '' ? ' id="' . $e($wrapId) . '"' : '') . '>';
    $idx = 0;
    foreach ($groups as $g) {
        $hrs = $g['hours'];
        ksort($hrs, SORT_NATURAL);
        $hrSummary = [];
        $hrBtns = '<button type="button" class="log-hr is-on" data-hr="">Все <b>' . (int) $g['total'] . '</b></button>';
        foreach ($hrs as $hk => $hn) {
            $hrSummary[] = $hk . ' (' . (int) $hn . ')';
            $hrBtns .= '<button type="button" class="log-hr" data-hr="' . $e($hk) . '">' . $e($hk) . ' <b>' . (int) $hn . '</b></button>';
        }
        $n = (int) $g['total'];
        $recLbl = $n . ' ' . (($n % 10 === 1 && $n % 100 !== 11) ? 'запись' : (($n % 10 >= 2 && $n % 10 <= 4 && ($n % 100 < 12 || $n % 100 > 14)) ? 'записи' : 'записей'));
        $sumText = $recLbl . ($g['db'] > 0 ? ' · ' . (int) $g['db'] . ' строк БД' : '') . ' · по часам: ' . implode(', ', $hrSummary);
        $tbody = '';
        foreach ($g['rows'] as $rowItem) {
            $tbody .= '<tr data-hr="' . $e($rowItem['hr']) . '">' . $rowItem['cells'] . '</tr>';
        }
        $out .= '<details class="log-day"' . ($idx === 0 ? ' open' : '') . '>'
            . '<summary><span class="log-day-d">' . $e($g['label']) . '</span><span class="log-day-s">' . $e($sumText) . '</span></summary>'
            . '<div class="log-hrs" role="group" aria-label="Фильтр по часам">' . $hrBtns . '</div>'
            . '<div class="tbl-wrap"><table class="log-tbl"><thead>' . $theadHtml . '</thead><tbody>' . $tbody . '</tbody></table></div>'
            . '</details>';
        $idx++;
    }
    return $out . '</div>';
}

function renderComplianceFold(array $sum, string $actBaseUrl, \DateTimeZone $tz): string
{
    $e = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $consentLabels = [
        'pd-contact'   => 'Обработка ПДн (форма связи)',
        'pd-review'    => 'Обработка ПДн (отзыв)',
        'distribution' => 'Распространение (публикация)',
    ];

    $cGrouped = renderGroupedLogDays(
        $sum['consent_rows'],
        '<tr><th>Время</th><th>Форма</th><th>Данные согласия</th><th>Редакция и хеш</th><th>Субъект / подпись</th><th>IP и браузер</th></tr>',
        static function (array $cr, string $timeFmt) use ($consentLabels, $e): array {
            $fm = (string) ($cr['form'] ?? '');
            $fmLbl = $fm === 'contact' ? 'Форма связи' : ($fm === 'review' ? 'Отзывы' : $fm);
            $tags = []; $hInfos = [];
            $urls = \is_array($cr['doc_url'] ?? null) ? $cr['doc_url'] : [];
            $hashes = \is_array($cr['doc_hash'] ?? null) ? $cr['doc_hash'] : [];
            foreach ((array) ($cr['consents'] ?? []) as $cd) {
                $lbl = $consentLabels[(string) $cd] ?? (string) $cd;
                $u0 = (string) ($urls[$cd] ?? '');
                $tags[] = $u0 !== ''
                    ? '<a class="tag" style="text-decoration:none" href="' . $e($u0) . '" target="_blank" rel="noopener">' . $e($lbl) . '</a>'
                    : '<span class="tag">' . $e($lbl) . '</span>';
                $hv = (string) ($hashes[$cd] ?? '');
                if ($hv !== '') $hInfos[] = '<span title="' . $e((string) $cd . ': ' . $hv) . '">' . $e(substr($hv, 0, 10)) . '…</span>';
            }
            $verHtml = '<code>' . $e($cr['doc_version'] ?? '') . '</code>'
                . ($hInfos ? '<small>SHA-256: ' . implode(', ', $hInfos) . '</small>' : '');
            $subj = (string) ($cr['subject_ref'] ?? '');
            if (!empty($cr['anon'])) $subj .= ($subj !== '' ? ' · ' : '') . 'анонимно';
            $ipStr = (string) ($cr['ip'] ?? '');
            $uaStr = (string) ($cr['ua'] ?? '');
            $cells = '<td style="white-space:nowrap">' . $e($timeFmt) . '</td>'
                . '<td>' . $e($fmLbl) . '</td>'
                . '<td>' . implode(' ', $tags) . '</td>'
                . '<td>' . $verHtml . '</td>'
                . '<td>' . ($subj !== '' ? $e($subj) : '<span class="muted">—</span>') . '</td>'
                . '<td><code>' . $e($ipStr ?: '—') . '</code>' . ($uaStr !== '' ? '<small>' . $e(mb_substr($uaStr, 0, 64)) . '</small>' : '') . '</td>';
            return [$cells, 0];
        },
        $tz,
        $e,
        'consent-wrap'
    );

    $dGrouped = renderGroupedLogDays(
        $sum['destr_rows'],
        '<tr><th>Время</th><th>Категории субъектов и ПДн</th><th>Основание и способ</th><th class="n">Удалено строк БД / ключ</th></tr>',
        static function (array $dr, string $timeFmt) use ($e): array {
            $cells = '<td style="white-space:nowrap">' . $e($timeFmt) . '</td>'
                . '<td>' . $e($dr['subject_category'] ?? '') . '<small>' . $e($dr['pdn_categories'] ?? '') . '</small></td>'
                . '<td>' . $e($dr['reason'] ?? '') . '<small>' . $e($dr['method'] ?? '') . '</small></td>'
                . '<td class="n">' . formatDestrMeta($dr, $e, true) . '</td>';
            return [$cells, (int) ($dr['count'] ?? 0)];
        },
        $tz,
        $e,
        'destr-wrap'
    );

    $foldSum = 'согласий: ' . (int) $sum['consent_total']
        . ($sum['consent_latest_ver'] !== '' ? ' (ред. ' . $sum['consent_latest_ver'] . ')' : '')
        . ' · актов удаления: ' . (int) $sum['destr_total'];

    return '<details class="sec-fold" id="compliance-logs"><summary><span class="sec-fold-t">Журнал согласий (ч. 3 ст. 9 152-ФЗ) и уничтожение ПДн (Приказ РКН № 179)</span>'
        . '<span class="sec-fold-s">' . $e($foldSum) . '</span></summary><div class="sec-fold-body">'
        . '<div class="card"><p class="muted" style="margin-top:0">Журналы хранятся 36 месяцев в защищённых каталогах сервера (<code>logs/consent/</code> и <code>logs/destruction/</code>).</p>'
        . '<p style="margin-bottom:.85rem"><a class="anom-btn" style="text-decoration:none" href="' . $e($actBaseUrl . '?act=1') . '">Открыть Акт и выгрузку № 179 →</a> '
        . '<a class="anom-btn sec" style="text-decoration:none;margin-left:.4rem" href="' . $e($actBaseUrl . '?act=1&fmt=csv') . '">Скачать CSV уничтожения</a></p>'
        . '<h3 style="font-size:1rem;margin:.8rem 0 .45rem">Содержательный журнал согласий (ч. 3 ст. 9 152-ФЗ)</h3>'
        . ($cGrouped !== '' ? $cGrouped : '<p class="muted">Записей согласий пока нет.</p>')
        . '<details style="margin-top:.85rem"><summary>Журнал уничтожения ПДн и отказов (Приказ РКН № 179, записей: ' . (int) $sum['destr_total'] . ')</summary>'
        . ($dGrouped !== ''
            ? '<p style="margin:.55rem 0 .45rem"><input type="search" id="destr-q" placeholder="Поиск по ключу сверки (DEL-…), ID или странице" style="width:min(100%,26rem);padding:.38rem .75rem;border:1px solid var(--line);border-radius:999px;font:inherit"></p>' . $dGrouped
            : '<p class="muted" style="margin-top:.4rem">Записей об уничтожении пока нет.</p>')
        . '</details></div></div></details>';
}
```

### 6.4. Полный UI-рендер Акта РКН № 179 (`?act=1` на 1 лист A4 + CSV-выгрузка)

Готовая функция `renderDestructionAct()` формирует самостоятельную страницу Акта с:
- формой серверного поиска `&q=DEL-…` (при печати скрывается);
- служебными полями с `class="no-print"`, чтобы они были видны админу на экране, но **не попадали в PDF**;
- компактными 2-строчными датами, 1-строчной подписью с датой (`.sign-row`) и `@page{size:A4 portrait}`;
- сворачивающимся блоком журнала согласий внизу (автоматически скрывается при печати, если закрыт).

```php
function renderDestructionAct(array $sum, string $statsUrl, string $siteUrl, \DateTimeZone $tz, string $qStr = ''): string
{
    $e = static fn ($s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $now = (new \DateTime('now', $tz))->format('d.m.Y H:i (P)');

    $css = 'body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;max-width:68rem;margin:0 auto;padding:1.5rem;color:#1f2a26;background:#f7f6f1;line-height:1.45;font-size:14px}'
        . '.box{background:#fff;border-radius:.8rem;padding:1.25rem 1.4rem;box-shadow:0 1px 4px rgba(0,0,0,.07);margin-bottom:1rem}'
        . 'h1{font-size:1.3rem;margin:0 0 .35rem}h2{font-size:1.05rem;margin:0 0 .65rem}'
        . 'table{width:100%;border-collapse:collapse;margin:.5rem 0}th,td{border:1px solid #d9d6c9;padding:.45rem .55rem;text-align:left;vertical-align:top;font-size:.9rem}td{overflow-wrap:break-word}th{background:#f2f0e8}'
        . '.acts{display:flex;flex-wrap:wrap;gap:.5rem;margin-bottom:1rem}.btn{display:inline-block;padding:.45rem .95rem;border-radius:999px;border:1px solid #4f6b5d;background:#4f6b5d;color:#fff;text-decoration:none;cursor:pointer;font:inherit}'
        . '.btn.sec{background:#fff;color:#1f2a26;border-color:#d4d0c3}.muted{color:#66706b;font-size:.88rem}'
        . '.sign-row{display:flex;flex-wrap:wrap;align-items:baseline;justify-content:space-between;gap:.4rem 1rem;margin-top:1.25rem}'
        . '@page{size:A4 portrait;margin:11mm 12mm}'
        . '@media print{body{background:#fff;padding:0;max-width:none;font-size:11.5px;line-height:1.35}.box{box-shadow:none;border:1px solid #ccc;border-radius:4px;padding:.65rem .85rem;margin-bottom:.6rem}h1{font-size:1.12rem;margin-bottom:.2rem}h2{font-size:.95rem;margin-bottom:.35rem}table{margin:.35rem 0}th,td{padding:.3rem .4rem;font-size:.82rem}.muted{font-size:.78rem}.sign-row{margin-top:.85rem;flex-wrap:nowrap;white-space:nowrap;break-inside:avoid;page-break-inside:avoid}.acts,.no-print,.box:has(>details:not([open])){display:none!important}}';

    $rowsHtml = '';
    foreach ($sum['destr_rows'] as $i => $r) {
        $refs = \is_array($r['refs'] ?? null) ? implode(', ', $r['refs']) : '';
        if ($qStr !== '') {
            $hay = ($r['ts'] ?? '') . ' ' . ($r['receipt'] ?? '') . ' ' . $refs . ' ' . ($r['reason'] ?? '') . ' ' . ($r['subject_category'] ?? '');
            if (mb_stripos($hay, $qStr) === false) continue;
        }
        $tsRaw = (string) ($r['ts'] ?? ($r['ts_utc'] ?? ''));
        $tsHtml = $e($tsRaw);
        if ($tsRaw !== '') {
            try {
                $dt = (new \DateTime($tsRaw))->setTimezone($tz);
                $tsHtml = $e($dt->format('d.m.Y')) . '<br><span class="muted">' . $e($dt->format('H:i:s (P)')) . '</span>';
            } catch (\Throwable $ex) {
            }
        }
        $rowsHtml .= '<tr><td>' . ($i + 1) . '</td><td style="white-space:nowrap">' . $tsHtml . '</td>'
            . '<td>' . $e($r['subject_category'] ?? '') . '</td>'
            . '<td>' . $e($r['pdn_categories'] ?? '') . '</td>'
            . '<td>' . $e($r['reason'] ?? '') . '</td>'
            . '<td>' . $e($r['method'] ?? '') . '</td>'
            . '<td>' . formatDestrMeta($r, $e) . '</td></tr>';
    }
    if ($rowsHtml === '') {
        $rowsHtml = '<tr><td colspan="7" class="muted">Записей об уничтожении за выбранный фильтр пока нет.</td></tr>';
    }

    $consentInner = '<p class="muted" style="margin-top:.5rem">Записей согласий пока нет.</p>';
    if ($sum['consent_rows']) {
        $consentInner = '<table style="margin-top:.6rem"><thead><tr><th>Дата и время</th><th>Форма</th><th>Согласия</th><th>Редакция и SHA-256</th><th>Субъект / подпись</th><th>IP</th></tr></thead><tbody>';
        foreach (array_slice($sum['consent_rows'], 0, 50) as $cr) {
            $codes = \is_array($cr['consents'] ?? null) ? implode(', ', $cr['consents']) : '';
            $hs = [];
            foreach ((array) ($cr['doc_hash'] ?? []) as $k => $v) $hs[] = $k . ':' . substr((string) $v, 0, 10) . '…';
            $consentInner .= '<tr><td>' . $e($cr['ts'] ?? '') . '</td><td>' . $e($cr['form'] ?? '') . '</td>'
                . '<td>' . $e($codes) . (!empty($cr['anon']) ? ' (анонимно)' : '') . '</td>'
                . '<td><code>' . $e($cr['doc_version'] ?? '') . '</code>' . ($hs ? '<br><span class="muted">' . $e(implode(', ', $hs)) . '</span>' : '') . '</td>'
                . '<td>' . $e($cr['subject_ref'] ?? '—') . '</td><td><code>' . $e($cr['ip'] ?? '—') . '</code></td></tr>';
        }
        $consentInner .= '</tbody></table>';
    }

    return '<!DOCTYPE html><html lang="ru"><head><meta charset="utf-8"><meta name="robots" content="noindex,nofollow"><title>Акт уничтожения ПДн — Приказ РКН № 179</title><style>' . $css . '</style></head><body>'
        . '<div class="acts"><a class="btn sec" href="' . $e($statsUrl) . '">← Назад в статистику</a>'
        . '<button type="button" class="btn" onclick="window.print()">Печать / Сохранить PDF</button>'
        . '<a class="btn sec" href="?act=1&fmt=csv">Скачать выгрузку CSV</a></div>'
        . '<div class="box"><h1>Акт об уничтожении персональных данных и выгрузка из журнала событий ИСПДн</h1>'
        . '<p class="muted">Сформировано по требованиям Приказа Роскомнадзора от 28.10.2022 № 179 · Дата формирования: ' . $e($now) . '</p>'
        . '<table><tbody>'
        . '<tr><th style="width:28%">Оператор</th><td>' . $e($sum['operator']) . '</td></tr>'
        . '<tr><th>Наименование ИСПДн / сайта</th><td>Веб-сайт (' . $e($siteUrl) . ')</td></tr>'
        . '<tr class="no-print"><th>Журнал согласий (ч. 3 ст. 9 152-ФЗ)</th><td>Файлов: ' . (int) $sum['consent_files'] . ', записей: <b>' . (int) $sum['consent_total'] . '</b>'
        . ($sum['consent_latest_ver'] !== '' ? ' · Последняя редакция: <code>' . $e($sum['consent_latest_ver']) . '</code>' : '') . '</td></tr>'
        . '</tbody></table></div>'
        . '<div class="box"><h2>Выгрузка из журнала уничтожения ПДн (хранение 3 года)</h2>'
        . '<form class="acts" method="get" action="" style="margin-bottom:.75rem"><input type="hidden" name="act" value="1">'
        . '<input type="search" name="q" value="' . $e($qStr) . '" placeholder="Поиск по ключу сверки (DEL-…) или ID" style="padding:.42rem .8rem;border:1px solid #d4d0c3;border-radius:999px;min-width:17rem;font:inherit">'
        . '<button type="submit" class="btn sec">Найти</button>' . ($qStr !== '' ? '<a class="btn sec" href="?act=1">Сбросить</a>' : '') . '</form>'
        . '<table><thead><tr><th>№</th><th>Дата и время уничтожения</th><th>Категория субъектов</th><th>Категории уничтоженных ПДн</th><th>Причина (основание)</th><th>Способ уничтожения</th><th>Удалено строк БД и ID / ключ</th></tr></thead>'
        . '<tbody>' . $rowsHtml . '</tbody></table>'
        . '<div class="sign-row"><span>Подпись оператора / уполномоченного лица: _________________ / _______________ /</span><span>Дата: «___» _________ 202__ г.</span></div></div>'
        . '<div class="box"><details><summary style="cursor:pointer;font-weight:600;color:#4f6b5d">Показать выгрузку журнала согласий (ч. 3 ст. 9 152-ФЗ, записей: ' . (int) $sum['consent_total'] . ')</summary>'
        . $consentInner . '</details></div></body></html>';
}

function exportDestructionCsv(array $sum, string $siteUrl): string
{
    $csvSafe = static function ($v): string {
        $s = (string) $v;
        if ($s !== '' && preg_match('/^[=+\-@\t\r]/', $s)) {
            return "'" . $s;
        }
        return $s;
    };
    $out = fopen('php://temp', 'r+');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Дата и время', 'Оператор', 'ИСПДн', 'Категория субъектов', 'Категории ПДн', 'Причина / основание', 'Способ уничтожения', 'Удалено строк БД', 'Технические ID/ключи'], ';');
    foreach ($sum['destr_rows'] as $r) {
        $refs = \is_array($r['refs'] ?? null) ? implode(', ', $r['refs']) : '';
        fputcsv($out, [
            $csvSafe($r['ts'] ?? ($r['ts_utc'] ?? '')),
            $csvSafe($sum['operator']),
            $csvSafe($r['ispdn'] ?? $siteUrl),
            $csvSafe($r['subject_category'] ?? ''),
            $csvSafe($r['pdn_categories'] ?? ''),
            $csvSafe($r['reason'] ?? ''),
            $csvSafe($r['method'] ?? ''),
            (int) ($r['count'] ?? 0),
            $csvSafe($refs),
        ], ';');
    }
    rewind($out);
    return (string) stream_get_contents($out);
}
```

---

## 7. Визуал дашборда, мобильные таблицы, выжимка и радар алярмов

### 7.1. Адаптивный CSS дашборда (4K/5K + телефон без обрезки таблиц)

В отчёте таблица «Откуда пришли» (3 колонки) и «Страницы» (4 колонки с «Средн. время») на экране `390 px` не должны обрезать правые заголовки (`Доля` → `Д`) или растягивать страницу. Ключевые правила:

```css
:root{
  --bg:#f7f6f1;--card:#fff;--ink:#1f2a26;--mut:#66706b;--acc:#4f6b5d;--acc2:#a9bdb2;--lead:#b5553f;--line:#e4e2d8;
  font-family:system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif;
  font-size:clamp(15px,min(1vw,1.95svh),56px); /* масштаб для 4K/5K */
  line-height:1.45;color:var(--ink);background:var(--bg);
}
body{margin:0 auto;max-width:100rem;padding:1.6rem clamp(.8rem,3vw,2.67rem) 4rem}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,28rem),1fr));gap:1.07rem}
.card{background:var(--card);border-radius:.93rem;padding:1.07rem 1.2rem;box-shadow:0 .067rem .2rem rgba(31,42,38,.08);margin-bottom:1.07rem;min-width:0}
.tbl-wrap{overflow-x:auto;max-width:100%}
table{border-collapse:collapse;width:100%}th,td{text-align:left;padding:.47rem .53rem;border-bottom:.067rem solid var(--line);vertical-align:top}
.n{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}

/* Выжимка и сворачивающиеся секции отчёта */
.digest{border-left:.27rem solid var(--acc);background:linear-gradient(180deg,#fff,#fcfbf7)}
.digest-list{list-style:none;margin:0;padding:0;display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,24rem),1fr));gap:.55rem .9rem}
.digest-item{display:flex;gap:.55rem;align-items:flex-start;font-size:.93rem;padding:.45rem .6rem;border-radius:.55rem;background:#f7f6f1}
.digest-item.warn{background:#fdf0ed}
.sec-fold{margin:1.35rem 0 1.07rem;border:.067rem solid var(--line);border-radius:.93rem;background:rgba(255,255,255,.55);padding:.15rem 1rem .45rem}
.sec-fold>summary{list-style:none;display:flex;flex-wrap:wrap;justify-content:space-between;padding:.75rem 0;cursor:pointer}
.sec-fold>summary::-webkit-details-marker{display:none}
.log-days{display:flex;flex-direction:column;gap:.55rem;margin-top:.35rem}
.log-day{border:.067rem solid var(--line);border-radius:.7rem;background:#fcfbf7;padding:.15rem .75rem .5rem}
.log-day>summary{list-style:none;display:flex;flex-wrap:wrap;align-items:baseline;justify-content:space-between;gap:.3rem .75rem;padding:.55rem 0;cursor:pointer}
.log-day>summary::-webkit-details-marker{display:none}
.log-day-d{font-weight:700;display:inline-flex;align-items:center;gap:.35rem}
.log-day-d::before{content:"▸";color:var(--acc);font-size:.85rem}
.log-day[open]>summary .log-day-d::before{content:"▾"}
.log-day-s{color:var(--mut);font-size:.83rem}
.log-hrs{display:flex;flex-wrap:wrap;gap:.35rem;margin:.2rem 0 .55rem}
.log-hr{padding:.22rem .6rem;border-radius:999px;border:.067rem solid var(--line);background:#fff;color:var(--ink);font:inherit;font-size:.8rem;cursor:pointer}
.log-hr b{color:var(--mut);font-weight:600;margin-left:.2rem}
.log-hr.is-on{background:var(--acc);border-color:var(--acc);color:#fff}
.log-hr.is-on b{color:rgba(255,255,255,.88)}

/* Алярмы и модальное окно предупреждения */
.anom-pill{display:inline-flex;align-items:center;gap:.35rem;padding:.35rem .85rem;border-radius:999px;border:.067rem solid #dfb3a9;background:#fdf0ed;color:#922b18;font-weight:600;cursor:pointer}
.anom-b{display:inline-block;padding:.08rem .48rem;border-radius:999px;background:#fdf0ed;color:#922b18;font-size:.8rem;font-weight:600;white-space:nowrap}
.anom-dlg{border:0;border-radius:1rem;padding:1.35rem 1.45rem;max-width:34rem;width:min(92vw,34rem);background:var(--card);box-shadow:0 1.2rem 3rem rgba(31,42,38,.26)}
.anom-dlg::backdrop{background:rgba(31,42,38,.45);backdrop-filter:blur(3px)}

/* Мобильные таблицы без обрезки правых колонок и длинных punycode-доменов/URL */
@media (max-width:640px){
  body{padding:1rem .6rem 3.5rem}
  .card{padding:.85rem .75rem}
  .sec-fold{padding:.15rem .65rem .45rem}
  table{font-size:.82rem}
  th,td{padding:.38rem .28rem}
  th{font-size:.73rem}
  th.n{white-space:normal;line-height:1.15}
  td:first-child{overflow-wrap:anywhere;word-break:break-word}
}
```

### 7.2. Алгоритм радара аномалий и поп-апа (`opth` + `legh` + `both` + `nfh`)

Сопоставляйте за период (и отдельно за последние 14 дней базы) 4 счётчика: отказы от cookie (`opth` / `opt`), заходы на юридические страницы (`legh`), подозрительные боты/без-заголовков/headless (`both`) и 404 (`nfh`). В отчёте:

1. **Пороги дня (`date`) и часа (`day|HH:00`)**:
   - Если в один день/час одновременно зафиксированы `отказы >= 3` И (`юр. стр. >= 2` или `сканеры >= 5` или `404 >= 10`) → статус **`🚨 Проверка`** (через безопасный бейдж `['_raw' => '<span class="anom-b">🚨 Проверка</span>']`!).
   - Если превышен один порог (например `>= 3` отказов за час, или доля отказов `>= 15%` при `uv >= 10`, или всплеск сканеров `>= 2×` от медианы) → статус **`⚠ Аномалия`** и добавление карточки в массив `$anomalies`.
2. **Всплывающее окно `<dialog id="anom-dlg">`**:
   - При непустом `$anomalies` вычисляется сигнатура `$anomSig = substr(sha1(json_encode([$from, $to, $anomalies])), 0, 12)`.
   - JS вызывает `dlg.showModal()`, если нет `sessionStorage.getItem('anom_mute_' + sig)`. Кнопка «Больше не показывать» сохраняет этот ключ только на текущую сессию браузера.
3. **Живой поиск по ключу `DEL-…` в таблице журнала (`#destr-q`) и JS-интерактив дашборда**:
   ```html
   <script>
   document.addEventListener("click", function (e) {
     var b = e.target.closest(".ai-tgl");
     if (b) {
       var ex = b.getAttribute("aria-expanded") === "true";
       b.setAttribute("aria-expanded", ex ? "false" : "true");
       var rows = b.closest("table").querySelectorAll("." + b.dataset.ai);
       for (var i = 0; i < rows.length; i++) rows[i].hidden = ex;
       return;
     }
     var m = e.target.closest(".tbl-more");
     if (m) {
       var ex2 = m.getAttribute("aria-expanded") === "true";
       m.setAttribute("aria-expanded", ex2 ? "false" : "true");
       var card = m.closest(".card"), tr = card ? card.querySelectorAll("tr.tbl-extra") : [];
       for (var j = 0; j < tr.length; j++) tr[j].hidden = ex2;
       m.textContent = ex2 ? "Показать все (ещё " + m.dataset.more + ")" : "Свернуть до топ-" + m.dataset.limit;
       return;
     }
     if (e.target.closest('a[href="#anomalies"]')) {
       var ad = document.getElementById("anomalies");
       if (ad) ad.open = true;
     }
     var hr = e.target.closest(".log-hr");
     if (hr) {
       var dayBox = hr.closest(".log-day"), want = hr.getAttribute("data-hr") || "";
       if (!dayBox) return;
       var cur = dayBox.getAttribute("data-active-hr") || "";
       if (want !== "" && cur === want) want = "";
       dayBox.setAttribute("data-active-hr", want);
       dayBox.querySelectorAll(".log-hr").forEach(function (b2) {
         b2.classList.toggle("is-on", (b2.getAttribute("data-hr") || "") === want);
       });
       dayBox.querySelectorAll("tbody tr").forEach(function (tr) {
         tr.hidden = want !== "" && tr.getAttribute("data-hr") !== want;
       });
       return;
     }
   });
   document.addEventListener("input", function (e) {
     var q = e.target; if (!q || q.id !== "destr-q") return;
     var v = q.value.trim().toLowerCase(), wrap = document.getElementById("destr-wrap");
     if (!wrap) return;
     wrap.querySelectorAll(".log-day").forEach(function (dayBox, idx) {
       var hr = v !== "" ? "" : (dayBox.getAttribute("data-active-hr") || "");
       var vis = 0;
       dayBox.querySelectorAll("tbody tr").forEach(function (tr) {
         var mTxt = v === "" || tr.textContent.toLowerCase().indexOf(v) !== -1;
         var mHr = hr === "" || tr.getAttribute("data-hr") === hr;
         tr.hidden = !(mTxt && mHr);
         if (mTxt) vis++;
       });
       dayBox.hidden = v !== "" && vis === 0;
       if (v !== "" && vis > 0) dayBox.open = true;
       else if (v === "") dayBox.open = idx === 0;
     });
   });
   </script>
   ```
   И рендер модального окна алярмов `<dialog id="anom-dlg">` (вызывается из PHP, если `$anomalies` не пуст):
   ```php
   if ($anomalies) {
       $anomHtml = '<dialog id="anom-dlg" class="anom-dlg" aria-labelledby="anom-ttl">'
           . '<h2 id="anom-ttl">⚠ Обнаружены аномалии за период (' . $e($label) . ')</h2>'
           . '<p class="muted">Сработало по агрегированным счётчикам (без ПДн и слежки):</p><ul>';
       foreach ($anomalies as $an) $anomHtml .= '<li><b>' . $e($an['title']) . ':</b> ' . $e($an['detail']) . '</li>';
       $anomHtml .= '</ul><div class="anom-act"><a href="#anomalies" class="anom-btn sec">К радару аномалий ↓</a>'
           . '<button type="button" class="anom-btn sec" id="anom-mute">Больше не показывать</button>'
           . '<button type="button" class="anom-btn" id="anom-close">Понятно</button></div></dialog>';
   }
   ```
4. **Безопасный рендер таблицы в PHP**:
   ```php
   $cellHtml = static fn ($c): string => (\is_array($c) && isset($c['_raw'])) ? (string) $c['_raw'] : $e($c);
   ```
   Это гарантирует, что HTML-бейджи `<span class="anom-b">…</span>` рендерятся корректно, а любой пользовательский ввод (`utm_term`, URL, домены) остаётся строго экранированным.

### 7.3. Разбивка по дням: реальные люди vs боты (`uv`/`pv` против `botu`/`bot`)

Чтобы в отчёте за любой период было видно долю живых людей по дням отдельно от ботов и сканеров, достаточно одного группового запроса по `stat_agg`:

```php
// Люди (uv, pv) и боты (botu — уники/день, bot — всего запросов) по дням
$dailyHum = $pdo->query("SELECT day, dim, SUM(n) FROM stat_agg WHERE day BETWEEN '$from' AND '$to' AND dim IN ('uv','pv') AND k = '' GROUP BY day, dim");
$dailyBot = $pdo->query("SELECT day, dim, SUM(n) FROM stat_agg WHERE day BETWEEN '$from' AND '$to' AND dim IN ('botu','bot') GROUP BY day, dim");
// Доля людей по дню d: ($uD + $bU) > 0 ? round(100 * $uD / ($uD + $bU)) . '%' : '—'
```
Эти цифры выводятся в подписях верхних KPI-карточек периодов («сегодня», «вчера», «за неделю», «за месяц» и в отдельной карточке выбранного фильтра `7/30/90 дней`, `Год`…), в `<title>` каждого столбца дневного графика и в таблице `Дата | Люди | Просм. | Боты (уник.) | Запр. ботов | Доля людей`.

---

## 8. Чек-лист приёмки и типичные грабли (обязательно проверить после внедрения)

1. **Сигнатуры возврата в PHP 8 (`: void` vs `: ?array`)**: при замене `return;` на `return null;` внутри `hit(): ?array` нельзя задеть соседние `: void` методы — `php -l` сразу упадёт на `A void function must not return a value`. Обязательно прогоняйте `php -l` на всех PHP-файлах.
2. **Не отдавайте счётчик `deleted` в ответе браузеру**: при `optout` возвращайте клиенту только `{"ok": true, "code": "DEL-…"}`. Количество удалённых строк (`N строк БД`) остаётся только в закрытых логах/таблицах администратора.
3. **Никакого `DEL-…` в хранилищах браузера**: убедитесь в DevTools → Application, что после отказа `document.cookie`, `localStorage` и `sessionStorage` пусты, а в `window.name` только флаг `consent=none|<версия>`.
4. **Единственный `POST` при отказе и честная обработка сбоя**: убедитесь во вкладке Network, что нажатие `[data-consent="none"]` шлёт 1 `POST /_c/collect` (`fetch` из контроллера баннера выставляет `w.__optSent = 1`, отменяя 80-мс таймер сниппета), а при блокировке сети UI честно показывает ошибку и кнопку «Повторить отправку» вместо ложного подтверждения.
5. **Отложенный `reload()`**: если ранее была загружена сторонняя метрика, не перезагружайте страницу сразу при клике «Отказаться от всех» — сначала дайте пользователю скопировать код `DEL-…`, и обновляйте страницу только по «Понятно и обновить» / `Escape`.
6. **Не удаляйте `stat_key` текущего периода до полуночи**: ключи ротируются ровно по смене суток/недели/месяца (`NOT IN ($curD, $curW, $curM)`). Выносите `storage/logs` и `geo.dat` **выше `public_html`** и изолируйте `access.log` и БД внутри РФ. Режим `strictOptIn: true` (включён по умолчанию) не пишет никаких хешей в `stat_seen` / `stat_dv` / `stat_dp` до нажатия «Принять все» (в т. ч. не пишет `|opt`-хеш при отказе), сохраняя при этом все обезличенные агрегаты (`pv`, `ev`, `rd`, `wv`, `nf`, `ent`, `src`, `dev`, `geo`, `bot`); для полной блокировки даже безличных клиентских `POST` до клика используйте `data-strict="block"` и `data-autohide="0"`.
11. **Уведомление РКН (`pd.rkn.gov.ru`)**: при внедрении на рабочий сайт обновите сведения в реестре операторов (см. раздел «Уведомление Роскомнадзора» в [`README.md`](./README.md)): для цели собственной статистики в режиме `strictOptIn: true` указывайте **`п. 1 ч. 1 ст. 6`** (согласие «Принять все» на связки визита) и **`п. 7 ч. 1 ст. 6`** (защита от ботов и сбоев), а не `п. 9 ч. 1 ст. 6`, и не указывайте «гражданско-правовой договор» для обычных форм обратной связи.
7. **Автосворачивание баннера через `sessionStorage`**: сворачивайте баннер без клика только на текущую вкладку (`sessionStorage`), без сохранения годовых cookie без явного действия.
8. **Страничный кэш**: если используется full-page cache, встраивайте JS-сниппет даже при прогреве кэша ботами, а `header_remove('X-Powered-By')` и `Strict-Transport-Security: max-age=31536000` выставляйте до отдачи кэша.
9. **Мобильные таблицы отчёта**: проверяйте отчёт на `390×844` — `th.n` должен переноситься, а длинный URL/punycode в первом столбце ломаться по слову/символу, не обрезая «Доля».
10. **Печать Акта РКН № 179 строго на 1 лист A4**: проверяйте через «Печать → Сохранить как PDF» по конкретному `&q=DEL-…` — шапка не должна содержать внутренних путей/крон-имён, а подпись и дата должны стоять на одной строке (`.sign-row`).
