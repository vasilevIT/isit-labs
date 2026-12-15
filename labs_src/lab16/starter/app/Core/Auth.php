<?php
// app/Core/Auth.php — выдача и проверка токенов входа (ГОТОВО: менять не нужно).
//
// Токен — длинная случайная строка, «пропуск» в систему. Сервер выдаёт его после проверки пароля,
// клиент присылает с каждым запросом в заголовке «Authorization: Bearer <токен>».
// В таблице auth_tokens хранится не сам токен, а его хеш (SHA-256): если таблица утечёт, войти по ней нельзя.
// Рядом записаны номер участника и время, когда токен перестанет действовать.

declare(strict_types=1);

namespace App\Core;

use App\Models\UserRepository;

final class Auth
{
    // Создаёт токен для участника. Возвращает ['token' => '...', 'expires_at' => '2026-10-27T12:00:00+00:00'].
    public static function issueToken(int $userId): array
    {
        $token = bin2hex(random_bytes(32));                // 64 случайных символа
        $expires = time() + (int) config('token_ttl');

        $pdo = Database::connection();
        $pdo->exec('DELETE FROM auth_tokens WHERE expires_at < now()');   // заодно убираем просроченные токены
        $stmt = $pdo->prepare('INSERT INTO auth_tokens (token_hash, user_id, expires_at) VALUES (:hash, :user_id, to_timestamp(:expires))');
        $stmt->execute(['hash' => hash('sha256', $token), 'user_id' => $userId, 'expires' => $expires]);

        return ['token' => $token, 'expires_at' => date('c', $expires)];
    }

    // Находит участника по токену. Токен не найден или срок вышел — null.
    public static function userByToken(string $token): ?array
    {
        // TODO 3.3  Лишний запрос при проверке входа. Сейчас метод делает ДВА запроса: сначала ищет номер участника по токену,
        //           потом отдельным запросом загружает самого участника. Проверка входа выполняется при каждом запросе к API, поэтому
        //           лишний запрос тратится на каждый запрос системы. Объедините их в один с помощью JOIN:
        //              SELECT u.id, u.name, u.email, u.role, u.password_hash
        //              FROM auth_tokens t JOIN users u ON u.id = t.user_id
        //              WHERE t.token_hash = :hash AND t.expires_at > now()
        //           и верните $stmt->fetch() ?: null.
        //           ✔ Проверка: curl -si http://localhost:8000/api/auth/me -H "Authorization: Bearer ТОКЕН" | grep X-DB-Queries — было 2, станет 1.
        $stmt = Database::connection()->prepare('SELECT user_id FROM auth_tokens WHERE token_hash = :hash AND expires_at > now()');
        $stmt->execute(['hash' => hash('sha256', $token)]);
        $userId = $stmt->fetchColumn();
        return $userId === false ? null : (new UserRepository())->find((int) $userId);
    }

    // Делает токен недействительным (выход из системы).
    public static function revoke(string $token): void
    {
        $stmt = Database::connection()->prepare('DELETE FROM auth_tokens WHERE token_hash = :hash');
        $stmt->execute(['hash' => hash('sha256', $token)]);
    }
}
