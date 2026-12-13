<?php

declare(strict_types=1);

namespace App\Shared\Application;

/**
 * Mapa "tipo de job" -> handler.
 *
 * Adicionar um novo job não exige mexer no worker: basta registrar o handler
 * (ver DefaultJobHandlers) e despachar com JobDispatcher.
 */
final class JobRegistry
{
    /** @var array<string, callable(array): void> */
    private array $handlers = [];

    /** @param callable(array<string, mixed>): void $handler */
    public function register(string $type, callable $handler): self
    {
        $this->handlers[$type] = $handler;

        return $this;
    }

    public function has(string $type): bool
    {
        return isset($this->handlers[$type]);
    }

    /** @return list<string> */
    public function types(): array
    {
        return array_keys($this->handlers);
    }

    /** @param array<string, mixed> $payload */
    public function handle(string $type, array $payload): void
    {
        if (!isset($this->handlers[$type])) {
            throw new PermanentJobFailure(sprintf('Tipo de job não suportado: %s.', $type));
        }

        ($this->handlers[$type])($payload);
    }
}
