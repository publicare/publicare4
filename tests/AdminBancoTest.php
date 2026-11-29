<?php

declare(strict_types=1);

namespace Pbl\Testes;

use PHPUnit\Framework\TestCase;

/** Tela "Banco de dados" do painel (ADR 0028, e2). */
final class AdminBancoTest extends TestCase
{
    use AdminAuxiliar;

    public function testSemLoginMandaParaEntrar(): void
    {
        self::assertSame(303, $this->req('GET', '/_pbl/banco')->getStatusCode());
        self::assertSame(303, $this->req('POST', '/_pbl/banco/verificar', null, [], self::ORIGEM)->getStatusCode());
    }

    public function testAdministradorVeOBancoSemSenhaEComEsquemaEmDia(): void
    {
        $r = $this->req('GET', '/_pbl/banco', $this->token('admin'));
        $h = $this->html($r);
        self::assertSame(200, $r->getStatusCode());
        self::assertStringContainsString('Banco de dados', $h);
        self::assertStringContainsString('Banco em dia', $h);
        self::assertMatchesRegularExpression('#versão \d+ de \d+#', $h);
        self::assertStringContainsString('href="/_pbl/banco"', $h, 'item no menu Sistema');
        self::assertStringNotContainsString('banco.json', $h);
    }

    public function testQuemNaoEAdministradorRecebe403(): void
    {
        foreach (['editor', 'leitor'] as $login) {
            self::assertSame(403, $this->req('GET', '/_pbl/banco', $this->token($login))->getStatusCode(), $login);
        }
        $r = $this->post($this->token('editor'), '/_pbl/banco/verificar', []);
        self::assertSame(403, $r->getStatusCode());
        self::assertNotSame([], $this->auditoria('banco.negado'));
    }

    public function testVerificarAgoraRodaOPreVooCompletoEAudita(): void
    {
        $token = $this->token('admin');
        $r = $this->post($token, '/_pbl/banco/verificar', []);
        $h = $this->html($r);
        self::assertSame(200, $r->getStatusCode());
        self::assertStringContainsString('Conexão', $h);
        self::assertCount(1, $this->auditoria('banco.verificar'));
        foreach ($this->s->conexao()->createSchemaManager()->listTableNames() as $t) {
            self::assertStringNotContainsString('pbl_prevoo_', $t);
        }
    }

    public function testCsrfEOrigemSaoConferidosNoPost(): void
    {
        $token = $this->token('admin');
        $outro = $this->token('editor');
        self::assertSame(403, $this->req('POST', '/_pbl/banco/verificar', $token, [], self::ORIGEM)->getStatusCode(), 'sem token');
        self::assertSame(403, $this->req('POST', '/_pbl/banco/verificar', $token, ['_csrf' => 'x'], self::ORIGEM)->getStatusCode(), 'token errado');
        self::assertSame(403, $this->req('POST', '/_pbl/banco/verificar', $token, ['_csrf' => $this->csrf($outro)], self::ORIGEM)->getStatusCode(), 'token de outra sessão');
        self::assertSame(403, $this->req('POST', '/_pbl/banco/verificar', $token, ['_csrf' => $this->csrf($token)], ['HTTP_ORIGIN' => 'https://evil.example'])->getStatusCode(), 'origem de fora');
        self::assertSame([], $this->auditoria('banco.verificar'));
    }
}
