<?php

declare(strict_types=1);

namespace Pbl\Testes;

use Pbl\Caminhos;
use Pbl\Instalacao\LimiteDeTestesDeBanco;
use PHPUnit\Framework\TestCase;

/** Limite de testes de conexão no assistente web (ADR 0028, D13). */
final class LimiteDeTestesDeBancoTest extends TestCase
{
    private string $raiz;
    private Caminhos $caminhos;

    protected function setUp(): void
    {
        $this->raiz = Ajuda::pastaTemporaria();
        $this->caminhos = new Caminhos($this->raiz);
        $this->caminhos->garantirDados();
    }

    protected function tearDown(): void
    {
        Ajuda::apagar($this->raiz);
    }

    public function testPermiteOMaximoNaJanelaERecusaOResto(): void
    {
        $t = 1_800_000_000;
        $limite = new LimiteDeTestesDeBanco($this->caminhos, static function () use (&$t): int {
            return $t;
        });
        for ($i = 0; $i < LimiteDeTestesDeBanco::MAXIMO; ++$i) {
            self::assertTrue($limite->registrar(), "tentativa {$i}");
        }
        self::assertFalse($limite->registrar(), 'passou do limite');
        self::assertFalse($limite->registrar(), 'e continua recusando sem contar');
    }

    public function testLiberaDepoisDaJanela(): void
    {
        $t = 1_800_000_000;
        $limite = new LimiteDeTestesDeBanco($this->caminhos, static function () use (&$t): int {
            return $t;
        });
        for ($i = 0; $i < LimiteDeTestesDeBanco::MAXIMO; ++$i) {
            $limite->registrar();
        }
        self::assertFalse($limite->registrar());
        $t += LimiteDeTestesDeBanco::JANELA + 1;
        self::assertTrue($limite->registrar(), 'as tentativas antigas saíram da janela');
    }

    public function testArquivoCorrompidoNaoTravaOAssistente(): void
    {
        file_put_contents($this->caminhos->cache() . '/banco-testes.json', '{lixo');
        self::assertTrue((new LimiteDeTestesDeBanco($this->caminhos))->registrar());
    }
}
