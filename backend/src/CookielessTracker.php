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

    /** Обработчик POST /_c/collect. На optout отвечает 200 {"ok":true,"code":"DEL-..."}, иначе 204. */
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

        $now        = new \DateTime('now', $this->tz);
        $day        = $now->format('Y-m-d');
        $per        = 'd' . $day;
        $mon        = $now->format('Y-m');
        $wk         = (clone $now)->modify('monday this week')->format('Y-m-d');
        $hk         = $now->format('N') . '|' . $now->format('G');
        $allowBind  = !$this->strictOptIn || $this->hasStrictConsent();

        if ($type === 'optout') {
            [$nDv, $nDp] = $this->purgeVisitorBindings($ip, $ua, $in, $now);
            $this->agg($day, 'opt', '');
            $this->agg($day, 'optp', $path);
            $this->agg($day, 'opth', str_pad((string) $now->format('G'), 2, '0', STR_PAD_LEFT) . ':00');
            $code = 'DEL-' . $now->format('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
            $this->logStatDestruction($code, $nDv, $nDp, $path);
            // ВАЖНО: наружу отдаём ТОЛЬКО случайный ключ сверки, без числа удалённых строк!
            return ['ok' => true, 'code' => $code];
        }

        if ($type === 'clear') {
            [$nDv, $nDp] = $this->purgeVisitorBindings($ip, $ua, $in, $now);
            if ($nDv + $nDp > 0) {
                $code = 'CLR-' . $now->format('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
                $this->logStatDestruction($code, $nDv, $nDp, $path);
            }
            return ['ok' => true];
        }

        $kD      = '';
        $base    = '';
        $hD      = '';
        $baseGet = '';
        $hGet    = '';
        if ($allowBind) {
            $kD      = $this->periodKey($per);
            $base    = $this->visitorBase($ip, $ua, $in);
            $hD      = $this->hmac($kD, $base);
            $baseGet = $this->visitorBase($ip, $ua, []);
            $hGet    = $this->hmac($kD, $baseGet);
            if (!$this->strictOptIn && $type !== 'v' && $this->isOptedOut($kD, $baseGet)) {
                return null;
            }
        }

        if ($type === 'nf') {
            [$src] = $this->parseSource((string) ($in['r'] ?? ''), (string) ($in['q'] ?? ''));
            if (!$allowBind || $this->seen($this->hmac($kD, $base . '|nf|' . $path), $per)) {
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
            if ($dd >= 0 && $dd <= 100 && (!$allowBind || $this->seen($this->hmac($kD, $base . '|x|' . $path), $per))) {
                $b = $dd >= 90 ? '100' : ($dd >= 50 ? '50' : ($dd >= 25 ? '25' : '0'));
                $this->agg($day, 'rd', $path . '|' . $b);
            }
            $dur = $in['dur'] ?? -1;
            if (is_numeric($dur)) {
                $dur = (int) round((float) $dur);
                if ($dur >= 0 && $dur <= 1800) {
                    if (!$allowBind || $this->seen($this->hmac($kD, $base . '|dur|' . $path), $per)) {
                        $this->agg($day, 'durn', $path);
                        if ($dur > 0) $this->agg($day, 'durs', $path, $dur);
                    }
                    if ($allowBind && $dur >= 15 && $this->seen($this->hmac($kD, $baseGet . '|eng'), $per)) {
                        $this->agg($day, 'eng', '');
                    }
                }
            }
            if (!empty($in['ex']) && (!$allowBind || $this->seen($this->hmac($kD, $base . '|ex|' . $path), $per))) {
                $this->agg($day, 'ext', $path);
            }
            $limits = ['lcp' => [2500, 4000, 60000], 'inp' => [200, 500, 30000], 'ttfb' => [800, 1800, 60000], 'cls' => [0.1, 0.25, 50]];
            if (!$allowBind || $this->seen($this->hmac($kD, $base . '|wv|' . $path), $per)) {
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
            if (!$allowBind) {
                return null;
            }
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

        $w = (int) ($in['w'] ?? 0);
        $dev = $w <= 0 ? 'unknown' : ($w < 768 ? 'phone' : ($w < 1100 ? 'tablet' : 'desktop'));
        [$src, $cmp, $kw] = $this->parseSource((string) ($in['r'] ?? ''), (string) ($in['q'] ?? ''));
        $tzRaw = trim((string) ($in['tz'] ?? ''));
        [$scr, $dprL] = $this->screenInfo((int) ($in['sw'] ?? 0), (int) ($in['sh'] ?? 0), (float) ($in['dpr'] ?? 0));
        $isEntryJs    = !isset($in['en']) || (int) $in['en'] === 1;
        $consentClick = !empty($in['c']);

        if (!$allowBind) {
            if ($isEntryJs) {
                if ($tzRaw !== '' && \strlen($tzRaw) <= 64 && preg_match('~^[A-Za-z0-9_/+.-]{2,64}$~', $tzRaw)) $this->agg($day, 'tz', $tzRaw);
                if ($scr !== '') $this->agg($day, 'scr', $scr);
                if ($dprL !== '') $this->agg($day, 'dpr', $dprL);
            }
            return null;
        }

        if (!$this->strictOptIn) {
            try {
                $this->db->prepare('DELETE FROM stat_seen WHERE h = ?')->execute([$this->hmac($kD, $baseGet . '|opt')]);
            } catch (\Throwable $e) {
            }
        }
        [$country, $city] = $this->geoLookup($ip, $tzRaw);
        $zone = $this->geoZone($country, $city, $tzRaw);
        if (!$consentClick) {
            if (($country !== '' || $city !== '') && $this->seen($this->hmac($kD, $baseGet . '|geo'), $per)) {
                if ($country !== '') $this->agg($day, 'geoc', $country);
                if ($city !== '') $this->agg($day, 'geo', $city);
            }
            if ($zone !== '' && $this->seen($this->hmac($kD, $baseGet . '|zone'), $per)) $this->agg($day, 'zone', $zone);
            if ($tzRaw !== '' && \strlen($tzRaw) <= 64 && preg_match('~^[A-Za-z0-9_/+.-]{2,64}$~', $tzRaw) && $this->seen($this->hmac($kD, $baseGet . '|tz'), $per)) $this->agg($day, 'tz', $tzRaw);
            if ($this->seen($this->hmac($kD, $base . '|scr'), $per)) {
                if ($scr !== '') $this->agg($day, 'scr', $scr);
                if ($dprL !== '') $this->agg($day, 'dpr', $dprL);
            }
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
            if ($consentClick && $this->seen($this->hmac($kD, $baseGet . '|p|' . $path), $per)) {
                $this->agg($day, 'pu', $path);
                $this->agg($day, 'pvc', '');
            }
            if (!$consentClick) {
                $this->agg($day, 'ent', $path);
                $this->agg($day, 'src', $src);
                $this->agg($day, 'dev', $dev);
                if ($cmp !== '') $this->agg($day, 'cmp', $cmp);
                if ($kw !== '') $this->agg($day, 'kw', $kw);
            }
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
        $per = 'd' . $day;
        $mon = $now->format('Y-m');
        $wk  = (clone $now)->modify('monday this week')->format('Y-m-d');
        $hk  = $now->format('N') . '|' . $now->format('G');
        $allowBind = !$this->strictOptIn || $this->hasStrictConsent();

        $host    = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $ref     = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        $isEntry = true;
        if ($ref !== '') {
            $rh = strtolower((string) parse_url($ref, PHP_URL_HOST) . (parse_url($ref, PHP_URL_PORT) ? ':' . parse_url($ref, PHP_URL_PORT) : ''));
            if ($rh !== '' && $rh === $host) { $ref = ''; $isEntry = false; }
            elseif ($rh === '') { $ref = ''; }
        }
        $qs = (string) ($_SERVER['QUERY_STRING'] ?? '');
        [$src, $cmp, $kw] = $this->parseSource($ref, $qs !== '' ? '?' . $qs : '');
        [$br, $os]        = $this->browserOs($ua);
        $dev              = $this->visitorDevice($ua, $os, 0, 0);

        $this->agg($day, 'pv', '');
        $this->agg($day, 'pv', $path);
        if ($this->isLegalPath($path)) $this->agg($day, 'legh', str_pad((string) $now->format('G'), 2, '0', STR_PAD_LEFT) . ':00');

        if (!$allowBind) {
            if ($isEntry) {
                $this->agg($day, 'hr', $hk);
                $this->agg($day, 'ent', $path);
                $this->agg($day, 'src', $src);
                $this->agg($day, 'dev', $dev);
                if ($cmp !== '') $this->agg($day, 'cmp', $cmp);
                if ($kw !== '') $this->agg($day, 'kw', $kw);
                $this->agg($day, 'br', $br);
                $this->agg($day, 'os', $os);
                [$country, $city] = $this->geoLookup($ip, '');
                $zone = $this->geoZone($country, $city, '');
                if ($country !== '') $this->agg($day, 'geoc', $country);
                if ($city !== '') $this->agg($day, 'geo', $city);
                if ($zone !== '') $this->agg($day, 'zone', $zone);
            } elseif ($src !== 'direct') {
                $this->agg($day, 'src2', $src);
            }
            return;
        }

        $kD      = $this->periodKey($per);
        $baseGet = $this->visitorBase($ip, $ua, []);
        if (!$this->strictOptIn && $this->isOptedOut($kD, $baseGet)) {
            return;
        }
        $hGet = $this->hmac($kD, $baseGet);
        $this->agg($day, 'pvc', '');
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
        $raw = rawurldecode((string) ($_COOKIE['site_consent'] ?? ''));
        return strpos($raw, 'yes|') === 0;
    }

    private function purgeVisitorBindings(string $ip, string $ua, array $in, \DateTime $now): array
    {
        $day     = $now->format('Y-m-d');
        $mon     = $now->format('Y-m');
        $wk      = (clone $now)->modify('monday this week')->format('Y-m-d');
        $kD      = $this->periodKey('d' . $day);
        $kW      = $this->periodKey('w' . $wk);
        $kM      = $this->periodKey('m' . $mon);
        $base    = $this->visitorBase($ip, $ua, $in);
        $baseGet = $this->visitorBase($ip, $ua, []);
        $delAll  = array_values(array_unique([
            $this->hmac($kD, $base),
            $this->hmac($kD, $baseGet),
            $this->hmac($kW, $base),
            $this->hmac($kW, $baseGet),
            $this->hmac($kM, $base),
            $this->hmac($kM, $baseGet),
        ]));
        $delDp = array_values(array_unique([$delAll[0], $delAll[1]]));
        $nDv   = 0;
        $nDp   = 0;
        try {
            $st1 = $this->db->prepare('DELETE FROM stat_dv WHERE h IN (' . implode(',', array_fill(0, count($delAll), '?')) . ')');
            $st1->execute($delAll);
            $nDv = $st1->rowCount();
            $st2 = $this->db->prepare('DELETE FROM stat_dp WHERE h IN (' . implode(',', array_fill(0, count($delDp), '?')) . ')');
            $st2->execute($delDp);
            $nDp = $st2->rowCount();
            $st3 = $this->db->prepare('DELETE FROM stat_seen WHERE h IN (' . implode(',', array_fill(0, count($delAll), '?')) . ')');
            $st3->execute($delAll);
        } catch (\Throwable $e) {
        }
        return [$nDv, $nDp];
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
