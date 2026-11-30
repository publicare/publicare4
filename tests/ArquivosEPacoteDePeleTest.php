<?php

declare(strict_types=1);

namespace Pbl\Testes;

use Pbl\Caminhos;
use Pbl\Instalacao\Instalador;
use Pbl\Publicacao\ArquivosDePele;
use Pbl\Publicacao\GerenciadorDePeles;
use Pbl\Publicacao\PacoteDePele;
use Pbl\Servicos;
use PHPUnit\Framework\TestCase;

/** Arquivos da pele (CSS, JS, imagens), cópia, exportação e importação de pacote (ADR 0046). */
final class ArquivosEPacoteDePeleTest extends TestCase
{
    private string $raiz;
    private Caminhos $caminhos;
    private ArquivosDePele $arquivos;
    private PacoteDePele $pacote;
    private GerenciadorDePeles $peles;

    protected function setUp(): void
    {
        $this->raiz = Ajuda::raizDeProjeto();
        $this->caminhos = new Caminhos($this->raiz);
        (new Instalador($this->caminhos))->instalar('Meu Site', 'www.exemplo.org');
        $s = Servicos::doBancoInstalado($this->caminhos);
        $this->peles = new GerenciadorDePeles($this->caminhos, $s->conexao());
        $this->arquivos = new ArquivosDePele($this->caminhos);
        $this->pacote = new PacoteDePele($this->caminhos, $this->peles, $this->arquivos);
    }

    protected function tearDown(): void
    {
        Ajuda::apagar($this->raiz);
    }

    public function testNomesDeArquivo(): void
    {
        foreach (['estilo.css', 'img/logo.png', 'fontes/a.woff2', 'a/b/c/d.js'] as $ok) {
            self::assertTrue(ArquivosDePele::nomeValido($ok), $ok);
        }
        foreach (['../x.css', '.htaccess', 'a.php', 'a.phar', 'estilo', '/etc/x.css', 'a//b.css', 'a/b/c/d/e.css', 'a b.css', '.env.css'] as $ruim) {
            self::assertFalse(ArquivosDePele::nomeValido($ruim), $ruim);
        }
    }

    public function testGravarLerEVoltarAoAnterior(): void
    {
        self::assertNull($this->arquivos->gravar('basica', 'meu.css', "body { color: red; }\n"));
        self::assertSame("body { color: red; }\n", $this->arquivos->ler('basica', 'meu.css'));
        self::assertNull($this->arquivos->gravar('basica', 'meu.css', "body { color: blue; }\n"));
        self::assertTrue($this->arquivos->voltarAoAnterior('basica', 'meu.css'));
        self::assertSame("body { color: red; }\n", $this->arquivos->ler('basica', 'meu.css'));
        $achado = array_values(array_filter($this->arquivos->listar('basica'), static fn (array $a): bool => $a['nome'] === 'meu.css'));
        self::assertTrue($achado[0]['texto']);
        self::assertTrue($achado[0]['anterior']);
        self::assertTrue($this->arquivos->apagar('basica', 'meu.css'));
        self::assertNull($this->arquivos->ler('basica', 'meu.css'));
    }

    public function testConteudoInvalidoERecusado(): void
    {
        self::assertNotNull($this->arquivos->gravar('basica', 'falso.png', 'isto não é png'));
        self::assertNotNull($this->arquivos->gravar('basica', 'x.css', "\xff\xfe"));
        self::assertNotNull($this->arquivos->gravar('basica', 'x.css', ''));
        self::assertNotNull($this->arquivos->gravar('basica', 'x.svg', '<svg><script>alert(1)</script></svg>'));
        self::assertNotNull($this->arquivos->gravar('basica', 'x.svg', '<svg onload="x()"></svg>'));
        self::assertNull($this->arquivos->gravar('basica', 'ok.svg', '<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>'));
        self::assertNull($this->arquivos->gravar('basica', 'ok.png', "\x89PNG\r\n\x1a\n" . str_repeat("\0", 20)));
        self::assertNotNull($this->arquivos->gravar('naoexiste', 'x.css', 'a{}'));
    }

