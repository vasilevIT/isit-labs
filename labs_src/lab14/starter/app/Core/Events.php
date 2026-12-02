<?php
// app/Core/Events.php — журнал событий приложения (лабораторная работа №12; в лабораторной работе №14 добавлена выгрузка в ClickHouse).
//
// Событие — запись о том, что произошло в системе: «Игорь вошёл», «Анна удалила задачу 5», «сервер вернул ошибку».
// Журнал — таблица events в PostgreSQL. По ней видно, что происходит с приложением, и из неё считается аналитика
// (кто и как часто работает, где бывают ошибки). Событие пишется в обработчике запроса сразу, в той же базе.
//
// Главное правило: журнал не должен ломать приложение. Если записать событие не удалось (база на секунду недоступна,
// ошибка в данных), ошибка уходит в журнал ошибок PHP (error_log), а запрос пользователя продолжает работать.
// Второе правило: в событие нельзя класть секреты (пароли, токены): журнал читают многие, а хранится он долго.

declare(strict_types=1);

namespace App\Core;

use App\Jobs\Jobs;

final class Events
{
    // Какие события бывают и к какой категории относятся (ГОТОВО).
    //   auth   — вход и выход,   data — изменение данных,   system — ошибки и сбои самого приложения,   search — поисковые запросы
    public const TYPES = [
        'login'           => 'auth',     // успешный вход
        'logout'          => 'auth',     // выход
        'login_failed'    => 'auth',     // неудачная попытка входа
        'task_created'    => 'data',
        'task_updated'    => 'data',
        'task_deleted'    => 'data',
        'project_created' => 'data',
        'project_updated' => 'data',
        'project_deleted' => 'data',
        'server_error'    => 'system',   // ответ 500 или 503
        'search'          => 'search',   // поисковый запрос (лабораторная работа №13)
    ];

    // Ключи, значения которых нельзя записывать в журнал (ГОТОВО: список; удаление ключей пишете вы в TODO 1.2).
    public const SECRET_KEYS = ['password', 'password_hash', 'token', 'authorization', 'secret'];

    // Номер запроса (ГОТОВО): 16 случайных символов, одинаковые у всех событий одного запроса.
    // Он же отдаётся клиенту в заголовке X-Request-Id: по нему событие в журнале связывают с конкретным запросом.
    public static function requestId(): string
    {
        static $id = null;
        return $id ??= bin2hex(random_bytes(8));
    }

    // Записывает событие в журнал.
    //   $type        — тип из Events::TYPES ('login', 'task_created', ...)
    //   $description — короткое описание словами: «Вход в систему: Анна Петрова»
    //   $options     — необязательные данные:
    //       'user_id'     — кто выполнил действие (если не указан, берётся вошедший участник из токена запроса)
    //       'entity_type' — над чем выполнено действие ('task', 'project', 'user')
    //       'entity_id'   — номер объекта
    //       'details'     — любые дополнительные данные (массив): они сохраняются как JSON; секретные ключи удаляются
    public static function log(string $type, string $description, array $options = []): void
    {
        try {
            if (!isset(self::TYPES[$type])) {
                error_log('Журнал событий: неизвестный тип «' . $type . '»');
                return;                                                  // неизвестный тип не записываем, но и не падаем
            }
            $userId = array_key_exists('user_id', $options) ? $options['user_id'] : (current_user()['id'] ?? null);
            $details = self::clean($options['details'] ?? []);

            $stmt = Database::connection()->prepare(
                'INSERT INTO events (type, category, user_id, entity_type, entity_id, description, details, ip, request_id)
                 VALUES (:type, :category, :user_id, :entity_type, :entity_id, :description, :details, :ip, :request_id)'
            );
            $stmt->execute([
                'type'        => $type,
                'category'    => self::TYPES[$type],
                'user_id'     => $userId,
                'entity_type' => $options['entity_type'] ?? null,
                'entity_id'   => $options['entity_id'] ?? null,
                'description' => $description,
                'details'     => json_encode($details === [] ? new \stdClass() : $details, JSON_UNESCAPED_UNICODE),
                'ip'          => $_SERVER['REMOTE_ADDR'] ?? null,         // из консоли (воркер, скрипты) адреса нет: будет NULL
                'request_id'  => self::requestId(),
            ]);
        } catch (\Throwable $e) {
            error_log('Журнал событий: не удалось записать «' . $type . '»: ' . $e->getMessage());   // запрос пользователя продолжается
            return;
        }
        self::scheduleExport();                                          // событие записано: просим воркера перенести его в ClickHouse
    }

    // Просит воркера перенести новые события в ClickHouse (лабораторная работа №14).
    // Задача в очередь ставится НЕ на каждое событие: когда событий много, это тысячи одинаковых задач. Достаточно одной ожидающей:
    // когда воркер до неё дойдёт, он перенесёт сразу все накопившиеся события. Это называется «склейка» задач.
    public static function scheduleExport(): void
    {
        if (!config('clickhouse')['enabled']) {
            return;                                                      // выгрузка выключена (CLICKHOUSE_ENABLED=0)
        }
        try {
            // TODO 3.2  Постановка задачи выгрузки. Метод вызывается после записи каждого события. Нужно поставить задачу 'events_export',
            //           но не чаще, чем нужно: пока в очереди ждёт одна такая задача, новые ставить не надо (она перенесёт всё сразу).
            //             1) $redis = Queue::redis();  и команда set с флагами NX и EX:
            //                $redis->set('export:scheduled', '1', ['nx', 'ex' => 60])
            //                NX — записать, только если ключа ещё нет; EX 60 — ключ исчезнет сам через 60 секунд (страховка: если задача потерялась,
            //                через минуту можно поставить новую). Команда вернёт true только первому, кто записал ключ;
            //             2) если вернулось true — Jobs::dispatch('events_export', []);  (данные не нужны: что переносить, решает сама задача).
            //           Ключ export:scheduled воркер удаляет сам, когда берёт задачу в работу (EventsExportJob::handle).
            //           Подсказка:
            //              if (Queue::redis()->set('export:scheduled', '1', ['nx', 'ex' => 60])) {
            //                  Jobs::dispatch('events_export', []);
            //              }
            //           ✔ Проверка: войдите в систему (событие login) и посмотрите очередь: php bin/queue-stats.php — «ожидают: 1» (задача events_export);
            //             ещё несколько действий подряд — ожидающих по-прежнему 1; запустите воркер: события появились в ClickHouse.
        } catch (\Throwable $e) {
            error_log('Журнал событий: выгрузка не поставлена в очередь: ' . $e->getMessage());   // запрос пользователя продолжается
        }
    }

    // Удаляет из дополнительных данных секретные ключи (пароли, токены), в том числе во вложенных массивах.
    // Имена ключей сравниваются без учёта регистра: 'Password' и 'PASSWORD' тоже секретные.
    public static function clean(array $details): array
    {
        $clean = [];
        foreach ($details as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SECRET_KEYS, true)) {
                continue;                                                // секретный ключ: пропускаем вместе со значением
            }
            $clean[$key] = is_array($value) ? self::clean($value) : $value;   // вложенные массивы чистим так же
        }
        return $clean;
    }
}
