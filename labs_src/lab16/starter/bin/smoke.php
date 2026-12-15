<?php
// bin/smoke.php — «дымовая» проверка всей системы: работает ли каждый компонент и дружат ли они между собой (лабораторная работа №16).
//
// Название «smoke test» пришло из электроники: включили устройство, и если не пошёл дым, можно проверять дальше.
// Скрипт за несколько секунд проверяет все программы системы и для каждой печатает результат:
//   ✔  всё хорошо        ✘  сломано (с подсказкой, что делать)        !  работает, но есть замечание        —  пропущено (необязательный компонент не запущен)
//
// Запуск (сервер приложения должен работать: php -S localhost:8000 -t public):
//     php bin/smoke.php
//     php bin/smoke.php --url=http://localhost:8080      # другой адрес сервера
//     php bin/smoke.php --strict                          # необязательные компоненты тоже обязательны (для полного стенда перед демонстрацией)
//     php bin/smoke.php --no-worker                       # не запускать воркер самому (проверить работающий)
// Код завершения: 0 — все обязательные компоненты в порядке, 1 — есть ✘.
//
// Какие компоненты обязательны: PostgreSQL, Redis, кеш, очередь с воркером, REST API с входом, журнал событий и AI-сервис (в режиме mock).
// Необязательны (на слабом компьютере их можно не запускать): OpenSearch (поиск работает через PostgreSQL), ClickHouse и Grafana (аналитика).

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
define('APP_PATH', BASE_PATH . '/app');
require APP_PATH . '/autoload.php';
require APP_PATH . '/helpers.php';

use App\Core\Cache;
use App\Core\ClickHouse;
use App\Core\Database;
use App\Core\Queue;
use App\Core\Search;

$options = getopt('', ['url::', 'strict', 'no-worker']);
$base = rtrim((string) ($options['url'] ?? 'http://localhost:8000'), '/');
$strict = isset($options['strict']);
$noWorker = isset($options['no-worker']);

// ---------------------------------------------------------------------
// Инструменты (ГОТОВО)
// ---------------------------------------------------------------------

// Результаты проверок: ['ok'|'fail'|'warn'|'skip', сообщение, подсказка]
function ok(string $message): array { return ['ok', $message, '']; }
function fail(string $message, string $hint): array { return ['fail', $message, $hint]; }
function warn(string $message, string $hint = ''): array { return ['warn', $message, $hint]; }
function skip(string $message): array { return ['skip', $message, '']; }

// HTTP-запрос к приложению. Возвращает ['status' => код (0, если сервер не ответил), 'headers' => [...], 'json' => массив|null].
function http(string $method, string $url, ?string $token = null, ?array $body = null, ?string $basicAuth = null): array
{
    $headers = ['Accept: application/json'];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    $context = stream_context_create(['http' => [
        'method' => $method, 'header' => implode("\r\n", $headers) . ($basicAuth !== null ? "\r\nAuthorization: Basic " . base64_encode($basicAuth) : ''),
        'content' => $body !== null ? json_encode($body, JSON_UNESCAPED_UNICODE) : '', 'ignore_errors' => true, 'timeout' => 10,
    ]]);
    $text = @file_get_contents($url, false, $context);
    if ($text === false) {
        return ['status' => 0, 'headers' => [], 'json' => null];
    }
    $status = 0;
    $responseHeaders = [];
    foreach ($http_response_header as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
            $status = (int) $m[1];
        } elseif (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $responseHeaders[strtolower(trim($name))] = trim($value);
        }
    }
    return ['status' => $status, 'headers' => $responseHeaders, 'json' => json_decode($text, true)];
}

// Токен руководителя (Анны) для проверок API: [токен|null, текст ошибки]
function managerToken(): array
{
    global $base;
    static $result = null;
    if ($result === null) {
        $r = http('POST', $base . '/api/auth/login', null, ['email' => 'anna@example.com', 'password' => '123456']);
        if ($r['status'] === 0) {
            $result = [null, "сервер не отвечает на $base (запустите: php -S localhost:8000 -t public)"];
        } elseif ($r['status'] !== 200) {
            $result = [null, 'вход под anna@example.com вернул код ' . $r['status'] . ' (база создана? php bin/init-db.php)'];
        } else {
            $result = [$r['json']['token'] ?? null, ''];
        }
    }
    return $result;
}

// Запускает воркер, который выполняет всё, что есть в очереди, и выходит. Возвращает вывод воркера.
function runWorker(): string
{
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(BASE_PATH . '/bin/worker.php') . ' --until-empty';
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, BASE_PATH, array_merge(getenv(), ['NOTIFY_SECONDS' => '0', 'REPORT_SECONDS' => '0']));
    $log = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    return $log;
}

