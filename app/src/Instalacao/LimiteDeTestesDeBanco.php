<?php

declare(strict_types=1);

namespace Pbl\Instalacao;

use Pbl\Arquivos\GravacaoAtomica;
use Pbl\Caminhos;

/**
 * Limite de testes de conexão com banco no assistente web (ADR 0028, D13): ainda não há banco para guardar as tentativas, então elas
 * ficam num arquivo em `dados/cache/`. O assistente já exige prova de posse do servidor; este limite só impede usar o teste de
 * conexão como sonda em rajada.
 */
final class LimiteDeTestesDeBanco
{
    public const MAXIMO = 8;
    public const JANELA = 600;

    /** @param (\Closure(): int)|null $relogio */
    public function __construct(private readonly Caminhos $caminhos, private readonly ?\Closure $relogio = null)
    {
    }

    /** Registra uma tentativa; false = passou do limite (a tentativa não é contada). */
    public function registrar(): bool
    {
        $agora = $this->relogio === null ? time() : ($this->relogio)();
        $arquivo = $this->caminhos->cache() . '/banco-testes.json';
        $lidas = is_file($arquivo) ? json_decode((string) file_get_contents($arquivo), true) : [];
        $recentes = array_values(array_filter(is_array($lidas) ? $lidas : [], static fn ($t): bool => is_int($t) && $t > $agora - self::JANELA));
        if (count($recentes) >= self::MAXIMO) {
            return false;
        }
        $recentes[] = $agora;
        GravacaoAtomica::gravar($arquivo, json_encode($recentes, JSON_THROW_ON_ERROR));

        return true;
    }
}
