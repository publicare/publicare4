<?php

declare(strict_types=1);

namespace Pbl\Testes;

use Pbl\Acesso\Perfil;
use Pbl\Acesso\SessaoRepositorio;
use Pbl\Aplicacao;
use Pbl\Atualizacao\Assinatura;
use Pbl\Atualizacao\Baixador;
use Pbl\Atualizacao\ErroDeAtualizacao;
use Pbl\Caminhos;
use Pbl\Galeria\Catalogo;
use Pbl\Galeria\ClienteDaGaleria;
use Pbl\Instalacao\Instalador;
use Pbl\Publicacao\ArquivosDePele;
use Pbl\Publicacao\PacoteDePele;
use Pbl\Servicos;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Galeria de peles: catálogo assinado, instalação conferida e telas do painel (ADR 0048). */
final class GaleriaDePelesTest extends TestCase
{
    private const SENHA = 'uma senha bem longa 2026';
    private const BASE = 'https://atualizacoes.exemplo.org/galeria/';

    private string $raiz;
    private Caminhos $caminhos;
    private Servicos $s;
    private int $siteId;
    private int $adminId;
    /** @var array<string, string> */
    private array $remoto = [];
    private string $privada;

    protected function setUp(): void
    {
        $this->raiz = Ajuda::raizDeProjeto();
        $this->caminhos = new Caminhos($this->raiz);
        (new Instalador($this->caminhos))->instalar('Meu Site', 'www.exemplo.org');
        file_put_contents($this->caminhos->config() . '/atualizacao.json', json_encode(['url' => 'https://atualizacoes.exemplo.org/latest.json', 'canal' => 'estavel', 'verificar' => true]));
        $this->s = Servicos::doBancoInstalado($this->caminhos);
        $this->siteId = ($this->s->sites->porHost('www.exemplo.org') ?? self::fail())->id;
        $this->adminId = $this->s->usuarios->criar('admin', 'admin@exemplo.org', 'Admin', self::SENHA, true)->id;
        ['publica' => $publica, 'privada' => $this->privada] = Assinatura::gerarPar();
        ClienteDaGaleria::$chavesParaTestes = [$publica];
        ClienteDaGaleria::$baixadorParaTestes = fn (): Baixador => $this->baixador();
    }

    protected function tearDown(): void
    {
        ClienteDaGaleria::$chavesParaTestes = null;
        ClienteDaGaleria::$baixadorParaTestes = null;
        Ajuda::apagar($this->raiz);
    }

    private function baixador(): Baixador
    {
        $remoto = &$this->remoto;

        return new class ($remoto) implements Baixador {
            /** @param array<string, string> $remoto */
            public function __construct(private array &$remoto)
            {
            }

            public function obter(string $origem, int $maximoBytes): string
            {
                return $this->remoto[$origem] ?? throw new ErroDeAtualizacao('404');
            }

            public function copiar(string $origem, string $arquivoDestino, int $maximoBytes): void
            {
                file_put_contents($arquivoDestino, $this->remoto[$origem] ?? throw new ErroDeAtualizacao('404'));
            }

            public function resolver(string $base, string $relativo): string
            {
                return $base . $relativo;
            }
        };
    }

    /** Publica no "servidor" uma pele de uma pasta e devolve o pacote. */
    private function publicar(string $id, string $versao = '1.0.0', bool $assinar = true, ?string $hashFalso = null): void
    {
        $pacote = new PacoteDePele($this->caminhos, $this->s->peles, new ArquivosDePele($this->caminhos));
        self::assertNull($pacote->copiar('basica', $id));
        $zip = $pacote->exportar($id) ?? self::fail();
        $bytes = (string) file_get_contents($zip);
        @unlink($zip);
        $this->remoto[self::BASE . "{$id}-{$versao}.zip"] = $bytes;
        $this->apagarPele($id);
        $catalogo = json_encode(['formato' => 1, 'peles' => [[
            'id' => $id, 'nome' => 'Pele ' . $id, 'descricao' => 'Uma pele de teste', 'versao' => $versao, 'autor' => 'Alguém', 'licenca' => 'MIT',
            'pacote' => "{$id}-{$versao}.zip", 'sha256' => $hashFalso ?? hash('sha256', $bytes), 'tamanho' => strlen($bytes),
        ]]], JSON_THROW_ON_ERROR);
        $this->remoto[self::BASE . 'catalogo.json'] = $catalogo;
        $this->remoto[self::BASE . 'catalogo.json.sig'] = $assinar ? Assinatura::assinar($catalogo, $this->privada) : base64_encode(str_repeat('x', 64));
    }

