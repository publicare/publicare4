<?php

declare(strict_types=1);

namespace Pbl\Admin;

use Pbl\Acesso\Csrf;
use Pbl\Acesso\Rede;
use Pbl\Acesso\SessaoAtiva;
use Pbl\Atualizacao\ErroDeAtualizacao;
use Pbl\Conteudo\Site;
use Pbl\Galeria\Catalogo;
use Pbl\Galeria\ClienteDaGaleria;
use Pbl\Publicacao\ArquivosDePele;
use Pbl\Publicacao\PacoteDePele;
use Pbl\Servicos;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A galeria de peles no painel (ADR 0048): lista o catálogo assinado e instala uma pele com um clique. Só quem administra o site
 * (conferido por `TelasDeSite`); todo POST confere origem e CSRF antes (também lá) e pede a senha. A instalação passa pelas mesmas
 * conferências do pacote por arquivo, mais a assinatura do catálogo e o SHA-256 do pacote.
 */
final class TelasDeGaleria
{
    use AuxiliaresDeTela;

    public function __construct(
        private readonly Servicos $servicos,
        private readonly Rede $rede,
        private readonly Csrf $csrf,
    ) {
    }

    public function tratar(SessaoAtiva $sessao, Site $site, string $tela, Request $req): Response
    {
        return $tela === 'galInstalar' ? $this->instalar($sessao, $site, $req) : $this->lista($sessao, $site, '');
    }

    private function cliente(): ClienteDaGaleria
    {
        $pele = new PacoteDePele($this->servicos->caminhos, $this->servicos->peles, new ArquivosDePele($this->servicos->caminhos));

        return ClienteDaGaleria::padrao($this->servicos->caminhos, $pele);
    }

    private function base(Site $site): string
    {
        return Painel::PREFIXO . '/site/' . $site->id . '/peles';
    }

    private function lista(SessaoAtiva $sessao, Site $site, string $aviso, int $status = Response::HTTP_OK): Response
    {
        $url = $this->base($site);
        try {
            $catalogo = $this->cliente()->catalogo();
        } catch (ErroDeAtualizacao $e) {
            return $this->pagina($sessao, $site, $aviso . '<div class="alert alert-warning" role="alert">' . Pagina::h($e->getMessage()) . '</div>'
                . '<p>Você ainda pode importar um pacote .zip na <a href="' . $url . '">lista de peles</a>.</p>', $status === Response::HTTP_OK ? Response::HTTP_BAD_GATEWAY : $status);
        }
        $instaladas = array_flip($this->servicos->peles->peles());
        $cartoes = '';
        foreach ($catalogo->peles as $p) {
            $tem = isset($instaladas[$p['id']]);
            $meta = array_filter([$p['versao'] !== '' ? 'versão ' . $p['versao'] : '', $p['autor'], $p['licenca']]);
            $cartoes .= '<div class="col"><div class="card h-100"><div class="card-body d-flex flex-column">'
                . '<h2 class="h5 card-title">' . Pagina::h($p['nome']) . '</h2>'
                . ($meta === [] ? '' : '<p class="small text-body-secondary mb-1">' . Pagina::h(implode(' · ', $meta)) . '</p>')
                . '<p class="card-text flex-grow-1">' . Pagina::h($p['descricao']) . '</p>'
                . ($tem ? '<p class="mb-0"><span class="badge text-bg-success">Já instalada</span></p>'
                    : '<form method="post" action="' . $url . '/galeria/instalar" class="mt-2">' . $this->campoCsrf($sessao)
                    . '<input type="hidden" name="id" value="' . Pagina::h($p['id']) . '">'
                    . $this->campoSenha($sessao, 'campo-senha-gal-' . md5($p['id']))
                    . '<button type="submit" class="btn btn-primary" aria-label="Instalar a pele ' . Pagina::h($p['nome']) . '">Instalar</button></form>')
                . '</div></div></div>';
        }
        $corpo = $aviso . '<p class="text-body-secondary">Peles prontas, com assinatura conferida. Depois de instalar, escolha em <a href="' . $url . '">Peles</a> qual usar neste site.</p>'
            . ($cartoes === '' ? '<p>A galeria está vazia por enquanto.</p>' : '<div class="row row-cols-1 row-cols-md-2 row-cols-xl-3 g-3">' . $cartoes . '</div>');

        return $this->pagina($sessao, $site, $corpo, $status);
    }

    private function instalar(SessaoAtiva $sessao, Site $site, Request $req): Response
    {
        $id = $req->request->get('id');
        if (!is_string($id)) {
            return $this->lista($sessao, $site, $this->erro('Escolha uma pele.'), Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $falha = $this->exigirReautenticacao($sessao, $req, 'pele');
        if ($falha !== null) {
            return $this->aplicarFalhaDeReautenticacao($this->lista($sessao, $site, $this->erro($falha['mensagem']), $falha['status']), $falha);
        }
        $cliente = $this->cliente();
        try {
            [$nome, $mensagens] = $cliente->instalar($cliente->catalogo(), $id);
        } catch (ErroDeAtualizacao $e) {
            return $this->lista($sessao, $site, $this->erro($e->getMessage()), Response::HTTP_BAD_GATEWAY);
        }
        if ($nome === null) {
            return $this->lista($sessao, $site, '<div class="alert alert-danger" role="alert"><ul class="mb-0"><li>' . implode('</li><li>', array_map(Pagina::h(...), array_slice($mensagens, 0, 10))) . '</li></ul></div>', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->servicos->auditoria->registrar('pele.galeria.instalar', 'usuario:' . $sessao->usuario->id, $sessao->usuario->id, null, ['site_id' => $site->id, 'pele' => $nome]);

        return new RedirectResponse($this->base($site) . '/' . $nome . '?ok=galeria', Response::HTTP_SEE_OTHER);
    }

    private function pagina(SessaoAtiva $sessao, Site $site, string $corpo, int $status = Response::HTTP_OK): Response
    {
        return Pagina::resposta('Galeria de peles', $corpo, $status, false, $this->barra($sessao), [[$site->nome, Painel::PREFIXO . '/'], ['Peles', $this->base($site)], ['Galeria', null]]);
    }
}
