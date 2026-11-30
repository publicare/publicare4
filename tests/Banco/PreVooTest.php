<?php

declare(strict_types=1);

namespace Pbl\Testes\Banco;

use Pbl\Banco\CarregadorDeConfigBanco;
use Pbl\Banco\ConfigBanco;
use Pbl\Banco\Conexao;
use Pbl\Banco\PreVoo;
use Pbl\Caminhos;
use Pbl\Testes\Ajuda;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Pré-voo do banco (ADR 0028, e1): roda no banco configurado (`PBL_BANCO_*`) ou, sem variáveis, num SQLite temporário. */
#[Group('contrato-dialeto')]
final class PreVooTest extends TestCase
{
    private string $pasta;
    private ConfigBanco $config;

    protected function setUp(): void
    {
        $this->pasta = Ajuda::pastaTemporaria();
        $caminhos = new Caminhos($this->pasta);
        $caminhos->garantirDados();
        $this->config = (new CarregadorDeConfigBanco($caminhos))->carregar();
        if (!extension_loaded('pdo_' . $this->config->driver)) {
            self::markTestSkipped('Extensão do banco não carregada.');
        }
    }

    protected function tearDown(): void
    {
        Ajuda::apagar($this->pasta);
    }

    public function testBancoConfiguradoPassaEmTodosOsItensObrigatorios(): void
    {
        $itens = PreVoo::verificar($this->config);
        self::assertTrue(PreVoo::tudoCerto($itens), (string) PreVoo::primeiroProblema($itens));
        self::assertNull(PreVoo::primeiroProblema($itens));
        $nomes = array_column($itens, 'item');
        self::assertContains('Conexão', $nomes);
        if (!$this->config->ehSqlite()) {
            foreach (['Versão do servidor', 'Codificação', 'Privilégios'] as $esperado) {
                self::assertContains($esperado, $nomes);
            }
            if ($this->config->driver === 'pgsql') {
                self::assertContains('Ordenação', $nomes);
                $ordenacao = array_values(array_filter($itens, static fn (array $i): bool => $i['item'] === 'Ordenação'))[0];
                self::assertFalse($ordenacao['obrigatorio'], 'a ordenação só avisa: nunca impede a instalação');
            }
        }
    }

    public function testNaoDeixaTabelaDeTesteParaTras(): void
    {
        $itens = PreVoo::verificar($this->config);
        self::assertNotSame([], $itens);
        $c = Conexao::abrir($this->config);
        foreach ($c->createSchemaManager()->listTableNames() as $tabela) {
            self::assertStringNotContainsString('pbl_prevoo_', $tabela);
        }
    }

    public function testSemEscritaNaoCriaTabelaNemPedePrivilegio(): void
    {
        $nomes = array_column(PreVoo::verificar($this->config, false), 'item');
        self::assertNotContains('Privilégios', $nomes);
    }

    public function testNomeDoBancoReconheceOBancoEmUso(): void
    {
        $esperado = ['sqlite' => 'SQLite', 'pgsql' => 'PostgreSQL'][$this->config->driver] ?? null;
        $nome = PreVoo::nomeDoBanco(Conexao::abrir($this->config));
        $esperado === null ? self::assertContains($nome, ['MySQL', 'MariaDB']) : self::assertSame($esperado, $nome);
    }

    public function testServidorInalcancavelFalhaSemVazarSenha(): void
    {
        if (!extension_loaded('pdo_mysql')) {
            self::markTestSkipped('pdo_mysql não carregada.');
        }
        $itens = PreVoo::verificar(new ConfigBanco('mysql', 'x', '127.0.0.1', 1, 'u', 'segredo-forte-123'));
        self::assertFalse(PreVoo::tudoCerto($itens));
        $problema = (string) PreVoo::primeiroProblema($itens);
        self::assertStringContainsString('Conexão', $problema);
        self::assertStringNotContainsString('segredo-forte-123', $problema);
    }

    public function testVersoesMinimasEstaoDeclaradas(): void
    {
        self::assertSame(['mysql', 'mariadb', 'pgsql'], array_keys(PreVoo::MINIMAS));
        self::assertSame(1, version_compare('12.3.3', PreVoo::MINIMAS['mariadb']), 'o MariaDB do servidor oficial (12.3) passa do mínimo');
        self::assertSame(-1, version_compare('5.7.44', PreVoo::MINIMAS['mysql']), 'MySQL 5.7 é antigo demais');
    }
}
