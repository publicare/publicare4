<?php

declare(strict_types=1);

namespace Pbl\Testes\Banco;

use Pbl\Banco\CarregadorDeConfigBanco;
use Pbl\Banco\Conexao;
use Pbl\Caminhos;
use Pbl\Console\InstalarComando;
use Pbl\Instalacao\Instalador;
use Pbl\Testes\Ajuda;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** `bin/pbl instalar --banco=…` (ADR 0028, d3): escolhe o banco na linha de comando, com pré-voo e `banco.json` 0600. */
#[Group('contrato-dialeto')]
final class InstalarComBancoTest extends TestCase
{
    private string $raiz;
    private Caminhos $caminhos;

    protected function setUp(): void
    {
        $this->raiz = Ajuda::raizDeProjeto();
        $this->caminhos = new Caminhos($this->raiz);
        $this->caminhos->garantirDados();
    }

    protected function tearDown(): void
    {
        putenv('PBL_TESTE_SENHA_BANCO');
        Ajuda::apagar($this->raiz);
    }

    public function testBancoDeServidorInalcancavelFalhaSemGravarNemVazarSenha(): void
    {
        if (!extension_loaded('pdo_mysql')) {
            self::markTestSkipped('pdo_mysql não carregada.');
        }
        putenv('PBL_TESTE_SENHA_BANCO=segredo-forte-123');
        $t = new CommandTester(new InstalarComando($this->caminhos));
        $codigo = $t->execute([
            '--banco' => 'mysql', '--banco-host' => '127.0.0.1', '--banco-porta' => '1', '--banco-nome' => 'x', '--banco-usuario' => 'u',
            '--banco-senha-env' => 'PBL_TESTE_SENHA_BANCO', '--nome' => 'Site', '--host' => 'cli.local',
        ]);

        self::assertSame(1, $codigo);
        self::assertStringContainsString('banco de dados', $t->getDisplay());
        self::assertStringNotContainsString('segredo-forte-123', $t->getDisplay());
        self::assertFileDoesNotExist($this->caminhos->config() . '/banco.json');
        self::assertFalse((new Instalador($this->caminhos))->instalado());
    }

    public function testEnderecoDeMetadadosEhRecusadoNoTerminal(): void
    {
        $t = new CommandTester(new InstalarComando($this->caminhos));
        putenv('PBL_TESTE_SENHA_BANCO=abc');
        self::assertSame(1, $t->execute(['--banco' => 'mysql', '--banco-host' => '169.254.169.254', '--banco-nome' => 'x', '--banco-usuario' => 'u', '--banco-senha-env' => 'PBL_TESTE_SENHA_BANCO']));
        self::assertStringContainsString('metadados', $t->getDisplay());
        self::assertFileDoesNotExist($this->caminhos->config() . '/banco.json');
    }

    public function testRedePrivadaPedeAConfirmacaoNoTerminal(): void
    {
        $t = new CommandTester(new InstalarComando($this->caminhos));
        putenv('PBL_TESTE_SENHA_BANCO=abc');
        $opcoes = ['--banco' => 'mysql', '--banco-host' => '10.255.255.1', '--banco-porta' => '1', '--banco-nome' => 'x', '--banco-usuario' => 'u', '--banco-senha-env' => 'PBL_TESTE_SENHA_BANCO'];
        self::assertSame(1, $t->execute($opcoes));
        self::assertStringContainsString('rede privada', $t->getDisplay());
        self::assertSame(1, $t->execute($opcoes + ['--banco-aceitar-rede-privada' => true]));
        self::assertStringNotContainsString('Se é isso mesmo, confirme', $t->getDisplay(), 'com a confirmação o erro passa a ser o da conexão');
    }

    public function testBancoDesconhecidoEhRecusado(): void
    {
        $t = new CommandTester(new InstalarComando($this->caminhos));
        self::assertSame(1, $t->execute(['--banco' => 'oracle']));
        self::assertStringContainsString('sqlite, mysql ou pgsql', $t->getDisplay());
    }

    public function testInstalaNoBancoDeServidorEGravaABancoJsonComPermissaoRestrita(): void
    {
        $config = (new CarregadorDeConfigBanco($this->caminhos))->carregar();
        if ($config->ehSqlite()) {
            self::markTestSkipped('Só com PBL_BANCO_* apontando para um banco de servidor.');
        }
        $banco = Conexao::abrir($config);
        Ajuda::apagarTabelas($banco);
        putenv('PBL_TESTE_SENHA_BANCO=' . $config->segredo());
        try {
            $t = new CommandTester(new InstalarComando($this->caminhos));
            $codigo = $t->execute([
                '--banco' => $config->driver, '--banco-host' => $config->host, '--banco-porta' => (string) $config->porta, '--banco-nome' => $config->nome,
                '--banco-usuario' => $config->usuario, '--banco-senha-env' => 'PBL_TESTE_SENHA_BANCO', '--nome' => 'Site', '--host' => 'cli.local', '--banco-aceitar-rede-privada' => true,
            ]);

            self::assertSame(0, $codigo, $t->getDisplay());
            self::assertTrue((new Instalador($this->caminhos))->instalado());
            $arquivo = $this->caminhos->config() . '/banco.json';
            self::assertFileExists($arquivo);
            self::assertSame('0600', substr(sprintf('%o', fileperms($arquivo)), -4));
            self::assertGreaterThan(0, (int) $banco->fetchOne('SELECT COUNT(*) FROM objeto'));
        } finally {
            Ajuda::apagarTabelas($banco);
        }
    }
}
