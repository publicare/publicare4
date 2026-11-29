<?php

declare(strict_types=1);

namespace Pbl\Testes;

use PHPUnit\Framework\TestCase;

/** Instalação com mais de um site (ex.: o do manual): o menu ganha o seletor "Site em uso" e as telas de Site seguem o escolhido. */
final class SeletorDeSiteTest extends TestCase
{
    use AdminAuxiliar;

    private int $segundoSiteId;

    private function criarSegundoSite(): void
    {
        $pagina = $this->s->classes->porNome('pagina') ?? self::fail();
        $site = $this->s->sites->criar('Manual do Projeto', 'manual.exemplo.org');
        $inicio = $this->s->objetos->criar($site->id, $pagina, null, 'Manual', '', ['resumo' => 'r', 'corpo' => '<p>c</p>']);
        $this->s->sites->definirRaiz($site->id, $inicio->id);
        $this->segundoSiteId = $site->id;
    }

    public function testComUmSoSiteNaoHaSeletor(): void
    {
        $h = $this->html($this->req('GET', '/_pbl/', $this->token('admin')));
        self::assertStringNotContainsString('Site em uso', $h);
        self::assertStringContainsString('/_pbl/site/' . $this->siteId . '/dominios', $h);
    }

    public function testComDoisSitesOMenuMostraOsDoisEComecaPeloPrimeiro(): void
    {
        $this->criarSegundoSite();
        $h = $this->html($this->req('GET', '/_pbl/', $this->token('admin')));

        self::assertStringContainsString('Site em uso', $h);
        self::assertStringContainsString('Manual do Projeto', $h);
        self::assertStringContainsString('href="/_pbl/site/' . $this->segundoSiteId . '/configuracoes"', $h, 'fora de uma tela de site, o seletor abre as configurações');
        self::assertStringContainsString('href="/_pbl/site/' . $this->siteId . '/dominios"', $h, 'o menu de Site é o do primeiro');
        self::assertMatchesRegularExpression('#<a href="/_pbl/site/' . $this->siteId . '/configuracoes" aria-current="true">#', $h);
    }

    public function testNaTelaDeUmSiteOMenuSegueEleEOSeletorMantemATela(): void
    {
        $this->criarSegundoSite();
        $token = $this->token('admin');
        $r = $this->req('GET', '/_pbl/site/' . $this->segundoSiteId . '/dominios', $token);
        $h = $this->html($r);

        self::assertSame(200, $r->getStatusCode());
        self::assertMatchesRegularExpression('#<a href="/_pbl/site/' . $this->segundoSiteId . '/dominios" aria-current="true">#', $h, 'o segundo é o site em uso');
        self::assertStringContainsString('href="/_pbl/site/' . $this->segundoSiteId . '/peles"', $h, 'o menu de Estrutura e Site acompanha o escolhido');
        self::assertStringContainsString('href="/_pbl/site/' . $this->siteId . '/dominios"', $h, 'o seletor leva ao outro site na mesma tela');
        $cookie = null;
        foreach ($r->headers->getCookies() as $c) {
            $cookie = $c->getName() === 'pbl4_site' ? $c : $cookie;
        }
        self::assertNotNull($cookie, 'lembra o site escolhido');
        self::assertSame((string) $this->segundoSiteId, $cookie->getValue());
        self::assertSame('/_pbl', $cookie->getPath());
        self::assertTrue($cookie->isHttpOnly());
    }

    public function testTelasSemSiteNaUrlUsamOSiteLembradoNoCookie(): void
    {
        $this->criarSegundoSite();
        $token = $this->token('admin');
        $h = $this->html($this->req('GET', '/_pbl/conteudo', $token, [], [], ['pbl4_site' => (string) $this->segundoSiteId]));

        self::assertStringContainsString('href="/_pbl/site/' . $this->segundoSiteId . '/dominios"', $h);
        self::assertStringNotContainsString('href="/_pbl/site/' . $this->siteId . '/dominios"', $h);
    }

    public function testCookieInvalidoOuDeSiteQueAContaNaoAdministraVoltaAoPrimeiro(): void
    {
        $this->criarSegundoSite();
        $token = $this->token('admin');
        foreach (['999', 'abc', '0', '-1'] as $ruim) {
            $h = $this->html($this->req('GET', '/_pbl/conteudo', $token, [], [], ['pbl4_site' => $ruim]));
            self::assertStringContainsString('href="/_pbl/site/' . $this->siteId . '/dominios"', $h, "cookie {$ruim}");
        }
        // um editor (sem administrar nenhum site) não vê seletor nem menu de Site
        $h = $this->html($this->req('GET', '/_pbl/conteudo', $this->token('editor'), [], [], ['pbl4_site' => (string) $this->segundoSiteId]));
        self::assertStringNotContainsString('Site em uso', $h);
        self::assertStringNotContainsString('/dominios', $h);
    }

    public function testSiteDaUrlQueAContaNaoAdministraNaoViraOSiteDoMenu(): void
    {
        $this->criarSegundoSite();
        $r = $this->req('GET', '/_pbl/site/999999/dominios', $this->token('admin'));
        $h = $this->html($r);
        self::assertSame(403, $r->getStatusCode());
        foreach ($r->headers->getCookies() as $c) {
            self::assertNotSame('pbl4_site', $c->getName(), 'site inexistente não é lembrado');
        }
        self::assertStringContainsString('href="/_pbl/site/' . $this->siteId . '/dominios"', $h);
    }
}
