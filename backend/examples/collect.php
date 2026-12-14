<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/CookielessTracker.php';

// Пример подключения PDO и маршрута POST /_c/collect
$pdo = new \PDO(
    getenv('DB_DSN') ?: 'mysql:host=127.0.0.1;dbname=app;charset=utf8mb4',
    getenv('DB_USER') ?: 'app',
    getenv('DB_PASS') ?: '',
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);

// Важно для продакшена: выносите storage/logs и geo.dat за пределы public_html (web-root)!
$storageDir = dirname(__DIR__, 2) . '/storage';

$tracker = new CookielessTracker(
    db: $pdo,
    timezone: 'Europe/Moscow',
    geoDatPath: $storageDir . '/geo.dat',
    logBaseDir: $storageDir . '/logs',
    homeCity: 'Москва',
    homeTz: 'Europe/Moscow',
    regionCities: [],
    keepMonths: 24,
    trustedProxies: [],    // укажите IP балансировщика/CDN, если используется не-приватный прокси
    strictOptIn: true,     // true (рекомендуется для 152-ФЗ) = до «yes» считаются только обезличенные агрегаты без хешей/связок; false = opt-out режим
    rateLimitPerMin: 60,   // лимит POST-запросов в минуту с одного IP
    keyDir: $storageDir . '/keys' // хранение солей HMAC отдельно от SQL БД (авто-фолбэк в stat_key)
);

// Передавайте true только для неавторизованных посетителей (гостей)
$isGuestUser = empty($_SESSION['user_id']);
$tracker->handleCollect($isGuestUser);