// ---------------------------------------------------------------------
// Проверки компонентов
// ---------------------------------------------------------------------

// PostgreSQL: есть ли подключение и все ли таблицы на месте (миграции выполнены).
function checkDatabase(): array
{
    // TODO 1.1  Проверка PostgreSQL. Функция возвращает результат проверки: ok('сообщение'), fail('сообщение', 'подсказка') (готовые функции выше).
    //             1) подключитесь: $pdo = Database::connection(); если подключиться нельзя, он бросает исключение: поймайте его (try/catch)
    //                и верните fail('нет подключения к PostgreSQL: ...', 'подсказка: docker compose up -d, переменные DB_HOST и DB_PORT');
    //             2) проверьте, что на месте все таблицы из sql/schema.sql: users, projects, tasks, auth_tokens, notifications, report_requests, events, ai_jobs.
    //                Список имеющихся таблиц даёт запрос
    //                   SELECT table_name FROM information_schema.tables WHERE table_schema = 'public'
    //                (результат: $pdo->query(...)->fetchAll(PDO::FETCH_COLUMN)); недостающие найдёт array_diff($expected, $have);
    //             3) если чего-то нет — fail('нет таблиц: ...', 'php bin/init-db.php или php bin/reset-db.php'), иначе ok('подключение есть, таблиц: ...').
    //           ✔ Проверка: php bin/smoke.php — строка «PostgreSQL и таблицы» стала ✔; остановите базу (docker compose stop db): стала ✘ с подсказкой.
    return fail('проверка не написана (TODO 1.1)', 'допишите функцию checkDatabase в bin/smoke.php');
}

// Redis: отвечает ли сервер.
function checkRedis(): array
{
    // TODO 1.2  Проверка Redis и очереди. Две функции: checkRedis (здесь) и checkQueue (ниже).
    //           checkRedis: $redis = Queue::redis();  (подключение; при недоступном Redis бросает исключение с готовым понятным текстом: поймайте его и верните
    //           fail($e->getMessage(), 'подсказка: docker compose up -d, переменные REDIS_HOST и REDIS_PORT')); версию возьмите из
    //           $redis->info('server')['redis_version'] и верните ok('отвечает, версия ...').
    //           ✔ Проверка: php bin/smoke.php — «Redis» ✔; REDIS_PORT=1 php bin/smoke.php — ✘ с подсказкой.
    return fail('проверка не написана (TODO 1.2)', 'допишите функцию checkRedis в bin/smoke.php');
}

// Очередь и воркер: поставленная задача должна быть выполнена.
function checkQueue(): array
{
    global $noWorker;
    // TODO 1.2  (продолжение)  checkQueue: поставьте учебную задачу в очередь и убедитесь, что её выполняет воркер.
    //             1) $id = Queue::push('demo', ['seconds' => 0]);  — если пустая строка, push из лабораторной №11 не работает: fail(...);
    //             2) подождите до 5 секунд, пока воркер (если он уже запущен в другом окне) возьмёт задачу: в цикле смотрите Queue::stats()
    //                (ключи 'waiting' и 'processing'); когда в обоих нули — задача выполнена: верните ok('задача выполнена воркером');
    //             3) если за 5 секунд ничего не случилось и воркер не работает, запустите свой на время проверки: runWorker() (готовая функция выше),
    //                затем снова Queue::stats(): нули (и 'dead' = 0) — warn('очередь работает, но воркер не запущен', 'php bin/worker.php'), иначе fail(...).
    //           ✔ Проверка: с запущенным воркером — «Очередь и воркер» ✔; без воркера — ! (предупреждение), а смоук сам доделал задачу.
    return fail('проверка не написана (TODO 1.2)', 'допишите функцию checkQueue в bin/smoke.php');
}

// REST API и вход: сервер отвечает, без токена 401, с токеном данные.
function checkApi(): array
{
    global $base;
    // TODO 1.3  Проверка REST API и входа. Используйте готовую функцию http(метод, адрес, токен): она возвращает ['status' => код, 'headers' => [...], 'json' => ...]
    //           (status = 0, если сервер не отвечает); адрес сервера лежит в переменной $base, токен Анны даёт managerToken().
    //             1) GET $base/api/tasks без токена: status 0 — fail('сервер не отвечает', 'запустите php -S localhost:8000 -t public'); не 401 — fail(...);
    //             2) POST $base/api/auth/login с неверным паролем (тело ['email' => 'anna@example.com', 'password' => 'неверный']): должно быть 401;
    //             3) [$token, $error] = managerToken();  токен null — fail($error, ...);
    //             4) GET $base/api/tasks с токеном: 200 и массив в json — ok('401 без токена, вход работает, задач в списке: ...').
    //           ✔ Проверка: php bin/smoke.php — «REST API и вход» ✔; остановите сервер: ✘ с подсказкой, как его запустить.
    return fail('проверка не написана (TODO 1.3)', 'допишите функцию checkApi в bin/smoke.php');
}

