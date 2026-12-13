<?php
/**
 * Operação da fila de jobs.
 *
 *   php cli/jobs.php stats                     # contagem por fila/status
 *   php cli/jobs.php failed [--limit=20]       # últimos jobs que falharam
 *   php cli/jobs.php retry [--id=123]          # devolve job(s) FAILED para a fila
 *   php cli/jobs.php recover [--after=600]     # recupera jobs travados em PROCESSING
 *   php cli/jobs.php purge [--days=30] [--include-failed]
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/config/env.php';

loadEnv(dirname(__DIR__) . '/.env');
date_default_timezone_set('UTC');

use App\Shared\Infrastructure\Queue\PdoJobQueue;
use Config\Database;

$command = $argv[1] ?? 'help';
$options = getopt('', ['id::', 'limit::', 'after::', 'days::', 'include-failed']);
$queue = new PdoJobQueue((new Database())->connect());

switch ($command) {
    case 'stats':
        $rows = $queue->stats();
        if ($rows === []) {
            echo "Fila vazia.\n";
            break;
        }
        printf("%-12s %-12s %8s\n", 'FILA', 'STATUS', 'TOTAL');
        foreach ($rows as $row) {
            printf("%-12s %-12s %8d\n", $row['queue_name'], $row['status'], $row['total']);
        }
        break;

    case 'failed':
        $jobs = $queue->failedJobs((int) ($options['limit'] ?? 20));
        if ($jobs === []) {
            echo "Nenhum job com falha.\n";
            break;
        }
        foreach ($jobs as $job) {
            printf(
                "#%d %s (%s) tentativas %d/%d falhou em %s\n    %s\n",
                $job['id'],
                $job['job_type'],
                $job['queue_name'],
                $job['attempts'],
                $job['max_attempts'],
                $job['failed_at'] ?? '-',
                $job['last_error'] ?? ''
            );
        }
        break;

    case 'retry':
        $id = isset($options['id']) ? (int) $options['id'] : null;
        printf("%d job(s) devolvido(s) para a fila.\n", $queue->retryFailed($id));
        break;

    case 'recover':
        printf("%d job(s) recuperado(s).\n", $queue->recoverStale((int) ($options['after'] ?? 600)));
        break;

    case 'purge':
        $days = (int) ($options['days'] ?? 30);
        printf(
            "%d job(s) removido(s) (mais antigos que %d dias).\n",
            $queue->purge($days, isset($options['include-failed'])),
            $days
        );
        break;

    default:
        fwrite(STDERR, "Uso: php cli/jobs.php {stats|failed|retry|recover|purge} [opções]\n");
        exit($command === 'help' ? 0 : 1);
}
