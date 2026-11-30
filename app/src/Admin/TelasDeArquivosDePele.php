<?php

declare(strict_types=1);

namespace Pbl\Admin;

use Pbl\Acesso\Csrf;
use Pbl\Acesso\Rede;
use Pbl\Acesso\SessaoAtiva;
use Pbl\Conteudo\Site;
use Pbl\Publicacao\ArquivosDePele;
use Pbl\Publicacao\GerenciadorDePeles;
use Pbl\Publicacao\PacoteDePele;
use Pbl\Servicos;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Arquivos de apoio da pele (CSS, JS, imagens, fontes), cópia, exportação e importação de pacote (ADR 0046). Segue as regras das
 * telas de moldes: só quem administra o site (conferido por `TelasDeSite`), todo POST confere origem e CSRF antes (também lá),
 * toda gravação pede a senha (modo elevado), a auditoria guarda só ids e nomes validados, e a gravação em disco passa pelo
 * `ArquivosDePele`/`PacoteDePele`, que fecham o caminho e o conteúdo.
 */
final class TelasDeArquivosDePele
{
    use AuxiliaresDeTela;

    private readonly GerenciadorDePeles $peles;
    private readonly ArquivosDePele $arquivos;
    private readonly PacoteDePele $pacote;

    public function __construct(
        private readonly Servicos $servicos,
        private readonly Rede $rede,
        private readonly Csrf $csrf,
        private readonly \Closure $republicar,
    ) {
        $this->peles = $servicos->peles;
        $this->arquivos = new ArquivosDePele($servicos->caminhos);
        $this->pacote = new PacoteDePele($servicos->caminhos, $this->peles, $this->arquivos);
    }

    public function tratar(SessaoAtiva $sessao, Site $site, string $tela, string $pele, Request $req): Response
    {
        if ($tela === 'arqImportar') {
            return $this->importar($sessao, $site, $req);
        }
        if (!$this->peles->peleExiste($pele)) {
            return $this->naoEncontrado($sessao, 'Esta pele não existe.', $this->base($site));
        }

        return match ($tela) {
            'arqLista' => $this->lista($sessao, $site, $pele, $this->aviso($req)),
            'arqEnviar' => $this->enviar($sessao, $site, $pele, $req),
            'arqEditar' => $this->editar($sessao, $site, $pele, $req),
            'arqSalvar' => $this->salvar($sessao, $site, $pele, $req),
            'arqApagar' => $this->apagar($sessao, $site, $pele, $req),
            'arqVoltar' => $this->voltar($sessao, $site, $pele, $req),
            'arqCopiar' => $this->copiar($sessao, $site, $pele, $req),
            default => $this->exportar($sessao, $site, $pele),
        };
    }

    private function base(Site $site): string
    {
        return Painel::PREFIXO . '/site/' . $site->id . '/peles';
    }

