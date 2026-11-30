<?php

declare(strict_types=1);

namespace Pbl\Testes;

use Pbl\Atualizacao\Assinatura;
use Pbl\Galeria\Catalogo;
use Pbl\Galeria\MontadorDaGaleria;
use PHPUnit\Framework\TestCase;

/** Montagem dos pacotes e do catálogo da galeria, do lado de quem publica (ADR 0048). */
final class MontadorDaGaleriaTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pbl-mont-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/origem/azul', 0775, true);
    }

    protected function tearDown(): void
    {
        Ajuda::apagar($this->dir);
    }

    private function pele(string $id, bool $manifesto = true, bool $padrao = true): void
    {
        $p = $this->dir . '/origem/' . $id;
        @mkdir($p . '/assets', 0775, true);
        if ($padrao) {
            file_put_contents($p . '/padrao.pbl', '<p><@eco #titulo@></p>');
        }
        file_put_contents($p . '/assets/a.css', 'a{b:c}');
        if ($manifesto) {
            file_put_contents($p . '/pele.json', json_encode(['nome' => 'Azul', 'versao' => '1.2.0', 'autor' => 'Fulano', 'licenca' => 'MIT', 'descricao' => 'Uma pele azul'], JSON_THROW_ON_ERROR));
        }
    }

    public function testMontaPacoteECatalogoQueAInstalacaoAceitaEAssinaturaConfere(): void
    {
        $this->pele('azul');
        $r = (new MontadorDaGaleria())->montar($this->dir . '/origem', $this->dir . '/saida');
        self::assertSame([], $r['erros']);
        self::assertSame($this->dir . '/saida/catalogo.json', $r['catalogo']);
        self::assertFileExists($this->dir . '/saida/azul-1.2.0.zip');

        $texto = (string) file_get_contents($this->dir . '/saida/catalogo.json');
        $c = Catalogo::analisar($texto);
        $e = $c->porId('azul') ?? self::fail();
        self::assertSame('Azul', $e['nome']);
        self::assertSame('azul-1.2.0.zip', $e['pacote']);
        self::assertSame(hash_file('sha256', $this->dir . '/saida/azul-1.2.0.zip'), $e['sha256']);
        self::assertSame(filesize($this->dir . '/saida/azul-1.2.0.zip'), $e['tamanho']);

        $z = new \ZipArchive();
        self::assertTrue($z->open($this->dir . '/saida/azul-1.2.0.zip'));
        self::assertNotFalse($z->locateName('padrao.pbl'));
        self::assertNotFalse($z->locateName('assets/a.css'));
        $m = json_decode((string) $z->getFromName('pele.json'), true);
        self::assertSame('Uma pele azul', $m['descricao']);
        $z->close();

        ['publica' => $pub, 'privada' => $priv] = Assinatura::gerarPar();
        self::assertTrue(Assinatura::verificar($texto, Assinatura::assinar($texto, $priv), [$pub]));
    }

    public function testRecusaPeleSemManifestoOuSemPadrao(): void
    {
        $this->pele('azul', manifesto: false);
        $this->pele('verde', padrao: false);
        $r = (new MontadorDaGaleria())->montar($this->dir . '/origem', $this->dir . '/saida');
        self::assertNull($r['catalogo']);
        self::assertCount(2, $r['erros']);
        self::assertFileDoesNotExist($this->dir . '/saida/catalogo.json');
    }

    public function testOrigemInexistente(): void
    {
        $r = (new MontadorDaGaleria())->montar($this->dir . '/nada', $this->dir . '/saida');
        self::assertNull($r['catalogo']);
        self::assertNotSame([], $r['erros']);
    }
}
