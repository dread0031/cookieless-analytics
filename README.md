# Autonomous Cookieless Web Analytics & Consent Receipt Kit

Лёгкая self-hosted система веб-аналитики **без cookie, без хранилищ браузера и без внешнего SaaS** (альтернатива Umami/Метрике в одном PHP-бэкенде) с готовым cookie-баннером, криптографическим удалением при `opt-out`, выдачей одноразового ключа сверки (`DEL-…`), 36-месячными журналами 152-ФЗ, печатным Актом на 1 лист A4 и радаром аномалий.

> [!TIP]
> Хотите быстро внедрить решение на свой сайт через ИИ-ассистента (Claude / ChatGPT / Cursor / Copilot)? Просто скормите ему единый файл [**`BLUEPRINT.md`**](./BLUEPRINT.md) — внутри уже есть 6-шаговая карта, готовый код и чек-лист приёмки.

---

> [!IMPORTANT]
> **Юридическая применимость: РФ (152-ФЗ) vs ЕС/ЕЭЗ (GDPR / ePrivacy)**
> - **Для РФ (152-ФЗ, Приказ РКН № 179):** базовый режим (`opt-out` с суточными/месячными связками до отказа и квитанцией `DEL-…`) допустим только при **локализации сервера и БД в РФ** и явном раскрытии механизма в Политике/странице о cookie (учитывайте также строгую трактовку инспекторов: при максимальной перестраховке используйте `strictOptIn: true`).
> - **Для ЕС/ЕЭЗ (GDPR / ст. 5(3) ePrivacy):** базовый режим **не является** GDPR-ready «из коробки», так как месячная связка (`mYYYY-MM`), 30-дневная атрибуция (`lmd`), сбор CWV/экрана до согласия и 10-секундное автосворачивание баннера противоречат практике CNIL/EDPB. Для ЕС обязательно включайте **`strictOptIn: true`** (`data-strict="1"` + `data-autohide="0"`).
> - **Граница модели угроз:** пока ключ периода `stat_key` не ротирован (до полуночи/конца месяца), хранение базы и сырых `access.log` веб-сервера должно быть изолировано (необратимое обезличивание наступает после ротации или немедленного `opt-out`).

## Ключевые возможности

- **Zero-Cookie & Anti-Fingerprinting:** уникальность на базе `HMAC-SHA256(norm(IP/64) | OS | dev | screen, secret_периода)` с суточной/месячной ротацией ключей (или строгий режим `strictOptIn: true`, где до клика «Принять все» считаются только обезличенные `pv`).
- **Надёжный `opt-out` + квитанция `DEL-ГГГГММДД-XXXXXXXX`:** при нажатии «Отказаться от всех» уходит 1 `POST` (на нейтральный путь `/_c/collect` или заданный в `data-collect`, чтобы не резаться блокировщиками), связки визита (`stat_dv`, `stat_dp`) удаляются из БД, а при сбое сети или блокировке UI честно сообщает об ошибке и даёт кнопку **«Повторить отправку»**.
- **Защита периметра коллектора:** `60 POST/мин` rate-limit на IP (`12/мин` на `optout`), отсечение статических/сканерных расширений в `cleanPath()`, дедупликация CWV, белый список `$trustedProxies` и защита CSV-выгрузки от формул-инъекций.
- **Защита от утечек:** сервер отдаёт в браузер **только** случайный ключ `code`, не раскрывая счётчик удалённых строк (`deleted`) через UI или DevTools → Network; `storage/logs` и `geo.dat` в примерах вынесены выше `public_html`.
- **AI-трафик и многодневная атрибуция:** выделение ИИ-источников (`ai:chatgpt`, `ai:perplexity`, `ai:claude`, `ai:gemini`, `ai:deepseek` и др.) и атрибуция лидов в пределах месяца (`lmd`).
- **Контент, 404 и Core Web Vitals:** глубина дочитывания (`0/25/50/90+%`), активное время во вкладке, битые `404` с реферером, `LCP`/`INP`/`CLS`/`TTFB` и изоляция ботов/headless.
- **Радар алярмов и журналы 152-ФЗ / Приказа РКН № 179:**
  - корреляция отказов, юридических страниц, сканеров без заголовков/headless и 404 с `<dialog>`-предупреждением;
  - append-only журналы согласий и уничтожения (36 месяцев), живой поиск по `DEL-…`, печатный Акт ровно на **1 лист A4** и безопасный CSV.

