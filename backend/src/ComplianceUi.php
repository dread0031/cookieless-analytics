<?php

declare(strict_types=1);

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
