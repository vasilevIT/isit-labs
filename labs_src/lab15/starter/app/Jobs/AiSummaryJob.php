<?php
// app/Jobs/AiSummaryJob.php — фоновая задача «составить резюме проекта с помощью AI».
//
// Почему в фоне: запрос к модели занимает секунды, а резюме проекта ещё и собирает данные всех его задач. Пользователь не должен ждать:
// обработчик запроса (AiApiController::createProjectSummary) создаёт запись в ai_jobs и отвечает кодом 202, а воркер выполняет эту задачу.
// Данные задачи (payload): job_id — номер записи в таблице ai_jobs.

declare(strict_types=1);

namespace App\Jobs;

use App\Ai\AiException;
use App\Ai\AiFeatures;
use App\Ai\AiService;
use App\Models\AiJobRepository;
use App\Models\ProjectRepository;
use App\Models\TaskRepository;

final class AiSummaryJob
{
    public function handle(array $payload, string $jobId, int $attempt): void
    {
        $id = (int) $payload['job_id'];
        $jobs = new AiJobRepository();
        $job = $jobs->find($id);
        if ($job === null) {
            return;                                                      // запись удалили (например, вместе с участником): делать нечего
        }

        // TODO 4.1  Обработка фоновой AI-задачи. Воркер получает номер записи в таблице ai_jobs ($job уже загружена выше) и должен выполнить работу:
        //             1) $jobs->markProcessing($id): статус processing (клиент видит, что работа началась);
        //             2) найдите проект: (new ProjectRepository())->find((int) $job['entity_id']); если проекта нет, бросьте \RuntimeException('Проект не найден');
        //             3) задачи проекта: (new TaskRepository())->list('', (int) $project['id'], '', 'id', 100, 0)['rows'];
        //             4) спросите модель: $answer = AiService::ask('project_summary', AiFeatures::projectSummaryPrompt($project, $tasks), [
        //                    'user_id' => $job['user_id'], 'entity_type' => 'project', 'entity_id' => (int) $project['id']]);
        //                (user_id нужен, потому что в воркере нет «вошедшего участника»: журнал и лимит должны знать, кто спрашивал);
        //             5) $jobs->markDone($id, $answer['text']): статус done, ответ сохранён;
        //             6) весь код (шаги 2–5) оберните в try/catch: при AiException вызовите $jobs->markFailed($id, 'AI-сервис: ' . $e->getMessage())
        //                и НЕ пробрасывайте ошибку (AiService уже сделал повторы: ещё одни повторы в очереди ни к чему);
        //                при любой другой ошибке (Throwable) вызовите markFailed и пробросьте исключение дальше: throw $e.
        //           Подсказка:
        //              $jobs->markProcessing($id);
        //              try {
        //                  $project = (new ProjectRepository())->find((int) $job['entity_id']);
        //                  if ($project === null) {
        //                      throw new \RuntimeException('Проект не найден');
        //                  }
        //                  $tasks = (new TaskRepository())->list('', (int) $project['id'], '', 'id', 100, 0)['rows'];
        //                  $answer = AiService::ask('project_summary', AiFeatures::projectSummaryPrompt($project, $tasks), [
        //                      'user_id' => $job['user_id'], 'entity_type' => 'project', 'entity_id' => (int) $project['id'],
        //                  ]);
        //                  $jobs->markDone($id, $answer['text']);
        //              } catch (AiException $e) {
        //                  $jobs->markFailed($id, 'AI-сервис: ' . $e->getMessage());
        //              } catch (\Throwable $e) {
        //                  $jobs->markFailed($id, $e->getMessage());
        //                  throw $e;
        //              }
        //           ✔ Проверка: POST /api/projects/1/ai/summary → 202; php bin/worker.php --until-empty; GET /api/ai/jobs/<номер>: status = done, в result резюме.
    }
}
