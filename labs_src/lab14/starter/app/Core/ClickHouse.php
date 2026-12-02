<?php
// app/Core/ClickHouse.php — клиент аналитической базы данных ClickHouse (лабораторная работа №14).
//
// ClickHouse — база данных для анализа больших объёмов событий: она хранит данные по столбцам и очень быстро считает суммы,
// количества и средние по миллионам строк. PostgreSQL остаётся главной базой приложения (там живут задачи, проекты, участники,
// журнал событий), а ClickHouse получает КОПИЮ журнала и отвечает на вопросы вроде «сколько было событий каждого типа по дням».
//
// Как приложение разговаривает с ClickHouse: через HTTP, как с обычным сайтом. Запрос — это POST на порт 8123:
//     POST http://localhost:8123/?database=analytics        тело запроса:  SELECT count() FROM events FORMAT JSONEachRow
//     заголовки X-ClickHouse-User и X-ClickHouse-Key — имя и пароль.
// Ответ — текст; в формате JSONEachRow это строки JSON, по одной на каждую строку результата. Отдельная библиотека не нужна: хватает curl.
//
// Если ClickHouse недоступен, методы бросают исключение с кодом 503. Приложение не падает: выгрузка событий (app/Jobs/EventsExportJob.php)
// просто откладывает работу, а запросы пользователей к PostgreSQL продолжают работать.

declare(strict_types=1);

namespace App\Core;

final class ClickHouse
{
    // Включена ли выгрузка в ClickHouse (ГОТОВО). CLICKHOUSE_ENABLED=0 выключает её целиком.
    public static function enabled(): bool
    {
        return (bool) config('clickhouse')['enabled'];
    }

    // Отправляет запрос в ClickHouse и возвращает ответ как текст.
    //   $sql      — текст запроса;
    //   $body     — данные для вставки (строки JSON); если указаны, запрос уходит в адрес (параметр query), а тело занимают данные;
    //   $settings — настройки запроса (например, ['output_format_json_quote_64bit_integers' => 0]); они передаются в адресе.
    // Ошибки: ClickHouse недоступен — исключение с кодом 503; ClickHouse ответил ошибкой (неверный запрос, нет таблицы) — исключение с её текстом.
    public static function request(string $sql, string $body = '', array $settings = []): string
    {
        // TODO 1.1  Запрос к ClickHouse по HTTP. Метод должен отправить запрос на адрес из config('clickhouse') и вернуть текст ответа:
        //             1) $c = config('clickhouse');  — там url, database, user, password и таймауты;
        //             2) адрес: $c['url'] . '/?' . http_build_query($settings + ['database' => $c['database']]);
        //                (настройки из $settings стоят первыми, чтобы при необходимости заменить базу: ['database' => 'default']);
        //                если $body не пустой, то в параметры адреса добавьте 'query' => $sql (данные для вставки занимают тело запроса,
        //                а сам запрос INSERT ... FORMAT JSONEachRow переезжает в адрес);
        //             3) curl: метод POST, тело — $body (если оно есть) или $sql; заголовки 'X-ClickHouse-User: ' . $c['user']
        //                и 'X-ClickHouse-Key: ' . $c['password']; CURLOPT_RETURNTRANSFER; таймауты $c['connect_timeout'] и $c['timeout'];
        //             4) curl_exec вернул false — ClickHouse недоступен: throw new \RuntimeException('ClickHouse недоступен (...): ' . curl_error($ch), 503);
        //             5) код ответа не 200 (curl_getinfo($ch, CURLINFO_RESPONSE_CODE)) — ошибка запроса: исключение с первой строкой ответа
        //                (там написано, что не так, например «Table analytics.nope does not exist»);
        //             6) иначе верните текст ответа.
        //           Подсказка:
        //              $c = config('clickhouse');
        //              $params = $settings + ['database' => $c['database']];
        //              if ($body !== '') { $params['query'] = $sql; }
        //              $ch = curl_init($c['url'] . '/?' . http_build_query($params));
        //              curl_setopt_array($ch, [
        //                  CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body !== '' ? $body : $sql,
        //                  CURLOPT_HTTPHEADER => ['X-ClickHouse-User: ' . $c['user'], 'X-ClickHouse-Key: ' . $c['password']],
        //                  CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => $c['connect_timeout'], CURLOPT_TIMEOUT => $c['timeout'],
        //              ]);
        //              $response = curl_exec($ch);
        //              if ($response === false) { ... throw new \RuntimeException('ClickHouse недоступен (' . $c['url'] . '): ' . curl_error($ch), 503); }
        //              $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        //              if ($status !== 200) { throw new \RuntimeException('ClickHouse: ' . trim(explode("\n", $response)[0])); }
        //              return $response;
        //           ✔ Проверка: php bin/clickhouse-check.php — «ClickHouse отвечает: версия 25.8...»;
        //             CLICKHOUSE_PORT=1 php bin/clickhouse-check.php — понятное сообщение «ClickHouse недоступен» и код завершения 1.
        throw new \RuntimeException('ClickHouse::request() не написан (TODO 1.1)', 503);
    }