// Кеш: второй одинаковый запрос должен прийти из Redis (заголовок X-Cache: HIT).
function checkCache(): array
{
    global $base;
    // TODO 1.3  (продолжение)  checkCache: кеш работает, если ВТОРОЙ одинаковый запрос приходит из Redis.
    //             1) токен: [$token, $error] = managerToken();  null — fail($error, ...);
    //             2) дважды подряд GET $base/api/projects с токеном (первый запрос мог положить список в кеш);
    //             3) заголовок второго ответа: $second['headers']['x-cache'] (имена заголовков в нижнем регистре): 'HIT' — ok(...);
    //                'BYPASS' — fail('кеш не работает (Redis недоступен приложению или кеш выключен)', 'проверьте REDIS_PORT у сервера'); иное — fail(...).
    //           ✔ Проверка: «Кеш» ✔; CACHE_ENABLED=0 php -S localhost:8000 -t public — ✘ с подсказкой.
    return fail('проверка не написана (TODO 1.3)', 'допишите функцию checkCache в bin/smoke.php');
}

// Журнал событий: API отдаёт события (только руководителю), в таблице есть записи.
function checkEvents(): array
{
    global $base;
    [$token, $error] = managerToken();
    if ($token === null) {
        return fail($error, 'см. проверку REST API');
    }
    $r = http('GET', $base . '/api/events?limit=1', $token);
    if ($r['status'] !== 200) {
        return fail('GET /api/events вернул ' . $r['status'], 'лабораторная работа №12, часть 3 (EventApiController)');
    }
    $total = (int) ($r['headers']['x-total-count'] ?? 0);
    if ($total === 0) {
        return fail('журнал пуст (хотя вход Анны уже должен быть записан)', 'лабораторная работа №12, часть 2 (Events::log, AuthController)');
    }
    return ok("в журнале событий записей: $total");
}

// OpenSearch (необязательно): отвечает ли сервер и ищет ли приложение через него.
function checkSearch(): array
{
    global $base;
    if (!config('search')['enabled']) {
        return skip('выключен (SEARCH_ENABLED=0): поиск работает через PostgreSQL');
    }
    try {
        $ping = Search::ping();
    } catch (Throwable $e) {
        $ping = false;
    }
    if (!$ping) {
        return skip('не запущен (' . config('search')['url'] . '): поиск работает через PostgreSQL. Запуск: docker compose --profile search up -d');
    }
    [$token] = managerToken();
    $r = http('GET', $base . '/api/search?q=' . rawurlencode('форма'), $token);   // «форму» из названия задачи находит только настоящий поиск: с учётом словоформ
    $engine = $r['headers']['x-search-engine'] ?? '?';
    if ($engine !== 'opensearch') {
        return fail("OpenSearch запущен, но приложение ищет через «{$engine}»", 'php bin/reindex.php; проверьте OPENSEARCH_PORT у сервера приложения');
    }
    return ok('версия ' . Search::version() . ', приложение ищет через него (X-Search-Engine: opensearch), найдено по слову «форма»: ' . ($r['headers']['x-total-count'] ?? '?'));
}

// ClickHouse (необязательно): отвечает ли сервер, есть ли таблица и выгружаются ли события.
function checkClickHouse(): array
{
    if (!config('clickhouse')['enabled']) {
        return skip('выключен (CLICKHOUSE_ENABLED=0): журнал остаётся только в PostgreSQL');
    }
    if (!ClickHouse::ping()) {
        return skip('не запущен (' . config('clickhouse')['url'] . '): аналитика недоступна. Запуск: docker compose --profile analytics up -d');
    }
    try {
        $inCh = (int) (ClickHouse::query('SELECT count() AS n FROM events')[0]['n'] ?? 0);
    } catch (Throwable $e) {
        return fail('ClickHouse работает, но таблицы events нет: ' . $e->getMessage(), 'php bin/clickhouse-init.php');
    }
    $inPg = (int) Database::connection()->query('SELECT COUNT(*) FROM events')->fetchColumn();
    if ($inCh === 0 && $inPg > 0) {
        return warn("события в ClickHouse не выгружены (в PostgreSQL их $inPg, в ClickHouse 0)", 'php bin/export-events.php --all или запустите воркер: php bin/worker.php');
    }
    return ok("таблица events есть, событий в ClickHouse: $inCh (в PostgreSQL: $inPg)");
}

