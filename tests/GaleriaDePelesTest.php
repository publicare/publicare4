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
        return ClienteDaGaleria::padrao($this->caminhos, new PacoteDePele($this->caminhos, $this->s->peles, new ArquivosDePele($this->caminhos)));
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