    private function apagarPele(string $id): void
    {
        $pasta = $this->caminhos->peles() . '/' . $id;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($pasta, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($pasta);
    }

    private function cliente(): ClienteDaGaleria
    {
        return ClienteDaGaleria::padrao($this->caminhos, $this->s->peles);
    }

    public function testBaseVemDoEnderecoDeAtualizacoes(): void
    {
        self::assertSame(self::BASE, ClienteDaGaleria::base($this->caminhos));
        file_put_contents($this->caminhos->config() . '/atualizacao.json', json_encode(['url' => 'https://x.org/a/b/latest.json']));
        self::assertSame('https://x.org/a/b/galeria/', ClienteDaGaleria::base($this->caminhos));
        file_put_contents($this->caminhos->config() . '/atualizacao.json', json_encode(['url' => 'http://x.org/latest.json']));
        self::assertNull(ClienteDaGaleria::base($this->caminhos), 'só https');
        file_put_contents($this->caminhos->config() . '/atualizacao.json', json_encode(['verificar' => false]));
        self::assertNull(ClienteDaGaleria::base($this->caminhos), 'consulta desligada');
    }

    public function testInstalaPeleDaGaleriaAssinada(): void
    {
        $this->publicar('azul');
        $c = $this->cliente();
        $catalogo = $c->catalogo();
        self::assertSame('Pele azul', $catalogo->porId('azul')['nome'] ?? '');
        [$nome, $avisos] = $c->instalar($catalogo, 'azul');
        self::assertSame('azul', $nome, implode('|', $avisos));
        self::assertTrue($this->s->peles->peleExiste('azul'));
        self::assertSame([], array_filter($avisos, static fn (string $a): bool => str_contains($a, 'sem assinatura')));
        [$de] = $c->instalar($catalogo, 'azul');
        self::assertNull($de, 'não troca pele existente');
        [$de2, $erros] = $c->instalar($catalogo, 'nao-existe');
        self::assertNull($de2);
        self::assertNotSame([], $erros);
    }

    public function testRecusaCatalogoComAssinaturaFalsa(): void
    {
        $this->publicar('azul', assinar: false);
        $this->expectException(ErroDeAtualizacao::class);
        $this->expectExceptionMessage('assinatura');
        $this->cliente()->catalogo();
    }

    public function testRecusaCatalogoAssinadoPorOutraChave(): void
    {
        $this->publicar('azul');
        ['publica' => $outra] = Assinatura::gerarPar();
        ClienteDaGaleria::$chavesParaTestes = [$outra];
        $this->expectException(ErroDeAtualizacao::class);
        $this->cliente()->catalogo();
    }

    public function testRecusaPacoteQueNaoConfereComOHashAssinado(): void
    {
        $this->publicar('azul', hashFalso: str_repeat('a', 64));
        $c = $this->cliente();
        [$nome, $erros] = $c->instalar($c->catalogo(), 'azul');
        self::assertNull($nome);
        self::assertStringContainsString('não confere', $erros[0]);
        self::assertFalse($this->s->peles->peleExiste('azul'));
    }

    public function testCatalogoMalformadoEhRecusado(): void
    {
        foreach ([
            '{"formato":2,"peles":[]}',
            '{"formato":1,"peles":[{"id":"../x","pacote":"a-1.zip","sha256":"' . str_repeat('a', 64) . '","tamanho":10}]}',
            '{"formato":1,"peles":[{"id":"ok","pacote":"../a-1.zip","sha256":"' . str_repeat('a', 64) . '","tamanho":10}]}',
            '{"formato":1,"peles":[{"id":"ok","pacote":"ok-1.zip","sha256":"curto","tamanho":10}]}',
            '{"formato":1,"peles":[{"id":"ok","pacote":"ok-1.zip","sha256":"' . str_repeat('a', 64) . '","tamanho":999999999}]}',
            'nem json',
        ] as $ruim) {
            $recusou = false;
            try {
                Catalogo::analisar($ruim);
            } catch (\InvalidArgumentException) {
                $recusou = true;
            }
            self::assertTrue($recusou, 'devia recusar: ' . $ruim);
        }
    }

    private function token(): string
    {
        $t = $this->s->sessoes()->criar($this->adminId);
        $sessao = $this->s->sessoes()->validar($t);
        if ($sessao !== null) {
            $this->s->modoElevado()->abrirParaTestes($sessao);
        }

        return $t;
    }

    /** @param array<string, mixed> $campos */
    private function req(string $metodo, string $caminho, string $token, array $campos = []): Response
    {
        $cabecalhos = ['REMOTE_ADDR' => '198.51.100.7'];
        if ($metodo === 'POST') {
            $campos = ['_csrf' => $this->s->csrf()->daSessao(SessaoRepositorio::hash($token))] + $campos;
            $cabecalhos += ['HTTP_ORIGIN' => 'https://www.exemplo.org'];
        }

        return (new Aplicacao($this->caminhos))->tratar(Request::create('https://www.exemplo.org' . $caminho, $metodo, $campos, ['__Host-pbl4' => $token], [], $cabecalhos));
    }

    public function testTelaListaEInstalaDaGaleria(): void
    {
        $this->publicar('azul');
        $t = $this->token();
        $base = '/_pbl/site/' . $this->siteId . '/peles';
        $lista = $this->req('GET', "{$base}/galeria", $t);
        self::assertSame(200, $lista->getStatusCode());
        self::assertStringContainsString('Pele azul', (string) $lista->getContent());
        self::assertStringContainsString('Uma pele de teste', (string) $lista->getContent());

        $r = $this->req('POST', "{$base}/galeria/instalar", $t, ['id' => 'azul']);
        self::assertSame(303, $r->getStatusCode(), (string) $r->getContent());
        self::assertTrue($this->s->peles->peleExiste('azul'));
        self::assertStringContainsString('Já instalada', (string) $this->req('GET', "{$base}/galeria", $t)->getContent());
        self::assertStringContainsString('galeria', (string) $this->req('GET', $base, $t)->getContent());
    }

    public function testTelaMostraErroQuandoAGaleriaEstaForaDoAr(): void
    {
        $t = $this->token();
        $r = $this->req('GET', '/_pbl/site/' . $this->siteId . '/peles/galeria', $t);
        self::assertSame(502, $r->getStatusCode());
        self::assertStringContainsString('lista de peles', (string) $r->getContent());
    }

    /**
     * Publica no "servidor" uma pele com exatamente estes arquivos (zip montado à mão) como versão `$versao`.
     *
     * @param array<string, string> $arquivos
     */
    private function publicarArquivos(string $id, string $versao, array $arquivos): void
    {
        $f = tempnam(sys_get_temp_dir(), 'pbl-z-') ?: self::fail();
        $z = new \ZipArchive();
        $z->open($f, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($arquivos as $n => $c) {
            $z->addFromString($n, $c);
        }
        $z->close();
        $bytes = (string) file_get_contents($f);
        @unlink($f);
        $this->remoto[self::BASE . "{$id}-{$versao}.zip"] = $bytes;
        $catalogo = json_encode(['formato' => 1, 'peles' => [[
            'id' => $id, 'nome' => 'Pele ' . $id, 'descricao' => 'Teste', 'versao' => $versao, 'autor' => 'A', 'licenca' => 'MIT',
            'pacote' => "{$id}-{$versao}.zip", 'sha256' => hash('sha256', $bytes), 'tamanho' => strlen($bytes),
        ]]], JSON_THROW_ON_ERROR);
        $this->remoto[self::BASE . 'catalogo.json'] = $catalogo;
        $this->remoto[self::BASE . 'catalogo.json.sig'] = Assinatura::assinar($catalogo, $this->privada);
    }

    private function lerPele(string $rel): string
    {
        return (string) file_get_contents($this->caminhos->peles() . '/verde/' . $rel);
    }

    public function testAtualizaArquivosNaoAlteradosEGuardaOsAlteradosComoPendentes(): void
    {
        $this->publicarArquivos('verde', '1.0.0', [
            'padrao.pbl' => '<p>padrao v1</p>', 'topo.pbl' => '<p>topo v1</p>', 'removido.pbl' => '<p>some</p>',
            'assets/estilo.css' => 'a{v:1}', 'assets/meu.css' => 'b{v:1}', 'pele.json' => '{"id":"verde","versao":"1.0.0"}',
        ]);
        $c = $this->cliente();
        [$nome] = $c->instalar($c->catalogo(), 'verde');
        self::assertSame('verde', $nome);
        $origem = \Pbl\Publicacao\OrigemDaPele::ler($this->caminhos, 'verde') ?? self::fail();
        self::assertSame('1.0.0', $origem->versao);
        self::assertArrayHasKey('padrao.pbl', $origem->arquivos);
        self::assertNull($c->novaVersao($c->catalogo(), 'verde'));

        // A administração mexe em dois arquivos.
        file_put_contents($this->caminhos->peles() . '/verde/topo.pbl', '<p>topo MEU</p>');
        file_put_contents($this->caminhos->peles() . '/verde/assets/meu.css', 'b{v:MEU}');

        $this->publicarArquivos('verde', '1.1.0', [
            'padrao.pbl' => '<p>padrao v2</p>', 'topo.pbl' => '<p>topo v2</p>', 'novo.pbl' => '<p>novo</p>',
            'assets/estilo.css' => 'a{v:2}', 'assets/meu.css' => 'b{v:2}', 'pele.json' => '{"id":"verde","versao":"1.1.0"}',
        ]);
        $cat = $c->catalogo();
        self::assertSame('1.1.0', $c->novaVersao($cat, 'verde'));
        [$r, $erros] = $c->atualizar($cat, 'verde', $this->adminId);
        self::assertSame([], $erros);
        self::assertNotNull($r);
        self::assertSame('<p>padrao v2</p>', $this->lerPele('padrao.pbl'), 'não alterado: trocado');
        self::assertSame('a{v:2}', $this->lerPele('assets/estilo.css'));
        self::assertSame('<p>novo</p>', $this->lerPele('novo.pbl'), 'arquivo novo entra');
        self::assertFileDoesNotExist($this->caminhos->peles() . '/verde/removido.pbl', 'removido na versão nova e não alterado: some');
        self::assertSame('<p>topo MEU</p>', $this->lerPele('topo.pbl'), 'alterado: intacto');
        self::assertSame('b{v:MEU}', $this->lerPele('assets/meu.css'));
        self::assertEqualsCanonicalizing(['topo.pbl', 'assets/meu.css'], $r['mantidos']);
        self::assertEqualsCanonicalizing(['topo.pbl', 'assets/meu.css'], \Pbl\Publicacao\OrigemDaPele::pendentes($this->caminhos, 'verde'));
        self::assertSame('<p>topo v2</p>', $this->lerPele('.atualizacao/topo.pbl'));
        self::assertSame('1.1.0', (\Pbl\Publicacao\OrigemDaPele::ler($this->caminhos, 'verde') ?? self::fail())->versao);
        // O modelo trocado ficou no histórico (dá para voltar); o antigo css foi guardado.
        self::assertNotSame([], $this->s->peles->historico('verde', 'padrao'));
        self::assertFileExists($this->caminhos->peles() . '/verde/.anterior/estilo.css');
        self::assertNull($c->novaVersao($cat, 'verde'), 'já está na mais nova');
        [$de, $erros2] = $c->atualizar($cat, 'verde', $this->adminId);
        self::assertNull($de);
        self::assertStringContainsString('mais nova', $erros2[0]);
    }

    public function testArquivoApagadoPelaAdministracaoNaoVoltaNaAtualizacao(): void
    {
        $this->publicarArquivos('verde', '1.0.0', ['padrao.pbl' => '<p>a</p>', 'assets/x.css' => 'x{}']);
        $c = $this->cliente();
        $c->instalar($c->catalogo(), 'verde');
        unlink($this->caminhos->peles() . '/verde/assets/x.css');
        $this->publicarArquivos('verde', '1.0.1', ['padrao.pbl' => '<p>b</p>', 'assets/x.css' => 'x{v:2}']);
        [$r] = $c->atualizar($c->catalogo(), 'verde', null);
        self::assertNotNull($r);
        self::assertFileDoesNotExist($this->caminhos->peles() . '/verde/assets/x.css');
        self::assertSame('<p>b</p>', $this->lerPele('padrao.pbl'));
    }

    public function testAtualizarPeleQueNaoVeioDaGaleriaOuPacoteRuim(): void
    {
        $this->publicarArquivos('verde', '1.0.0', ['padrao.pbl' => '<p>a</p>']);
        $c = $this->cliente();
        [$r, $erros] = $c->atualizar($c->catalogo(), 'basica', null);
        self::assertNull($r);
        self::assertNotSame([], $erros);

        $c->instalar($c->catalogo(), 'verde');
        $this->publicarArquivos('verde', '2.0.0', ['padrao.pbl' => '<@se@>']);
        [$r2, $erros2] = $c->atualizar($c->catalogo(), 'verde', null);
        self::assertNull($r2, 'molde quebrado na versão nova: recusa');
        self::assertNotSame([], $erros2);
        self::assertSame('<p>a</p>', $this->lerPele('padrao.pbl'));
        self::assertSame('1.0.0', (\Pbl\Publicacao\OrigemDaPele::ler($this->caminhos, 'verde') ?? self::fail())->versao);
        foreach (scandir($this->caminhos->peles()) ?: [] as $d) {
            self::assertStringStartsNotWith('zz-importando-', $d);
        }
    }

    public function testTelasAtualizarEDecidirPendencias(): void
    {
        $this->publicarArquivos('verde', '1.0.0', ['padrao.pbl' => '<p>a</p>', 'topo.pbl' => '<p>topo v1</p>']);
        $c = $this->cliente();
        $c->instalar($c->catalogo(), 'verde');
        file_put_contents($this->caminhos->peles() . '/verde/topo.pbl', '<p>topo MEU</p>');
        $this->publicarArquivos('verde', '1.1.0', ['padrao.pbl' => '<p>b</p>', 'topo.pbl' => '<p>topo v2</p>']);
        $t = $this->token();
        $base = '/_pbl/site/' . $this->siteId . '/peles';
        $lista = (string) $this->req('GET', "{$base}/galeria", $t)->getContent();
        self::assertStringContainsString('Atualizações disponíveis', $lista);
        self::assertStringContainsString('1.1.0', $lista);

        $r = $this->req('POST', "{$base}/galeria/atualizar", $t, ['pele' => 'verde']);
        self::assertSame(303, $r->getStatusCode(), (string) $r->getContent());
        self::assertStringContainsString('/verde/atualizacao', (string) $r->headers->get('Location'));
        $tela = (string) $this->req('GET', "{$base}/verde/atualizacao", $t)->getContent();
        self::assertStringContainsString('topo.pbl', $tela);
        self::assertStringContainsString('topo MEU', $tela);
        self::assertStringContainsString('topo v2', $tela);
        self::assertStringContainsString('esperando decisão', (string) $this->req('GET', $base, $t)->getContent());

        self::assertSame(303, $this->req('POST', "{$base}/verde/atualizacaousar", $t, ['arquivo' => 'topo.pbl'])->getStatusCode());
        self::assertSame('<p>topo v2</p>', $this->lerPele('topo.pbl'));
        self::assertSame([], \Pbl\Publicacao\OrigemDaPele::pendentes($this->caminhos, 'verde'));
        self::assertSame(404, $this->req('POST', "{$base}/verde/atualizacaomanter", $t, ['arquivo' => 'topo.pbl'])->getStatusCode());
        self::assertSame(404, $this->req('POST', "{$base}/verde/atualizacaousar", $t, ['arquivo' => '../../x'])->getStatusCode());
    }

    public function testManterDescartaAPendencia(): void
    {
        $this->publicarArquivos('verde', '1.0.0', ['padrao.pbl' => '<p>a</p>', 'topo.pbl' => '<p>topo v1</p>']);
        $c = $this->cliente();
        $c->instalar($c->catalogo(), 'verde');
        file_put_contents($this->caminhos->peles() . '/verde/topo.pbl', '<p>topo MEU</p>');
        $this->publicarArquivos('verde', '1.1.0', ['padrao.pbl' => '<p>a</p>', 'topo.pbl' => '<p>topo v2</p>']);
        $c->atualizar($c->catalogo(), 'verde', null);
        $t = $this->token();
        $base = '/_pbl/site/' . $this->siteId . '/peles';
        self::assertSame(303, $this->req('POST', "{$base}/verde/atualizacaomanter", $t, ['arquivo' => 'topo.pbl'])->getStatusCode());
        self::assertSame('<p>topo MEU</p>', $this->lerPele('topo.pbl'));
        self::assertSame([], \Pbl\Publicacao\OrigemDaPele::pendentes($this->caminhos, 'verde'));
    }

    public function testEditorNaoAcessaAGaleria(): void
    {
        $id = $this->s->usuarios->criar('editor', 'ed@exemplo.org', 'Editor', self::SENHA)->id;
        $site = $this->s->sites->porId($this->siteId) ?? self::fail();
        $this->s->usuarios->conceder($id, (int) $site->objetoRaizId, Perfil::Editor);
        $t = $this->s->sessoes()->criar($id);
        self::assertSame(403, $this->req('GET', '/_pbl/site/' . $this->siteId . '/peles/galeria', $t)->getStatusCode());
        self::assertSame(403, $this->req('POST', '/_pbl/site/' . $this->siteId . '/peles/galeria/instalar', $t, ['id' => 'azul'])->getStatusCode());
    }
}
