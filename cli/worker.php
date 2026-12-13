<?php
/**
 * Worker da fila de jobs (e-mails transacionais).
 *
 * Uso:
 *   php cli/worker.php                      # roda continuamente (serviço "worker" do compose)
 *   php cli/worker.php --once               # processa no máximo um job e sai
 *   php cli/worker.php --queue=mail --sleep=2 --max-jobs=500 --max-runtime=3600
 *
 * --max-jobs / --max-runtime fazem o processo sair de forma limpa para ser
 * reiniciado pelo orquestrador (restart: always), evitando vazamento de
 * memória e conexões MySQL velhas em processos de longa duração.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/config/env.php';

loadEnv(dirname(__DIR__) . '/.env');
date_default_timezone_set('UTC');

use App\Shared\Application\DefaultJobHandlers;
use App\Shared\Application\JobWorker;
use App\Shared\Infrastructure\Queue\PdoJobQueue;
use App\Shared\Infrastructure\Security\EncryptedPayload;
use Config\Database;

$options = getopt('', ['once', 'queue::', 'sleep::', 'max-jobs::', 'max-runtime::', 'stale-after::']);
$once = isset($options['once']);
$queueName = (string) ($options['queue'] ?? 'mail');
$sleepSeconds = max(1, (int) ($options['sleep'] ?? 2));
$maxJobs = max(0, (int) ($options['max-jobs'] ?? 1000));
$maxRuntime = max(0, (int) ($options['max-runtime'] ?? 3600));
$staleAfter = max(60, (int) ($options['stale-after'] ?? (getenv('JOB_STALE_AFTER_SECONDS') ?: 600)));

$log = static function (string $message): void {
    fwrite(STDOUT, sprintf("[%s] [worker] %s\n", gmdate('Y-m-d\TH:i:s\Z'), $message));
};

$stop = false;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    $handler = static function () use (&$stop, $log): void {
        $stop = true;
        $log('sinal de parada recebido; finalizando após o job atual');
    };
    pcntl_signal(SIGTERM, $handler);
    pcntl_signal(SIGINT, $handler);
}

$queue = new PdoJobQueue((new Database())->connect());
$worker = new JobWorker($queue, EncryptedPayload::fromEnvironment(), DefaultJobHandlers::build(), $log);

$startedAt = time();
$processed = 0;
$lastRecovery = 0;
$log(sprintf('iniciado (fila=%s, max-jobs=%d, max-runtime=%ds)', $queueName, $maxJobs, $maxRuntime));

do {
    // Recupera jobs de workers que morreram no meio do processamento.
    if (time() - $lastRecovery >= 60) {
        $recovered = $queue->recoverStale($staleAfter);
        if ($recovered > 0) {
            $log(sprintf('%d job(s) travado(s) recuperado(s)', $recovered));
        }
        $lastRecovery = time();
    }

    $didWork = $worker->runOnce($queueName);
    if ($didWork) {
        $processed++;
    }

    if ($once
        || $stop
        || ($maxJobs > 0 && $processed >= $maxJobs)
        || ($maxRuntime > 0 && time() - $startedAt >= $maxRuntime)
    ) {
        break;
    }

    if (!$didWork) {
        sleep($sleepSeconds);
    }
} while (true);

$log(sprintf('encerrado após %d job(s)', $processed));
