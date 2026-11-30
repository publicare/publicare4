<?php

declare(strict_types=1);

namespace Pbl\Testes;

use Pbl\Acesso\Perfil;
use Pbl\Acesso\SessaoRepositorio;
use Pbl\Aplicacao;
use Pbl\Caminhos;
use Pbl\Instalacao\Instalador;
use Pbl\Publicacao\GerenciadorDePeles;
use Pbl\Servicos;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Telas de arquivos da pele, cópia, exportação e importação (ADR 0046). */
final class AdminPeleArquivosTest extends TestCase
{
    private const SENHA = 'uma senha bem longa 2026';
    private const ORIGEM = ['HTTP_ORIGIN' => 'https://www.exemplo.org'];
    private string $raiz;
    private Caminhos $caminhos;
    private Servicos $s;
    private int $siteId;
    /** @var array<string, int> */
    private array $ids = [];

    protected function setUp(): void
    {
        $this->raiz = Ajuda::raizDeProjeto();
        $this->caminhos = new Caminhos($this->raiz);
        (new Instalador($this->caminhos))->instalar('Meu Site', 'www.exemplo.org');
        $this->s = Servicos::doBancoInstalado($this->caminhos);
        $site = $this->s->sites->porHost('www.exemplo.org') ?? self::fail();
        $this->siteId = $site->id;
        $u = $this->s->usuarios;
        $this->ids['admin'] = $u->criar('admin', 'admin@exemplo.org', 'Admin', self::SENHA, true)->id;
        $this->ids['editor'] = $u->criar('editor', 'editor@exemplo.org', 'Editor', self::SENHA)->id;
        $u->conceder($this->ids['editor'], (int) $site->objetoRaizId, Perfil::Editor);
    }

    protected function tearDown(): void
    {
        Ajuda::apagar($this->raiz);
    }

    private function token(string $login): string
    {
        $token = $this->tokenSemElevar($login);
        $sessao = $this->s->sessoes()->validar($token);
        if ($sessao !== null) {
            $this->s->modoElevado()->abrirParaTestes($sessao);
        }

        return $token;
    }

    private function tokenSemElevar(string $login): string
    {
        return $this->s->sessoes()->criar($this->ids[$login]);
    }

    /**
     * @param array<string, mixed> $campos
     * @param array<string, string> $cabecalhos
     */
    private function req(string $metodo, string $caminho, ?string $token = null, array $campos = [], array $cabecalhos = []): Response
    {
        $cookies = $token === null ? [] : ['__Host-pbl4' => $token];
        $r = Request::create('https://www.exemplo.org' . $caminho, $metodo, $campos, $cookies, [], ['REMOTE_ADDR' => '198.51.100.7'] + $cabecalhos);

        return (new Aplicacao($this->caminhos))->tratar($r);
    }

    /** @param array<string, mixed> $campos */
    private function post(string $token, string $caminho, array $campos, bool $comCsrf = true): Response
    {
        $csrf = $this->s->csrf()->daSessao(SessaoRepositorio::hash($token));

        return $this->req('POST', $caminho, $token, ($comCsrf ? ['_csrf' => $csrf] : []) + $campos, self::ORIGEM);
    }

    /**
     * @param array<string, mixed> $campos
     * @param array<string, UploadedFile> $arquivos
     */
    private function postArquivo(string $token, string $caminho, array $campos, array $arquivos): Response
    {
        $csrf = $this->s->csrf()->daSessao(SessaoRepositorio::hash($token));
        $r = Request::create('https://www.exemplo.org' . $caminho, 'POST', ['_csrf' => $csrf] + $campos, ['__Host-pbl4' => $token], $arquivos, ['REMOTE_ADDR' => '198.51.100.7'] + self::ORIGEM);

        return (new Aplicacao($this->caminhos))->tratar($r);
    }

    private function upload(string $nome, string $conteudo): UploadedFile
    {
        $f = tempnam(sys_get_temp_dir(), 'pbl-up-') ?: self::fail();
        file_put_contents($f, $conteudo);

        return new UploadedFile($f, $nome, null, null, true);
    }

    private function base(): string
    {
        return '/_pbl/site/' . $this->siteId . '/peles/basica';
    }

    private function html(Response $r): string
    {
        return (string) $r->getContent();
    }

