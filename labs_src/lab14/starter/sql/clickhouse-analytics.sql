-- =====================================================================
-- Лабораторная работа №14. SQL-запросы для анализа событий в ClickHouse (таблица events в базе analytics).
-- Запуск всех запросов: php bin/analytics-ch.php  (или по одному: docker compose exec clickhouse clickhouse-client --user app --password secret
--   --database analytics, затем вставить текст запроса).
-- Перед запуском наполните журнал и перенесите его в ClickHouse:
--   php bin/seed-events.php && php bin/seed-search-events.php && php bin/export-events.php --all
-- Каждый запрос начинается со строки «-- @query название» и заканчивается точкой с запятой.
-- SQL в ClickHouse очень похож на PostgreSQL. Отличия, которые пригодятся здесь:
--   count()                          считает строки (то же, что COUNT(*)); countIf(условие) считает строки, где условие верно
--   toDate(occurred_at)              дата без времени («день»);   toHour(occurred_at) — час суток (0–23)
--   now() - INTERVAL 7 DAY           момент семь дней назад
--   в SELECT можно использовать псевдоним, объявленный выше (например, errors / total), и в GROUP BY, и в ORDER BY
-- Время в таблице хранится в UTC: «день» и «час» считаются по UTC (в Москве часы на три больше).
-- =====================================================================

-- @query 0. Пример (ГОТОВО): сколько событий и какая доля ошибок по дням (последние 7 дней)
SELECT toDate(occurred_at)                    AS day,
       count()                                AS total,
       countIf(type = 'server_error')         AS errors,
       round(100 * errors / total, 2)         AS error_percent
FROM events
WHERE occurred_at >= now() - INTERVAL 7 DAY
GROUP BY day
ORDER BY day;

-- @query 1. Количество событий каждого типа (от самых частых)
-- TODO 4.1  Напишите запрос: сколько событий каждого типа. В результате два столбца: type и total, строки от самых частых типов к редким.
--           Подсказка: SELECT type, count() AS total FROM events GROUP BY type ORDER BY total DESC;
--           ✔ Проверка: php bin/analytics-ch.php — первая строка результата: самый частый тип (после seed-events это task_updated),
--             сумма столбца total равна числу событий.
SELECT 'TODO 4.1' AS todo;

-- @query 2. Динамика: количество событий по дням за последние 14 дней
-- TODO 4.2  Напишите запрос: сколько событий было в каждый из последних 14 дней. Столбцы: day (дата) и total; даты по возрастанию.
--           Подсказка: день события — toDate(occurred_at); фильтр по периоду — WHERE occurred_at >= now() - INTERVAL 14 DAY.
--           ✔ Проверка: в результате не больше 15 строк; будние дни заметно «выше» выходных (на графике это будут «ступеньки»).
SELECT 'TODO 4.2' AS todo;

-- @query 3. Пять самых активных участников (сколько действий выполнил каждый)
-- TODO 4.3  Напишите запрос: кто выполнил больше всего действий. Столбцы: name (имя участника), role (роль), actions (число действий);
--           не больше пяти строк, от самого активного. События без участника (user_id = 0: ошибки до входа, чужие попытки входа) не считаем.
--           Подсказка: имя и роль уже лежат в таблице (user_name, user_role): соединять с другой таблицей не нужно; GROUP BY user_id, user_name, user_role.
--           ✔ Проверка: первым идёт «Игорь Смирнов» (после seed-events самый активный разработчик).
SELECT 'TODO 4.3' AS todo;

-- @query 4. Распределение событий по категориям за последние 7 дней (число и доля в процентах)
-- TODO 4.4  Напишите запрос: сколько событий в каждой категории за последние 7 дней и какую долю (в процентах) они составляют.
--           Столбцы: category, total, percent (доля с одним знаком после запятой, round(..., 1)); от самой большой категории.
--           Подсказка: доля = 100 * total / (всего событий за те же 7 дней); всего можно посчитать вложенным запросом:
--           (SELECT count() FROM events WHERE occurred_at >= now() - INTERVAL 7 DAY).
--           ✔ Проверка: сумма столбца percent около 100.
SELECT 'TODO 4.4' AS todo;

-- @query 5. Часы пик: сколько событий приходится на каждый час суток (по UTC)
-- TODO 4.5  Напишите запрос: в какие часы суток активность выше всего. Столбцы: hour (0–23) и total; часы по возрастанию.
--           Подсказка: час события — toHour(occurred_at).
--           ✔ Проверка: максимум приходится на 10–11 и 15 часов (так устроены тестовые данные), ночью почти ничего нет.
SELECT 'TODO 4.5' AS todo;

-- @query 6. Пример (ГОТОВО): самые частые поисковые запросы, их среднее время и сколько раз ничего не нашлось
SELECT JSONExtractString(details, 'q')                            AS query,
       count()                                                    AS searches,
       round(avg(JSONExtractUInt(details, 'took_ms')), 1)         AS avg_ms,
       countIf(JSONExtractUInt(details, 'found') = 0)             AS not_found
FROM events
WHERE type = 'search'
GROUP BY query
ORDER BY searches DESC, query
LIMIT 10;
