# Панель Grafana: как устроена и как построить её руками

Grafana рисует графики по данным из ClickHouse. Сама она данные не хранит: каждая визуализация — это SQL-запрос, который выполняется при открытии страницы.
В этой работе всё подключается автоматически из папки `src/grafana/`; вручную остаётся только построить визуализации и сохранить их в файл.

## 1. Как Grafana подключается к ClickHouse (provisioning)

В `docker-compose.yml` у Grafana есть две подключённые папки:

| Папка проекта | Куда подключена в контейнере | Что в ней |
|---------------|------------------------------|-----------|
| `grafana/provisioning` | `/etc/grafana/provisioning` | `datasources/clickhouse.yml` — источник данных; `dashboards/dashboards.yml` — откуда брать панели |
| `grafana/dashboards` | `/var/lib/grafana/dashboards` | файлы панелей (`events.json`) |

Файл `datasources/clickhouse.yml` говорит Grafana: «есть источник данных типа ClickHouse, адрес `clickhouse:8123` (имя сервиса из `docker-compose.yml`), база `analytics`, пользователь `app`». Поэтому при первом запуске ничего вводить не нужно. Проверить можно в Grafana: **Connections → Data sources → ClickHouse → Save & test**: «Data source is working».

![Источник данных ClickHouse](../images/09-grafana-datasource.png)

Первый запуск Grafana скачивает плагин `grafana-clickhouse-datasource` (переменная `GF_INSTALL_PLUGINS`): нужен интернет и одна-две минуты.
Вход: `http://localhost:3000`, логин `admin`, пароль `admin`. Смотреть готовые панели можно и без входа.

## 2. Готовая панель

Файл `grafana/dashboards/events.json` описывает панель «Журнал событий: обзор». Одиннадцать визуализаций, у каждой свой запрос:

| Визуализация | Тип | Запрос (кратко) | Что показывает |
|--------------|-----|-----------------|----------------|
| Всего событий, Ошибок сервера, Неудачных входов, Поисковых запросов | Stat | `count()`, `countIf(type = '...')` | четыре главных числа за период |
| События по типам | Bar chart | `GROUP BY type` | какие действия самые частые |
| События по категориям | Pie chart | `GROUP BY category` | из каких долей состоит журнал |
| События по дням | Time series (столбцы) | `toStartOfDay(occurred_at) AS time`, `GROUP BY time` | ритм: будни и выходные |
| Ошибки сервера по дням | Time series (столбцы) | `countIf(type = 'server_error')` по дням | день аварии виден как всплеск |
| Самые активные участники | Table | `GROUP BY user_id, user_name, user_role` | кто работает больше всех |
| Часы пик | Bar chart | `toHour(occurred_at)` | в какие часы активность выше |
| Самые частые поисковые запросы | Table | `JSONExtractString(details, 'q')` | что ищут, сколько ждут, что не находится |

![Панель Grafana](../images/07-grafana-dashboard.png)

## 3. Как построить визуализацию руками

На примере «События по типам» (столбчатая диаграмма).

1. Откройте панель, вверху справа нажмите **Edit**, затем **Add → Visualization**.
2. В выпадающем списке **Data source** выберите **ClickHouse**.
3. В редакторе запроса переключитесь с **Query Builder** на **SQL Editor** и вставьте запрос:

   ```sql
   SELECT type, count() AS total
   FROM events
   WHERE $__timeFilter(occurred_at)
   GROUP BY type
   ORDER BY total DESC
   ```

   `$__timeFilter(occurred_at)` — макрос Grafana: он превращается в условие по времени, выбранному в правом верхнем углу («Last 30 days»). Без него запрос считал бы всё время и не реагировал на выбор периода.
4. Выберите **Format → Table** (под редактором запроса). Для графика по времени выбирают **Time series**, и тогда в запросе обязателен столбец `time`.
5. Справа вверху выберите тип визуализации: **Bar chart**. В поле **Title** впишите «События по типам».
6. Нажмите **Back to dashboard**.

![Редактор визуализации](../images/08-grafana-editor.png)

Остальные три визуализации устроены так же, меняются запрос, формат и тип:

| Название | Тип | Формат | Запрос |
|----------|-----|--------|--------|
| События по дням | Time series | Time series | `SELECT toStartOfDay(occurred_at) AS time, count() AS events FROM events WHERE $__timeFilter(occurred_at) GROUP BY time ORDER BY time` |
| События по категориям | Pie chart | Table | `SELECT category, count() AS total FROM events WHERE $__timeFilter(occurred_at) GROUP BY category ORDER BY total DESC` |
| Самые активные участники | Table | Table | `SELECT user_name, user_role, count() AS actions FROM events WHERE $__timeFilter(occurred_at) AND user_id != 0 GROUP BY user_id, user_name, user_role ORDER BY actions DESC LIMIT 10` |

Если график пустой («No data»): проверьте, что события перенесены (`php bin/export-events.php --status`), что выбран нужный период и что для Time series в запросе есть столбец `time`.

## 4. Как сохранить панель в репозиторий

Панель, собранная мышью, живёт только внутри Grafana и пропадёт, если удалить контейнер. Чтобы она подключалась при каждом запуске и попадала в Git:

1. Нажмите **Save dashboard** (значок дискеты) и подтвердите.
2. Откройте **Export → Export as JSON**. Галочку «Export for sharing externally» **не ставьте**: тогда ссылки на источник данных останутся рабочими.
3. Нажмите **Copy to clipboard** и вставьте весь текст в файл `grafana/dashboards/events.json`, заменив старое содержимое.
4. Через десять секунд Grafana сама перечитает файл (`updateIntervalSeconds: 10` в `dashboards.yml`). Закоммитьте файл.

Автотесты (раздел 25) проверяют именно этот файл: что в нём есть столбчатая диаграмма, линейный график, круговая диаграмма и таблица, у каждой визуализации свой запрос к `events` с условием по времени, а запросы возвращают данные (тест отправляет их в Grafana сам).