    public function testEnviarEditarVoltarEApagarArquivo(): void
    {
        $t = $this->token('admin');
        $b = $this->base();
        self::assertSame(200, $this->req('GET', "{$b}/arquivos", $t)->getStatusCode());
        self::assertSame(303, $this->postArquivo($t, "{$b}/arquivos", ['pasta' => 'extra'], ['arquivo' => $this->upload('tema.css', "a { b: c; }\n")])->getStatusCode());
        self::assertSame("a { b: c; }\n", file_get_contents($this->caminhos->peles() . '/basica/assets/extra/tema.css'));
        $html = $this->html($this->req('GET', "{$b}/arquivos", $t));
        self::assertStringContainsString('extra/tema.css', $html);

        $editar = $this->html($this->req('GET', "{$b}/arquivo?nome=extra%2Ftema.css", $t));
        self::assertStringContainsString('a { b: c; }', $editar);
        $base = hash('sha256', "a { b: c; }\n");
        self::assertSame(303, $this->post($t, "{$b}/arquivo", ['nome' => 'extra/tema.css', 'conteudo' => "a { b: d; }\n", 'base' => $base])->getStatusCode());
        self::assertSame("a { b: d; }\n", file_get_contents($this->caminhos->peles() . '/basica/assets/extra/tema.css'));
        // base velha: conflito
        self::assertSame(409, $this->post($t, "{$b}/arquivo", ['nome' => 'extra/tema.css', 'conteudo' => 'x', 'base' => $base])->getStatusCode());
        self::assertSame(303, $this->post($t, "{$b}/arquivovoltar", ['nome' => 'extra/tema.css'])->getStatusCode());
        self::assertSame("a { b: c; }\n", file_get_contents($this->caminhos->peles() . '/basica/assets/extra/tema.css'));
        self::assertSame(303, $this->post($t, "{$b}/arquivoapagar", ['nome' => 'extra/tema.css'])->getStatusCode());
        self::assertFileDoesNotExist($this->caminhos->peles() . '/basica/assets/extra/tema.css');
    }

    public function testEnvioRecusaArquivoPerigosoOuFalso(): void
    {
        $t = $this->token('admin');
        $b = $this->base();
        foreach (['x.php' => '<?php echo 1;', 'a.png' => 'nao sou png', '.htaccess' => 'x', 'a.svg' => '<svg><script>1</script></svg>'] as $nome => $conteudo) {
            self::assertSame(422, $this->postArquivo($t, "{$b}/arquivos", [], ['arquivo' => $this->upload($nome, $conteudo)])->getStatusCode(), $nome);
        }
        self::assertSame(422, $this->postArquivo($t, "{$b}/arquivos", ['pasta' => '../..'], ['arquivo' => $this->upload('x.css', 'a{}')])->getStatusCode());
        self::assertFileDoesNotExist($this->raiz . '/x.css');
    }

    public function testSoAdministradorEComCsrf(): void
    {
        $e = $this->token('editor');
        $b = $this->base();
        self::assertSame(403, $this->req('GET', "{$b}/arquivos", $e)->getStatusCode());
        self::assertSame(403, $this->postArquivo($e, "{$b}/arquivos", [], ['arquivo' => $this->upload('x.css', 'a{}')])->getStatusCode());
        $t = $this->token('admin');
        self::assertSame(403, $this->post($t, "{$b}/copiar", ['novo' => 'outra'], false)->getStatusCode());
        self::assertFalse($this->s->peles->peleExiste('outra'));
    }

    public function testCopiarExportarEImportarPelaTela(): void
    {
        $t = $this->token('admin');
        $b = $this->base();
        self::assertSame(303, $this->post($t, "{$b}/copiar", ['novo' => 'minha'])->getStatusCode());
        self::assertTrue($this->s->peles->peleExiste('minha'));
        self::assertSame(422, $this->post($t, "{$b}/copiar", ['novo' => 'minha'])->getStatusCode());

        $zip = $this->req('GET', "{$b}/exportar", $t);
        self::assertSame(200, $zip->getStatusCode());
        self::assertSame('application/zip', $zip->headers->get('Content-Type'));
        self::assertStringContainsString('pele-basica.zip', (string) $zip->headers->get('Content-Disposition'));
        $arq = tempnam(sys_get_temp_dir(), 'pbl-z-') ?: self::fail();
        copy($zip instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse ? $zip->getFile()->getPathname() : self::fail(), $arq);

        $lista = '/_pbl/site/' . $this->siteId . '/peles/importar';
        self::assertSame(303, $this->postArquivo($t, $lista, ['nome' => 'trazida'], ['pacote' => new UploadedFile($arq, 'p.zip', null, null, true)])->getStatusCode());
        self::assertTrue($this->s->peles->peleExiste('trazida'));
        self::assertSame(422, $this->postArquivo($t, $lista, ['nome' => 'trazida'], ['pacote' => new UploadedFile($arq, 'p.zip', null, null, true)])->getStatusCode());
        $ruim = $this->upload('r.zip', 'isto nao e zip');
        self::assertSame(422, $this->postArquivo($t, $lista, ['nome' => 'outra2'], ['pacote' => $ruim])->getStatusCode());
        self::assertFalse($this->s->peles->peleExiste('outra2'));
    }
}
