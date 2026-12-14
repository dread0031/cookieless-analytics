<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/ComplianceUi.php';

// ОБЯЗАТЕЛЬНО: проверьте авторизацию администратора; гостям отдавайте 302 на главную!
if (empty($_SESSION['is_admin'])) {
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');
    header('Location: /', true, 302);
    exit;
}

$tz = new \DateTimeZone('Europe/Moscow');
// Должен указывать на тот же каталог logs вне public_html, что и в collect.php
$logDir = dirname(__DIR__, 2) . '/storage/logs';
$operator = 'ИП / ООО «Название оператора», ИНН 0000000000, адрес; e-mail: privacy@example.com';
$siteUrl = 'https://example.com/';

$sum = complianceSummary($logDir, $operator);

if (($_GET['fmt'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="destruction-act-' . date('Y-m-d') . '.csv"');
    echo exportDestructionCsv($sum, $siteUrl);
    exit;
}

$q = trim((string) ($_GET['q'] ?? ''));
echo renderDestructionAct($sum, '/admin/stats', $siteUrl, $tz, $q);