    private function lista(SessaoAtiva $sessao, Site $site, string $pele, string $aviso, int $status = Response::HTTP_OK): Response
    {
        $url = $this->base($site) . '/' . $pele;
        $linhas = '';
        foreach ($this->arquivos->listar($pele) as $a) {
            $n = $a['nome'];
            $acoes = $a['texto'] ? Pagina::botaoIcone('editar', 'Editar', 'btn-primary bg-gradient', ['href' => $url . '/arquivo?nome=' . rawurlencode($n), 'item' => $n]) : '';
            $acoes .= '<a class="btn btn-sm btn-outline-secondary" href="/_pbl/peles/' . Pagina::h($pele) . '/assets/' . Pagina::h($n) . '" target="_blank" rel="noopener" aria-label="Abrir ' . Pagina::h($n) . '">Abrir</a> '
                . '<form class="d-inline-flex" method="post" action="' . $url . '/arquivoapagar">' . $this->campoCsrf($sessao)
                . '<input type="hidden" name="nome" value="' . Pagina::h($n) . '">' . $this->campoSenha($sessao, 'campo-senha-ap-' . md5($n)) . Pagina::botaoIcone('excluir', 'Apagar', 'btn-danger bg-gradient', ['item' => $n]) . '</form>';
            $linhas .= '<tr><td><code>' . Pagina::h($n) . '</code></td><td class="text-nowrap">' . $this->tamanho($a['bytes']) . '</td><td class="text-end"><div class="pbl-linha-acoes">' . $acoes . '</div></td></tr>';
        }
        $corpo = $aviso
            . '<p><a href="' . $url . '">← Modelos de página desta pele</a></p>'
            . '<div class="table-responsive"><table class="table table-sm table-hover align-middle"><caption class="visually-hidden">Arquivos da pele ' . Pagina::h($pele) . '</caption><thead><tr>'
            . '<th scope="col">Arquivo</th><th scope="col">Tamanho</th><th scope="col"><span class="visually-hidden">Ações</span></th></tr></thead><tbody>'
            . ($linhas === '' ? '<tr><td colspan="3" class="text-body-secondary">Esta pele ainda não tem arquivos de apoio.</td></tr>' : $linhas) . '</tbody></table></div>'
            . '<form method="post" action="' . $url . '/arquivos" enctype="multipart/form-data" class="row g-2 align-items-end mt-3">' . $this->campoCsrf($sessao)
            . '<div class="col-12 col-md-5"><label for="arq-arquivo" class="form-label">Enviar arquivo</label><input id="arq-arquivo" class="form-control" type="file" name="arquivo" required></div>'
            . '<div class="col-12 col-md-4"><label for="arq-destino" class="form-label">Pasta (opcional)</label><input id="arq-destino" class="form-control" name="pasta" maxlength="100" placeholder="ex.: img" autocomplete="off"></div>'
            . '<div class="col-12">' . $this->campoSenha($sessao, 'campo-senha-env') . '</div>'
            . '<div class="col-12"><button type="submit" class="btn btn-primary">Enviar</button></div></form>'
            . '<p class="small text-body-secondary mt-3">Aceita CSS, JS, imagens (png, jpg, gif, webp, svg, ico) e fontes (woff, woff2), até ' . (int) (ArquivosDePele::MAX_BYTES / 1_000_000) . ' MB cada. '
            . 'Nos moldes, use o endereço <code>#pele_url</code> seguido de <code>/assets/nome-do-arquivo</code>.</p>';

        return Pagina::resposta('Arquivos da pele ' . $pele, $corpo, $status, false, $this->barra($sessao), [[$site->nome, Painel::PREFIXO . '/'], ['Peles', $this->base($site)], [$pele, $url], ['Arquivos', null]]);
    }

