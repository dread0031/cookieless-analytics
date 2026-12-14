<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/CookielessTracker.php';

// Пример подключения PDO и маршрута POST /analytics/collect
$pdo = new \PDO(
    getenv('DB_DSN') ?: 'mysql:host=127.0.0.1;dbname=app;charset=utf8mb4',
    getenv('DB_USER') ?: 'app',
    getenv('DB_PASS') ?: '',
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);

$tracker = new CookielessTracker(
    db: $pdo,
    timezone: 'Europe/Moscow',
    geoDatPath: __DIR__ . '/../geo.dat',
    logBaseDir: __DIR__ . '/../logs',
    homeCity: 'Москва',
    homeTz: 'Europe/Moscow'
);

// Передавайте true только для неавторизованных посетителей (гостей)
$isGuestUser = empty($_SESSION['user_id']);
$tracker->handleCollect($isGuestUser);