---

## Структура репозитория

```text
├── BLUEPRINT.md                  # Полный единый документ для быстрого внедрения (в т.ч. через ИИ)
├── LICENSE                       # MIT License
├── CONTRIBUTING.md               # Правила приватности и разработки
├── SECURITY.md                   # Модель безопасности и отчёт об уязвимостях
├── sql/
│   └── schema.sql                # 5 компактных таблиц (MySQL / MariaDB и PostgreSQL)
├── frontend/
│   ├── consent-banner.html       # Разметка баннера согласия и кнопки настроек
│   ├── consent-banner.css        # Стили баннера, прогресс-бара и окна квитанции DEL-…
│   ├── consent-banner.js         # Контроллер cookie-согласия, 10с автосворачивание и optout
│   └── tracker.js                # Клиентский ES5-сниппет (CWV, цели, дочитывание, 80мс optout-fallback)
├── backend/
│   ├── src/
│   │   ├── CookielessTracker.php # Серверный коллектор (PDO), гео-поиск geo.dat, боты и журналы
│   │   └── ComplianceUi.php      # Чтение журналов, таблицы дашборда, Акт A4 (?act=1) и CSV
│   └── examples/
│       ├── collect.php           # Пример эндпоинта POST /_c/collect ($strictOptIn, $trustedProxies, rate-limit)
│       └── compliance-act.php    # Пример роута печати Акта и CSV (?act=1&fmt=csv)
├── assets/
│   ├── dashboard.css             # Стили дашборда (4K/5K масштаб, мобильные таблицы, радар)
│   └── dashboard.js              # Интерактив (AI-детализация, свернуть/развернуть, поиск DEL-…)
└── scripts/
    └── verify.py                 # Проверка баланса PHP и отсутствия утечек/персональных данных
```

---

## Быстрый старт (5 минут)

1. **База данных:** выполните [`sql/schema.sql`](./sql/schema.sql) в MySQL/MariaDB или PostgreSQL.
2. **Каталоги вне `public_html`:** создайте каталог `storage/` **выше корня сайта** (`web-root`), положите туда `geo.dat` (опционально) и укажите `storage/logs` в `logBaseDir`.
3. **Бэкенд-роуты:** подключите [`CookielessTracker.php`](./backend/src/CookielessTracker.php) на рендер гостевого HTML (`$tracker->trackServerGet(...)`) и создайте эндпоинт `/_c/collect` (нейтральный URL вместо `/analytics/...`) по примеру [`backend/examples/collect.php`](./backend/examples/collect.php). Для ЕС/строгого opt-in передайте `strictOptIn: true`.
4. **Фронтенд:** подключите [`consent-banner.css`](./frontend/consent-banner.css), [`consent-banner.html`](./frontend/consent-banner.html), [`consent-banner.js`](./frontend/consent-banner.js) (`data-collect="/_c/collect"`, а для ЕС — `data-autohide="0" data-strict="1"`) и [`tracker.js`](./frontend/tracker.js) перед `</body>`.
5. **Формы сайта:** при успешной отправке форм вызывайте `$tracker->logConsent(...)` (с сохранением `doc_version` и `SHA-256` текстов согласий).
6. **Закрытая статистика и Акт:** подключите [`ComplianceUi.php`](./backend/src/ComplianceUi.php), [`assets/dashboard.css`](./assets/dashboard.css) и [`assets/dashboard.js`](./assets/dashboard.js) на защищённый админский роут (см. [`backend/examples/compliance-act.php`](./backend/examples/compliance-act.php)).

---

## Проверка

```bash
python3 scripts/verify.py
```

## Лицензия

Распространяется по лицензии [MIT](./LICENSE).