    private function enviar(SessaoAtiva $sessao, Site $site, string $pele, Request $req): Response
    {
        $falha = $this->exigirReautenticacao($sessao, $req, 'pele');
        if ($falha !== null) {
            return $this->aplicarFalhaDeReautenticacao($this->lista($sessao, $site, $pele, $this->erroHtml($falha['mensagem'])), $falha);
        }
        $enviado = $req->files->get('arquivo');
        if (!$enviado instanceof UploadedFile || !$enviado->isValid()) {
            return $this->lista($sessao, $site, $pele, $this->erroHtml('Escolha um arquivo (o envio não chegou inteiro).'), Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $pasta = trim((string) $req->request->get('pasta', ''), " /\t");
        $nome = ($pasta === '' ? '' : $pasta . '/') . basename(str_replace('\\', '/', $enviado->getClientOriginalName()));
        $tamanho = $enviado->getSize();
        if ($tamanho === false || $tamanho > ArquivosDePele::MAX_BYTES) {
            return $this->lista($sessao, $site, $pele, $this->erroHtml('O arquivo passa de ' . (int) (ArquivosDePele::MAX_BYTES / 1_000_000) . ' MB.'), Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $erro = $this->arquivos->gravar($pele, $nome, (string) file_get_contents($enviado->getPathname()));
        if ($erro !== null) {
            return $this->lista($sessao, $site, $pele, $this->erroHtml($erro), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->concluir($sessao, $site, $pele, 'arquivo.enviar', $nome, 'enviado', $this->base($site) . '/' . $pele . '/arquivos');
    }

    private function editar(SessaoAtiva $sessao, Site $site, string $pele, Request $req): Response
    {
        $nome = $req->query->all()['nome'] ?? null;
        $texto = is_string($nome) && ArquivosDePele::ehTexto($nome) ? $this->arquivos->ler($pele, $nome) : null;
        if (!is_string($nome) || $texto === null) {
            return $this->naoEncontrado($sessao, 'Este arquivo não existe ou não é de texto.', $this->base($site) . '/' . $pele . '/arquivos');
        }

        return $this->formulario($sessao, $site, $pele, $nome, $texto, hash('sha256', $texto), $this->aviso($req));
    }

    private function formulario(SessaoAtiva $sessao, Site $site, string $pele, string $nome, string $texto, string $base, string $aviso = '', int $status = Response::HTTP_OK): Response
    {
        $url = $this->base($site) . '/' . $pele;
        $anterior = false;
        foreach ($this->arquivos->listar($pele) as $a) {
            $anterior = $anterior || ($a['nome'] === $nome && $a['anterior']);
        }
        $corpo = $aviso
            . '<form method="post" action="' . $url . '/arquivo">' . $this->campoCsrf($sessao)
            . '<input type="hidden" name="nome" value="' . Pagina::h($nome) . '"><input type="hidden" name="base" value="' . Pagina::h($base) . '">'
            . '<div class="mb-3"><label for="arq-texto" class="form-label">Conteúdo de <code>' . Pagina::h($nome) . '</code></label>'
            . '<textarea id="arq-texto" class="form-control font-monospace" name="conteudo" rows="24" spellcheck="false" wrap="off" maxlength="' . ArquivosDePele::MAX_BYTES_TEXTO . '">' . Pagina::h($texto) . '</textarea></div>'
            . $this->campoSenha($sessao, 'campo-senha-arq')
            . '<button type="submit" class="btn btn-primary">Salvar e publicar</button> <a class="btn btn-link" href="' . $url . '/arquivos">Voltar aos arquivos</a></form>'
            . ($anterior ? '<form method="post" action="' . $url . '/arquivovoltar" class="mt-3">' . $this->campoCsrf($sessao) . '<input type="hidden" name="nome" value="' . Pagina::h($nome) . '">'
                . $this->campoSenha($sessao, 'campo-senha-arq-v') . '<button type="submit" class="btn btn-outline-secondary">Trocar pela versão anterior</button>'
                . '<span class="small text-body-secondary ms-2">Guardamos a versão de antes da última gravação; trocar de novo volta para esta.</span></form>' : '');

        return Pagina::resposta($nome, $corpo, $status, false, $this->barra($sessao), [[$site->nome, Painel::PREFIXO . '/'], ['Peles', $this->base($site)], [$pele, $url], ['Arquivos', $url . '/arquivos'], [$nome, null]]);
    }

    private function salvar(SessaoAtiva $sessao, Site $site, string $pele, Request $req): Response
    {
        $nome = $req->request->get('nome');
        $conteudo = $req->request->get('conteudo');
        $base = $req->request->get('base');
        $atual = is_string($nome) && ArquivosDePele::ehTexto($nome) ? $this->arquivos->ler($pele, $nome) : null;
        if (!is_string($conteudo) || !is_string($base) || $atual === null) {
            return $this->naoEncontrado($sessao, 'Este arquivo não existe ou não é de texto.', $this->base($site) . '/' . $pele . '/arquivos');
        }
        $conteudo = str_replace(["\r\n", "\r"], "\n", $conteudo);
        if (!hash_equals(hash('sha256', $atual), $base)) {
            return $this->formulario($sessao, $site, $pele, $nome, $conteudo, hash('sha256', $atual), $this->erroHtml('Outra pessoa alterou este arquivo enquanto você editava. Nada foi salvo; o texto abaixo é o seu.'), Response::HTTP_CONFLICT);
        }
        $falha = $this->exigirReautenticacao($sessao, $req, 'pele');
        if ($falha !== null) {
            return $this->aplicarFalhaDeReautenticacao($this->formulario($sessao, $site, $pele, $nome, $conteudo, $base, $this->erroHtml($falha['mensagem'])), $falha);
        }
        if ($conteudo === $atual) {
            return new RedirectResponse($this->base($site) . '/' . $pele . '/arquivos?ok=nada', Response::HTTP_SEE_OTHER);
        }
        $erro = $this->arquivos->gravar($pele, $nome, $conteudo);
        if ($erro !== null) {
            return $this->formulario($sessao, $site, $pele, $nome, $conteudo, $base, $this->erroHtml($erro), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->concluir($sessao, $site, $pele, 'arquivo.salvar', $nome, 'salvo', $this->base($site) . '/' . $pele . '/arquivos');
    }

    private function apagar(SessaoAtiva $sessao, Site $site, string $pele, Request $req): Response
    {
        $nome = $req->request->get('nome');
        if (!is_string($nome) || $this->arquivos->ler($pele, $nome) === null) {
            return $this->naoEncontrado($sessao, 'Este arquivo não existe.', $this->base($site) . '/' . $pele . '/arquivos');
        }
        $falha = $this->exigirReautenticacao($sessao, $req, 'pele');
        if ($falha !== null) {
            return $this->aplicarFalhaDeReautenticacao($this->lista($sessao, $site, $pele, $this->erroHtml($falha['mensagem'])), $falha);
        }
        if (!$this->arquivos->apagar($pele, $nome)) {
            return $this->lista($sessao, $site, $pele, $this->erroHtml('Não foi possível apagar o arquivo.'), Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return $this->concluir($sessao, $site, $pele, 'arquivo.apagar', $nome, 'apagado', $this->base($site) . '/' . $pele . '/arquivos');
    }

    private function voltar(SessaoAtiva $sessao, Site $site, string $pele, Request $req): Response
    {
        $nome = $req->request->get('nome');
        if (!is_string($nome) || !ArquivosDePele::ehTexto($nome) || $this->arquivos->ler($pele, $nome) === null) {
            return $this->naoEncontrado($sessao, 'Este arquivo não existe ou não é de texto.', $this->base($site) . '/' . $pele . '/arquivos');
        }
        $falha = $this->exigirReautenticacao($sessao, $req, 'pele');
        if ($falha !== null) {
            return $this->aplicarFalhaDeReautenticacao($this->lista($sessao, $site, $pele, $this->erroHtml($falha['mensagem'])), $falha);
        }
        if (!$this->arquivos->voltarAoAnterior($pele, $nome)) {
            return $this->lista($sessao, $site, $pele, $this->erroHtml('Não há versão anterior deste arquivo.'), Response::HTTP_CONFLICT);
        }

        return $this->concluir($sessao, $site, $pele, 'arquivo.voltar', $nome, 'salvo', $this->base($site) . '/' . $pele . '/arquivos');
    }

    private function copiar(SessaoAtiva $sessao, Site $site, string $pele, Request $req): Response
    {
        $novo = trim((string) $req->request->get('novo', ''));
        $falha = $this->exigirReautenticacao($sessao, $req, 'pele');
        if ($falha !== null) {
            return $this->aplicarFalhaDeReautenticacao($this->listaGeral($sessao, $site, $this->erroHtml($falha['mensagem'])), $falha);
        }
        $erro = $this->pacote->copiar($pele, $novo);
        if ($erro !== null) {
            return $this->listaGeral($sessao, $site, $this->erroHtml($erro), Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->servicos->auditoria->registrar('pele.copiar', 'usuario:' . $sessao->usuario->id, $sessao->usuario->id, null, ['site_id' => $site->id, 'pele' => $pele, 'nova' => $novo]);

        return new RedirectResponse($this->base($site) . '/' . $novo . '?ok=copiada', Response::HTTP_SEE_OTHER);
    }

    private function exportar(SessaoAtiva $sessao, Site $site, string $pele): Response
    {
        $zip = $this->pacote->exportar($pele);
        if ($zip === null) {
            return $this->naoEncontrado($sessao, 'Não foi possível montar o pacote desta pele (falta a extensão zip do PHP?).', $this->base($site) . '/' . $pele);
        }
        $this->servicos->auditoria->registrar('pele.exportar', 'usuario:' . $sessao->usuario->id, $sessao->usuario->id, null, ['site_id' => $site->id, 'pele' => $pele]);
        $r = new BinaryFileResponse($zip);
        $r->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'pele-' . $pele . '.zip');
        $r->headers->set('Content-Type', 'application/zip');
        $r->headers->set('X-Content-Type-Options', 'nosniff');
        $r->headers->set('Cache-Control', 'private, no-store');
        $r->deleteFileAfterSend(true);

        return $r;
    }

    private function importar(SessaoAtiva $sessao, Site $site, Request $req): Response
    {
        $falha = $this->exigirReautenticacao($sessao, $req, 'pele');
        if ($falha !== null) {
            return $this->aplicarFalhaDeReautenticacao($this->listaGeral($sessao, $site, $this->erroHtml($falha['mensagem'])), $falha);
        }
        $enviado = $req->files->get('pacote');
        if (!$enviado instanceof UploadedFile || !$enviado->isValid()) {
            return $this->listaGeral($sessao, $site, $this->erroHtml('Escolha o arquivo .zip da pele.'), Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        [$nome, $mensagens] = $this->pacote->importar($enviado->getPathname(), trim((string) $req->request->get('nome', '')));
        if ($nome === null) {
            return $this->listaGeral($sessao, $site, '<div class="alert alert-danger" role="alert"><p class="mb-1">O pacote não foi importado:</p><ul class="mb-0"><li>'
                . implode('</li><li>', array_map(Pagina::h(...), array_slice($mensagens, 0, 15))) . '</li></ul></div>', Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->servicos->auditoria->registrar('pele.importar', 'usuario:' . $sessao->usuario->id, $sessao->usuario->id, null, ['site_id' => $site->id, 'pele' => $nome]);

        return new RedirectResponse($this->base($site) . '/' . $nome . '?ok=importada', Response::HTTP_SEE_OTHER);
    }

    /** A lista de peles (onde moram "copiar" e "importar") com um aviso, para os erros que não são de uma pele só. */
    private function listaGeral(SessaoAtiva $sessao, Site $site, string $aviso, int $status = Response::HTTP_OK): Response
    {
        $r = Pagina::resposta('Peles de ' . $site->nome, $aviso . '<p><a href="' . $this->base($site) . '">Voltar às peles</a></p>', $status, false, $this->barra($sessao), [[$site->nome, Painel::PREFIXO . '/'], ['Peles', $this->base($site)], ['Erro', null]]);

        return $r;
    }

    private function concluir(SessaoAtiva $sessao, Site $site, string $pele, string $acao, string $nome, string $ok, string $destino): Response
    {
        $this->servicos->auditoria->registrar('pele.' . $acao, 'usuario:' . $sessao->usuario->id, $sessao->usuario->id, null, ['site_id' => $site->id, 'pele' => $pele, 'arquivo' => $nome]);
        $falhou = ($this->republicar)($pele);

        return new RedirectResponse($destino . '?ok=' . $ok . ($falhou ? '&rep=falhou' : ''), Response::HTTP_SEE_OTHER);
    }

    private function aviso(Request $req): string
    {
        $q = $req->query->all();
        $ok = match ($q['ok'] ?? null) {
            'enviado' => 'Arquivo enviado.', 'salvo' => 'Arquivo salvo e publicado.', 'apagado' => 'Arquivo apagado.', 'nada' => 'Nada mudou.', default => '',
        };
        $html = $ok === '' ? '' : '<div class="alert alert-success" role="status">' . $ok . '</div>';
        if (($q['rep'] ?? null) === 'falhou') {
            $html .= '<div class="alert alert-warning" role="status">A alteração foi salva, mas as páginas não puderam ser republicadas agora. Publique o site de novo (<code>bin/pbl publicar</code>).</div>';
        }

        return $html;
    }

    private function erroHtml(string $mensagem): string
    {
        return '<div class="alert alert-danger" role="alert">' . Pagina::h($mensagem) . '</div>';
    }

    private function tamanho(int $bytes): string
    {
        return $bytes < 1024 ? $bytes . ' B' : ($bytes < 1_048_576 ? number_format($bytes / 1024, 1, ',', '.') . ' KB' : number_format($bytes / 1_048_576, 1, ',', '.') . ' MB');
    }

    private function naoEncontrado(SessaoAtiva $sessao, string $mensagem, string $voltar): Response
    {
        return Pagina::resposta('Não encontrado', '<div class="alert alert-warning" role="alert">' . Pagina::h($mensagem) . '</div><p><a href="' . Pagina::h($voltar) . '">Voltar</a></p>', Response::HTTP_NOT_FOUND, false, $this->barra($sessao));
    }
}