    public function testNaoSaiDaPasta(): void
    {
        mkdir($this->raiz . '/fora');
        file_put_contents($this->raiz . '/fora/x.css', 'a{}');
        $assets = $this->caminhos->peles() . '/basica/assets';
        @mkdir($assets, 0775, true);
        symlink($this->raiz . '/fora', $assets . '/ln');
        self::assertNotNull($this->arquivos->gravar('basica', 'ln/novo.css', 'a{}'));
        self::assertFileDoesNotExist($this->raiz . '/fora/novo.css');
        self::assertNull($this->arquivos->ler('basica', 'ln/x.css'));
        unlink($assets . '/ln'); // a limpeza do teste não segue links
    }

    public function testCopiarPele(): void
    {
        self::assertNull($this->pacote->copiar('basica', 'minha'));
        self::assertTrue($this->peles->peleExiste('minha'));
        self::assertSame($this->peles->moldes('basica'), $this->peles->moldes('minha'));
        self::assertNotNull($this->pacote->copiar('basica', 'minha'), 'já existe');
        self::assertNotNull($this->pacote->copiar('basica', 'ativar'), 'reservado');
        self::assertNotNull($this->pacote->copiar('basica', 'Maiuscula'));
        self::assertNotNull($this->pacote->copiar('naoexiste', 'outra'));
    }

    public function testExportarEImportar(): void
    {
        $this->arquivos->gravar('basica', 'meu.css', "a { b: c; }\n");
        $zip = $this->pacote->exportar('basica');
        self::assertNotNull($zip);
        $z = new \ZipArchive();
        self::assertTrue($z->open($zip));
        self::assertNotFalse($z->locateName('pele.json'));
        self::assertNotFalse($z->locateName('padrao.pbl'));
        self::assertNotFalse($z->locateName('assets/meu.css'));
        $manifesto = json_decode((string) $z->getFromName('pele.json'), true);
        self::assertSame('basica', $manifesto['id']);
        $z->close();

        [$nome, $avisos] = $this->pacote->importar($zip, 'importada');
        self::assertSame('importada', $nome, implode(' | ', $avisos));
        self::assertSame($this->peles->moldes('basica'), $this->peles->moldes('importada'));
        self::assertSame("a { b: c; }\n", $this->arquivos->ler('importada', 'meu.css'));

        [$de, $erros] = $this->pacote->importar($zip, 'importada');
        self::assertNull($de);
        self::assertStringContainsString('Já existe', $erros[0]);
        [$de2] = $this->pacote->importar($zip, '');
        self::assertNull($de2, 'o id "basica" já existe');
        @unlink($zip);
    }

    public function testImportacaoRecusaPacoteRuim(): void
    {
        $faz = function (array $arquivos): string {
            $f = tempnam(sys_get_temp_dir(), 'pbl-t-') ?: self::fail();
            $z = new \ZipArchive();
            $z->open($f, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
            foreach ($arquivos as $n => $c) {
                $z->addFromString($n, $c);
            }
            $z->close();

            return $f;
        };
        $bom = ['padrao.pbl' => '<p>oi</p>'];
        foreach ([
            'php' => $bom + ['assets/x.php' => '<?php'],
            'htaccess' => $bom + ['.htaccess' => 'x'],
            'sem padrao' => ['outro.pbl' => 'x'],
            'molde quebrado' => ['padrao.pbl' => '<@se@>'],
            'png falso' => $bom + ['assets/a.png' => 'nao'],
            'manifesto ruim' => $bom + ['pele.json' => '{nao json'],
            'hash errado' => $bom + ['pele.json' => '{"id":"x","arquivos":{"padrao.pbl":"abc"}}'],
        ] as $caso => $conteudo) {
            $arq = $faz($conteudo);
            [$nome, $erros] = $this->pacote->importar($arq, 'nova-' . strlen($caso));
            self::assertNull($nome, $caso);
            self::assertNotSame([], $erros, $caso);
            self::assertFalse($this->peles->peleExiste('nova-' . strlen($caso)), $caso);
            @unlink($arq);
        }
        foreach (scandir($this->caminhos->peles()) ?: [] as $d) {
            self::assertStringStartsNotWith('zz-importando-', $d, 'sobrou pasta temporária');
        }
        $arq = $faz($bom);
        [$nome] = $this->pacote->importar($arq, 'simples');
        self::assertSame('simples', $nome);
        @unlink($arq);
    }
}