    // Выполняет запрос на выборку и возвращает строки результата как массивы: [['type' => 'login', 'total' => 42], ...].
    //   $params — значения для параметров запроса: query('SELECT ... WHERE id = {id:UInt32}', ['id' => 5]).
    //   Параметры подставляет сам ClickHouse, а не склейка строк: так значение не может превратиться в часть запроса (защита от SQL-инъекций).
    public static function query(string $sql, array $params = []): array
    {
        // TODO 1.2  Запрос на выборку. Метод превращает ответ ClickHouse в массив строк:
        //             1) добавьте к запросу формат ответа: rtrim(trim($sql), ';') . ' FORMAT JSONEachRow'
        //                (JSONEachRow: каждая строка результата — отдельная строка с JSON);
        //             2) отправьте его методом self::request($sql, '', $settings), где в $settings есть
        //                'output_format_json_quote_64bit_integers' => 0 (без этого числа типа UInt64, например count(), придут строками)
        //                и для каждого параметра из $params пара 'param_' . $имя => $значение;
        //             3) разбейте ответ на строки (explode("\n", $text)), пропустите пустые и превратите каждую в массив: json_decode($line, true).
        //           Подсказка:
        //              $settings = ['output_format_json_quote_64bit_integers' => 0];
        //              foreach ($params as $name => $value) { $settings['param_' . $name] = $value; }
        //              $text = self::request(rtrim(trim($sql), ';') . ' FORMAT JSONEachRow', '', $settings);
        //              $rows = [];
        //              foreach (explode("\n", $text) as $line) {
        //                  if ($line !== '') { $rows[] = json_decode($line, true); }
        //              }
        //              return $rows;
        //           ✔ Проверка: php bin/clickhouse-check.php — «проверочный запрос SELECT 1 + 1 вернул 2».
        return [];
    }

    // Выполняет запрос без результата (создание таблицы, очистка): CREATE, DROP, TRUNCATE (ГОТОВО).
    public static function execute(string $sql): void
    {
        self::request($sql);
    }

    // Вставляет строки в таблицу одним запросом и возвращает их число.
    //   $rows — массив строк-массивов с именами столбцов: [['id' => 1, 'type' => 'login', ...], ...].
    // В ClickHouse данные вставляют ПАЧКАМИ: одна вставка тысяч строк стоит почти как одна вставка одной строки,
    // а тысяча вставок по одной строке завалит сервер служебной работой (каждая вставка создаёт отдельный кусок данных).
    public static function insert(string $table, array $rows): int
    {
        if ($rows === []) {
            return 0;
        }
        if (!preg_match('/^[a-z_]+$/', $table)) {
            throw new \InvalidArgumentException('Недопустимое имя таблицы: ' . $table);   // имя таблицы подставляется в запрос: проверяем его (ГОТОВО)
        }
        // TODO 2.2  Вставка пачкой. Формат JSONEachRow: каждая строка таблицы — отдельная строка с JSON, строки разделены переводом строки.
        //             1) превратите каждую строку массива в JSON: json_encode($row, JSON_UNESCAPED_UNICODE);
        //             2) склейте их через "\n": implode("\n", $lines);
        //             3) отправьте: self::request('INSERT INTO ' . $table . ' FORMAT JSONEachRow', $данные);  (данные идут в теле запроса);
        //             4) верните число вставленных строк: count($rows).
        //           Подсказка:
        //              $lines = array_map(fn(array $row): string => json_encode($row, JSON_UNESCAPED_UNICODE), $rows);
        //              self::request('INSERT INTO ' . $table . ' FORMAT JSONEachRow', implode("\n", $lines));
        //              return count($rows);
        //           ✔ Проверка: php bin/clickhouse-check.php — «тестовая вставка: 2 строки, прочитано 2» (после выполнения 2.1: таблица создана).
        return 0;
    }

    // Отвечает ли ClickHouse (ГОТОВО): true, если запрос SELECT 1 выполнился.
    public static function ping(): bool
    {
        try {
            return trim(self::request('SELECT 1')) === '1';
        } catch (\Throwable) {
            return false;
        }
    }
}
