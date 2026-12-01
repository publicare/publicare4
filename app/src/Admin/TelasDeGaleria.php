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
use Pbl\Publicacao\OrigemDaPele;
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
        private readonly \Closure $republicar,
    ) {
    }

    public function tratar(SessaoAtiva $sessao, Site $site, string $tela, string $pele, Request $req): Response
    {
        return match ($tela) {
            'galInstalar' => $this->instalar($sessao, $site, $req),
            'galAtualizar' => $this->atualizar($sessao, $site, $req),
            'galPendentes' => $this->pendentes($sessao, $site, $pele, $this->aviso($req)),
            'galUsar' => $this->decidir($sessao, $site, $pele, $req, true),
            'galManter' => $this->decidir($sessao, $site, $pele, $req, false),
            default => $this->lista($sessao, $site, $this->aviso($req)),
        };
    }

    private function cliente(): ClienteDaGaleria
    {
        return ClienteDaGaleria::padrao($this->servicos->caminhos, $this->servicos->peles);
    }

    private function aviso(Request $req): string
    {
        $q = $req->query->all();
        $html = '';
        if (is_string($q['ok'] ?? null) && $q['ok'] === 'atualizada') {
            $m = is_string($q['m'] ?? null) ? array_map('intval', explode('-', $q['m'])) : [];
            $html = '<div class="alert alert-success" role="status">Pele atualizada'
                . (count($m) === 4 ? ': ' . $m[0] . ' arquivo(s) trocado(s), ' . $m[1] . ' novo(s), ' . $m[2] . ' removido(s)' . ($m[3] > 0 ? ' e ' . $m[3] . ' com versão nova esperando a sua decisão' : '') : '') . '.</div>';
        } elseif (($q['ok'] ?? null) === 'usada') {
            $html = '<div class="alert alert-success" role="status">Versão nova aplicada.</div>';
        } elseif (($q['ok'] ?? null) === 'mantida') {
            $html = '<div class="alert alert-success" role="status">Mantida a sua versão.</div>';
        }
        if (($q['rep'] ?? null) === 'falhou') {
            $html .= '<div class="alert alert-warning" role="status">A alteração foi salva, mas as páginas não puderam ser republicadas agora. Publique o site de novo (<code>bin/pbl publicar</code>).</div>';
        }

        return $html;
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
        $atualizaveis = '';
        $cliente = $this->cliente();
        foreach ($this->servicos->peles->peles() as $instalada) {
            $nova = $cliente->novaVersao($catalogo, $instalada);
            $o = OrigemDaPele::ler($this->servicos->caminhos, $instalada);
            if ($nova !== null && $o !== null) {
                $atualizaveis .= '<li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2"><span><code>' . Pagina::h($instalada) . '</code>: versão '
                    . Pagina::h($o->versao) . ' → <strong>' . Pagina::h($nova) . '</strong></span>'
                    . '<form method="post" action="' . $url . '/galeria/atualizar" class="d-flex flex-wrap gap-2 align-items-end">' . $this->campoCsrf($sessao)
                    . '<input type="hidden" name="pele" value="' . Pagina::h($instalada) . '">' . $this->campoSenha($sessao, 'campo-senha-atu-' . md5($instalada))
                    . '<button type="submit" class="btn btn-sm btn-primary">Atualizar</button></form></li>';
            }
        }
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
        $corpo = $aviso . ($atualizaveis === '' ? '' : '<h2 class="h5">Atualizações disponíveis</h2><ul class="list-group mb-4">' . $atualizaveis . '</ul>')
            . '<p class="text-body-secondary">Peles prontas, com assinatura conferida. Depois de instalar, escolha em <a href="' . $url . '">Peles</a> qual usar neste site.</p>'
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

    private function atualizar(SessaoAtiva $sessao, Site $site, Request $req): Response
    {
        $pele = $req->request->get('pele');
        if (!is_string($pele) || !$this->servicos->peles->peleExiste($pele)) {
            return $this->lista($sessao, $site, $this->erro('Escolha uma pele instalada.'), Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $falha = $this->exigirReautenticacao($sessao, $req, 'pele');
        if ($falha !== null) {
            return $this->aplicarFalhaDeReautenticacao($this->lista($sessao, $site, $this->erro($falha['mensagem']), $falha['status']), $falha);
        }
        $cliente = $this->cliente();
        try {
            [$r, $erros] = $cliente->atualizar($cliente->catalogo(), $pele, $sessao->usuario->id);
        } catch (ErroDeAtualizacao $e) {
            return $this->lista($sessao, $site, $this->erro($e->getMessage()), Response::HTTP_BAD_GATEWAY);
        }
        if ($r === null) {
            return $this->lista($sessao, $site, '<div class="alert alert-danger" role="alert"><ul class="mb-0"><li>' . implode('</li><li>', array_map(Pagina::h(...), array_slice($erros, 0, 10))) . '</li></ul></div>', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->servicos->auditoria->registrar('pele.galeria.atualizar', 'usuario:' . $sessao->usuario->id, $sessao->usuario->id, null, ['site_id' => $site->id, 'pele' => $pele, 'versao' => $r['versao']]);
        $falhou = ($this->republicar)($pele);
        $destino = $r['mantidos'] === [] ? $this->base($site) . '/galeria' : $this->base($site) . '/' . $pele . '/atualizacao';

        return new RedirectResponse($destino . '?ok=atualizada&m=' . $r['trocados'] . '-' . $r['novos'] . '-' . $r['removidos'] . '-' . count($r['mantidos']) . ($falhou ? '&rep=falhou' : ''), Response::HTTP_SEE_OTHER);
    }

    /** Arquivos que a administração alterou e que têm versão nova esperando: ver a diferença e escolher. */
    private function pendentes(SessaoAtiva $sessao, Site $site, string $pele, string $aviso): Response
    {
        if (!$this->servicos->peles->peleExiste($pele)) {
            return Pagina::resposta('Não encontrado', '<div class="alert alert-warning" role="alert">Esta pele não existe.</div><p><a href="' . $this->base($site) . '">Voltar</a></p>', Response::HTTP_NOT_FOUND, false, $this->barra($sessao));
        }
        $url = $this->base($site) . '/' . $pele;
        $dir = $this->servicos->caminhos->peles() . '/' . $pele;
        $corpo = $aviso;
        $lista = OrigemDaPele::pendentes($this->servicos->caminhos, $pele);
        foreach ($lista as $rel) {
            $nova = (string) file_get_contents($dir . '/' . OrigemDaPele::PENDENTES . '/' . $rel);
            $atual = is_file($dir . '/' . $rel) ? (string) file_get_contents($dir . '/' . $rel) : '';
            $texto = str_ends_with($rel, '.pbl') || ArquivosDePele::ehTexto($rel) || $rel === 'pele.json';
            $corpo .= '<section class="mb-4"><h2 class="h5"><code>' . Pagina::h($rel) . '</code></h2>';
            if ($texto) {
                $corpo .= '<p class="small text-body-secondary mb-1">Seu arquivo (−) e a versão nova da pele (+):</p><pre class="pbl-realce pbl-diff"><code>';
                foreach (DiffDeLinhas::calcular(explode("\n", $atual), explode("\n", $nova)) as $op) {
                    $classe = match ($op['tipo']) { 'add' => 'pbl-diff-add', 'rem' => 'pbl-diff-rem', default => 'pbl-diff-igual' };
                    $marca = match ($op['tipo']) { 'add' => '+ ', 'rem' => '- ', default => '  ' };
                    $corpo .= '<span class="' . $classe . '">' . $marca . Pagina::h($op['linha']) . "</span>\n";
                }
                $corpo .= '</code></pre>';
            } else {
                $corpo .= '<p>Arquivo binário: a versão nova tem ' . strlen($nova) . ' bytes; o seu tem ' . strlen($atual) . '.</p>';
            }
            $corpo .= '<div class="d-flex flex-wrap gap-2 align-items-end">'
                . '<form method="post" action="' . $url . '/atualizacaousar" class="d-flex flex-wrap gap-2 align-items-end">' . $this->campoCsrf($sessao) . '<input type="hidden" name="arquivo" value="' . Pagina::h($rel) . '">'
                . $this->campoSenha($sessao, 'campo-senha-us-' . md5($rel)) . '<button type="submit" class="btn btn-primary btn-sm">Usar a versão nova</button></form>'
                . '<form method="post" action="' . $url . '/atualizacaomanter">' . $this->campoCsrf($sessao) . '<input type="hidden" name="arquivo" value="' . Pagina::h($rel) . '">'
                . '<button type="submit" class="btn btn-outline-secondary btn-sm">Manter o meu</button></form></div></section>';
        }
        if ($lista === []) {
            $corpo .= '<p>Nenhum arquivo esperando decisão.</p>';
        }

        return Pagina::resposta('Atualização da pele ' . $pele, $corpo . '<p><a href="' . $this->base($site) . '">Voltar às peles</a></p>', Response::HTTP_OK, false, $this->barra($sessao), [[$site->nome, Painel::PREFIXO . '/'], ['Peles', $this->base($site)], [$pele, $url], ['Atualização', null]]);
    }

    private function decidir(SessaoAtiva $sessao, Site $site, string $pele, Request $req, bool $usar): Response
    {
        $rel = $req->request->get('arquivo');
        $pendentes = $this->servicos->peles->peleExiste($pele) ? OrigemDaPele::pendentes($this->servicos->caminhos, $pele) : [];
        if (!is_string($rel) || !in_array($rel, $pendentes, true)) {
            return $this->pendentes($sessao, $site, $pele, $this->erro('Esse arquivo não está esperando decisão.'))->setStatusCode(Response::HTTP_NOT_FOUND);
        }
        $dir = $this->servicos->caminhos->peles() . '/' . $pele;
        $pendente = $dir . '/' . OrigemDaPele::PENDENTES . '/' . $rel;
        if ($usar) {
            $falha = $this->exigirReautenticacao($sessao, $req, 'pele');
            if ($falha !== null) {
                return $this->aplicarFalhaDeReautenticacao($this->pendentes($sessao, $site, $pele, $this->erro($falha['mensagem'])), $falha);
            }
            $conteudo = (string) file_get_contents($pendente);
            if (str_ends_with($rel, '.pbl')) {
                $erro = $this->servicos->peles->validar($pele, $conteudo);
                if ($erro !== null) {
                    return $this->pendentes($sessao, $site, $pele, $this->erro('A versão nova não passou na conferência: ' . $erro['mensagem']))->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
                }
                $this->servicos->peles->gravar($pele, substr($rel, 0, -4), $conteudo, $sessao->usuario->id, 'salvar');
            } elseif (str_starts_with($rel, 'assets/')) {
                $erro = (new ArquivosDePele($this->servicos->caminhos))->gravar($pele, substr($rel, 7), $conteudo);
                if ($erro !== null) {
                    return $this->pendentes($sessao, $site, $pele, $this->erro($erro))->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
                }
            } else {
                file_put_contents($dir . '/' . $rel, $conteudo);
            }
            $this->servicos->auditoria->registrar('pele.atualizacao.usar', 'usuario:' . $sessao->usuario->id, $sessao->usuario->id, null, ['site_id' => $site->id, 'pele' => $pele, 'arquivo' => $rel]);
        }
        @unlink($pendente);
        $falhou = $usar ? ($this->republicar)($pele) : false;

        return new RedirectResponse($this->base($site) . '/' . $pele . '/atualizacao?ok=' . ($usar ? 'usada' : 'mantida') . ($falhou ? '&rep=falhou' : ''), Response::HTTP_SEE_OTHER);
    }

    private function pagina(SessaoAtiva $sessao, Site $site, string $corpo, int $status = Response::HTTP_OK): Response
    {
        return Pagina::resposta('Galeria de peles', $corpo, $status, false, $this->barra($sessao), [[$site->nome, Painel::PREFIXO . '/'], ['Peles', $this->base($site)], ['Galeria', null]]);
    }
}
