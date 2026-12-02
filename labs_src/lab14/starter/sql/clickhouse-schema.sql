-- =====================================================================
-- Лабораторная работа №14. Таблица событий в ClickHouse (база analytics).
-- Выполняется командой php bin/clickhouse-init.php (база создаётся автоматически; повторный запуск ничего не ломает).
-- Таблица — копия журнала событий из PostgreSQL (таблица events) с одним отличием: имя и роль участника хранятся прямо в строке события.
-- В ClickHouse так принято: данные «разворачивают» заранее, чтобы запросам не приходилось соединять таблицы (JOIN), а выборки
-- читали только нужные столбцы.
--
-- Типы столбцов:
--   UInt64 / UInt32          целые числа без знака. Если участник неизвестен (ошибка до входа, неудачный вход), user_id = 0
--                            (в ClickHouse избегают NULL: столбец с NULL хранится и читается медленнее)
--   DateTime64(3, 'UTC')     дата и время с точностью до миллисекунды; хранятся в UTC
--   LowCardinality(String)   строка из небольшого набора значений (тип события, роль): ClickHouse хранит словарь значений и ссылки на него,
--                            поэтому такой столбец занимает в разы меньше места и считается быстрее обычной строки
--   String                   обычная строка (описание, JSON с дополнительными данными)
-- Знак точки с запятой в этом файле ставится только в конце запроса: по нему скрипт разбивает файл на запросы.
-- =====================================================================

CREATE TABLE IF NOT EXISTS events
(
    id           UInt64,                          -- номер события в PostgreSQL (по нему выгрузка понимает, что уже перенесено)
    occurred_at  DateTime64(3, 'UTC'),            -- когда произошло
    type         LowCardinality(String),          -- login, task_created, server_error, search ...
    category     LowCardinality(String),          -- auth, data, system, search
    user_id      UInt32,                          -- 0 — участник неизвестен
    user_name    LowCardinality(String),          -- имя участника на момент выгрузки (пусто, если неизвестен)
    user_role    LowCardinality(String),          -- manager, developer, tester
    entity_type  LowCardinality(String),          -- task, project, user (пусто, если не относится к объекту)
    entity_id    UInt32,                          -- номер объекта (0, если не относится)
    description  String,
    details      String,                          -- дополнительные данные: JSON в виде текста (читаются функциями JSONExtract...)
    ip           String,
    request_id   String
)
-- TODO 2.1  Движок и ключи таблицы. Колонки уже описаны, осталось сказать ClickHouse, КАК хранить данные. Замените строку ENGINE = Memory
--           на три строки (данные в Memory пропадают при перезапуске и не умеют ничего из того, ради чего ClickHouse нужен):
--             ENGINE = MergeTree                       -- основной движок ClickHouse
--             PARTITION BY toYYYYMM(occurred_at)       -- раздел (partition) на каждый месяц: год и месяц из даты события
--             ORDER BY (toDate(occurred_at), type, id);   -- порядок хранения (он же первичный ключ): день, тип, номер
--           Зачем так. ORDER BY — главное решение в ClickHouse: данные лежат отсортированными по этому ключу, и запрос, который
--           ограничивает день или тип, пропускает почти все данные, не читая их. Мы чаще всего спрашиваем «за период» и «по типам»,
--           поэтому день и тип стоят первыми; id добавлен последним, чтобы порядок был однозначным. PARTITION BY делит данные по месяцам:
--           запрос за неделю не трогает остальные месяцы, а устаревший месяц удаляется одной командой.
--           ✔ Проверка: php bin/clickhouse-init.php --recreate (таблица пересоздаётся), затем
--             docker compose exec clickhouse clickhouse-client --user app --password secret -q "SHOW CREATE TABLE analytics.events"
--             в ответе есть MergeTree, PARTITION BY и ORDER BY (или: php bin/clickhouse-check.php).
ENGINE = Memory;
