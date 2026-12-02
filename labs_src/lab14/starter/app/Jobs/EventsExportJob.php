<?php
// app/Jobs/EventsExportJob.php — фоновая задача «перенести новые события из PostgreSQL в ClickHouse».
//
// Журнал событий живёт в PostgreSQL (таблица events). Для анализа его копия лежит в ClickHouse. Копию наполняет эта задача:
// воркер берёт события, которых в ClickHouse ещё нет, и вставляет их пачками. Обработчики запросов эту работу не делают:
// они только записывают событие в PostgreSQL и (не чаще одной задачи за раз) просят воркера «вывези новые события».
//
// Главная идея, которая делает перенос надёжным: ОТМЕТКА ПРОГРЕССА хранится в самом ClickHouse — это наибольший номер события,
// который там уже есть (SELECT max(id) FROM events). Задача каждый раз спрашивает: «что у тебя последнее?» и переносит всё,
// что новее. Поэтому:
//   • повторный запуск безопасен: если всё уже перенесено, переносить нечего (идемпотентность);
//   • если задача упала посреди работы, следующая продолжит с того же места, ничего не потеряв и не продублировав
//     (одна пачка вставляется целиком или не вставляется вовсе);
//   • если ClickHouse был недоступен день, а потом включился, всё пропущенное переедет само.
// От одновременной работы двух воркеров защищает блокировка в Redis.

declare(strict_types=1);

namespace App\Jobs;

use App\Core\ClickHouse;
use App\Core\Database;
use App\Core\Queue;
use PDO;

final class EventsExportJob
{
    // Переносит одну пачку событий и возвращает, сколько событий перенесено (0 — переносить нечего).
    public static function exportBatch(): int
    {
        // TODO 3.1  Перенос одной пачки событий. Метод вызывается в цикле, пока возвращает больше нуля. Нужно:
        //             1) узнать отметку прогресса: $from = (int) (ClickHouse::query('SELECT max(id) AS last_id FROM events')[0]['last_id'] ?? 0);
        //                (наибольший номер события, который уже есть в ClickHouse; в пустой таблице будет 0);
        //             2) взять из PostgreSQL следующую пачку событий: все, у которых id больше $from, по возрастанию id, не больше
        //                config('clickhouse')['export_batch'] штук (LIMIT). Запрос с подготовленными параметрами (как в репозиториях):
        //                  SELECT e.id,
        //                         to_char(e.occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.MS') AS occurred_at,
        //                         e.type, e.category,
        //                         COALESCE(e.user_id, 0) AS user_id, COALESCE(u.name, '') AS user_name, COALESCE(u.role, '') AS user_role,
        //                         COALESCE(e.entity_type, '') AS entity_type, COALESCE(e.entity_id, 0) AS entity_id,
        //                         e.description, e.details::text AS details, COALESCE(e.ip, '') AS ip, COALESCE(e.request_id, '') AS request_id
        //                  FROM events e LEFT JOIN users u ON u.id = e.user_id
        //                  WHERE e.id > :from ORDER BY e.id LIMIT :batch
        //                (имена столбцов в результате совпадают со столбцами таблицы ClickHouse: пустых значений вместо NULL там не бывает,
        //                поэтому везде COALESCE; время приведено к UTC и к виду «2026-11-13 10:00:00.123»);
        //             3) вставить строки одним вызовом ClickHouse::insert('events', $rows) и вернуть его результат (число строк).
        //           Подсказка:
        //              $stmt = Database::connection()->prepare('SELECT ... WHERE e.id > :from ORDER BY e.id LIMIT :batch');
        //              $stmt->bindValue('from', $from, PDO::PARAM_INT);       // LIMIT должен получить число, а не строку
        //              $stmt->bindValue('batch', (int) config('clickhouse')['export_batch'], PDO::PARAM_INT);
        //              $stmt->execute();
        //              return ClickHouse::insert('events', $stmt->fetchAll());
        //           ✔ Проверка: php bin/seed-events.php --count=2000 --clear, затем php bin/export-events.php --all:
        //             «перенесено событий: 2000», а в ClickHouse столько же строк (php bin/export-events.php --status).
        return 0;
    }

    // Переносит ВСЕ накопившиеся события пачками и возвращает общее число перенесённых (ГОТОВО).
    // Вызывается и воркером (handle), и скриптом bin/export-events.php.
    public static function exportAll(): int
    {
        $total = 0;
        while (($n = self::exportBatch()) > 0) {
            $total += $n;
        }
        return $total;
    }

    // Задача для воркера (ГОТОВО). $payload пуст: что переносить, определяется отметкой в ClickHouse.
    public function handle(array $payload, string $jobId, int $attempt): void
    {
        $redis = Queue::redis();
        $redis->del('export:scheduled');          // «ожидающая задача» началась: события, появившиеся с этой секунды, поставят следующую

        // Блокировка: два воркера не должны переносить события одновременно (иначе одни и те же события попадут в ClickHouse дважды)
        if (!$redis->set('export:lock', $jobId, ['nx', 'ex' => 300])) {
            throw new \RuntimeException('Выгрузка событий уже выполняется другим воркером, повторим позже');   // воркер повторит задачу с паузой
        }
        try {
            self::exportAll();
        } catch (\RuntimeException $e) {
            if ($e->getCode() === 503) {          // ClickHouse недоступен: это не ошибка задачи, а повод подождать
                error_log('Выгрузка событий отложена: ' . $e->getMessage());
                return;                           // ничего не потеряно: отметка в ClickHouse, следующая задача (или export-events.php) дозагрузит всё
            }
            throw $e;
        } finally {
            $redis->del('export:lock');
        }
    }
}