// Grafana (необязательно): отвечает ли сервер и подключён ли источник данных ClickHouse.
function checkGrafana(): array
{
    $url = rtrim(getenv('GRAFANA_URL') ?: 'http://127.0.0.1:' . (getenv('GRAFANA_PORT') ?: '3000'), '/');
    $health = http('GET', $url . '/api/health');
    if ($health['status'] !== 200) {
        return skip("не запущена ($url): панели недоступны. Запуск: docker compose --profile analytics up -d");
    }
    $sources = http('GET', $url . '/api/datasources', null, null, 'admin:admin');
    $names = $sources['status'] === 200 && is_array($sources['json']) ? array_column($sources['json'], 'name') : [];
    if ($names === []) {
        return warn('Grafana работает (версия ' . ($health['json']['version'] ?? '?') . '), но источников данных не видно (вход admin / admin изменён?)', 'откройте ' . $url . ' → Connections → Data sources');
    }
    return ok('версия ' . ($health['json']['version'] ?? '?') . ', источники данных: ' . implode(', ', $names));
}

// AI-сервис: какой адаптер подключён и отвечает ли он.
function checkAi(): array
{
    global $base;
    [$token, $error] = managerToken();
    if ($token === null) {
        return fail($error, 'см. проверку REST API');
    }
    $status = http('GET', $base . '/api/ai/status', $token);
    if ($status['status'] !== 200) {
        return fail('GET /api/ai/status вернул ' . $status['status'], 'лабораторная работа №15 (AiApiController)');
    }
    $r = http('POST', $base . '/api/ai/describe', $token, ['title' => 'Подключить оплату картой']);
    if ($r['status'] !== 200) {
        return fail('POST /api/ai/describe вернул ' . $r['status'] . ': ' . ($r['json']['error'] ?? ''), 'AI_MODE=mock работает без ключа и сети; для настоящего AI проверьте ключ и AI_TIMEOUT');
    }
    $mode = $status['json']['mode'] ?? '?';
    return ok("режим $mode, модель " . ($status['json']['model'] ?? '?') . ', описание получено' . ($mode === 'mock' ? ' (mock: ответы «ненастоящие», без сети)' : ''));
}

// ---------------------------------------------------------------------
// Запуск проверок и итог (ГОТОВО)
// ---------------------------------------------------------------------

$checks = [
    ['PostgreSQL и таблицы', true, 'checkDatabase'],
    ['Redis', true, 'checkRedis'],
    ['Кеш', true, 'checkCache'],
    ['Очередь и воркер', true, 'checkQueue'],
    ['REST API и вход', true, 'checkApi'],
    ['Журнал событий', true, 'checkEvents'],
    ['OpenSearch (поиск)', false, 'checkSearch'],
    ['ClickHouse (аналитика)', false, 'checkClickHouse'],
    ['Grafana (панели)', false, 'checkGrafana'],
    ['AI-сервис', true, 'checkAi'],
];

$colors = ['ok' => ["\033[32m", '✔'], 'fail' => ["\033[31m", '✘'], 'warn' => ["\033[33m", '!'], 'skip' => ["\033[90m", '—']];
$counts = ['ok' => 0, 'fail' => 0, 'warn' => 0, 'skip' => 0];
echo "Проверка системы ($base)\n\n";
foreach ($checks as [$title, $required, $function]) {
    try {
        [$state, $message, $hint] = $function();
    } catch (Throwable $e) {
        [$state, $message, $hint] = fail('проверка упала с ошибкой: ' . $e->getMessage(), 'смотрите журнал сервера и сообщение выше');
    }
    if ($strict && !$required && $state === 'skip') {
        [$state, $message, $hint] = fail('в режиме --strict компонент обязателен, а он ' . $message, 'запустите все программы: docker compose --profile full up -d');
    }
    $counts[$state]++;
    [$color, $mark] = $colors[$state];
    echo $color . $mark . "\033[0m  " . $title . str_repeat(' ', max(0, 24 - (int) preg_match_all('/./u', $title))) . ' ' . $message . "\n";   // ширина считается в символах: русские буквы занимают по два байта
    if ($hint !== '' && $state !== 'ok') {
        printf("   \033[90m→ %s\033[0m\n", $hint);
    }
}
echo "\nИтого: {$counts['ok']} в порядке, {$counts['fail']} сломано, {$counts['warn']} с замечанием, {$counts['skip']} пропущено\n";
exit($counts['fail'] === 0 ? 0 : 1);
