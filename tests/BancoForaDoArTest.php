<?php

declare(strict_types=1);

namespace Pbl\Testes;

use Pbl\Aplicacao;
use Pbl\Banco\ConfigBanco;
use Pbl\Banco\GravadorDeConfigBanco;
use Pbl\Caminhos;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/** Banco de servidor fora do ar: o site responde 503 com Retry-After, sem erro 500 nem detalhe do driver (ADR 0028, e2). */
final class BancoForaDoArTest extends TestCase
{
    private string $raiz;
    private Caminhos $caminhos;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_mysql')) {
            self::markTestSkipped('pdo_mysql não carregada.');
        }
        $this->raiz = Ajuda::pastaTemporaria();
        $this->caminhos = new Caminhos($this->raiz);
        $this->caminhos->garantirDados();
        // instalação existente (com a trava) apontando para um servidor que não responde
        touch($this->caminhos->config() . '/instalado.lock');
        GravadorDeConfigBanco::gravar($this->caminhos, new ConfigBanco('mysql', 'pbl', '127.0.0.1', 1, 'u', 'segredo-forte-123'));
    }

    protected function tearDown(): void
    {
        Ajuda::apagar($this->raiz);
    }

    /** @return list<string> */
    public static function caminhos(): array
    {
        return ['/', '/sobre', '/_pbl/entrar'];
    }

    public function testPaginasEPainelRespondem503ComRetryAfter(): void
    {
        foreach (self::caminhos() as $c) {
            $r = (new Aplicacao($this->caminhos))->tratar(Request::create('https://www.exemplo.org' . $c));
            self::assertSame(503, $r->getStatusCode(), $c);
            self::assertSame('30', $r->headers->get('Retry-After'), $c);
            self::assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'), $c);
            self::assertStringContainsString('banco de dados', (string) $r->getContent(), $c);
            self::assertStringNotContainsString('segredo-forte-123', (string) $r->getContent(), $c);
            self::assertStringNotContainsString('SQLSTATE', (string) $r->getContent(), $c);
            self::assertTrue($r->headers->has('X-Content-Type-Options'), 'os cabeçalhos de segurança continuam: ' . $c);
        }
    }

    public function testSemATravaDeInstalacaoContinuaDizendoQueNaoEstaInstalado(): void
    {
        unlink($this->caminhos->config() . '/instalado.lock');
        $r = (new Aplicacao($this->caminhos))->tratar(Request::create('https://www.exemplo.org/'));
        self::assertNotSame('30', $r->headers->get('Retry-After'));
        self::assertStringNotContainsString('segredo-forte-123', (string) $r->getContent());
    }
}
