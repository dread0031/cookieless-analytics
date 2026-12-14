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
