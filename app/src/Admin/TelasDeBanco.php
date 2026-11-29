<?php

declare(strict_types=1);

namespace Pbl\Admin;

use Doctrine\DBAL\Connection;
use Pbl\Acesso\Csrf;
use Pbl\Acesso\Rede;
use Pbl\Acesso\SessaoAtiva;
use Pbl\Banco\CarregadorDeConfigBanco;
use Pbl\Banco\ConfigBanco;
use Pbl\Banco\Conexao;
use Pbl\Banco\Migrador;
use Pbl\Banco\PreVoo;
use Pbl\Servicos;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tela "Banco de dados" (ADR 0028, e2): qual banco o site usa (SQLite, MySQL, MariaDB ou PostgreSQL), onde ele está, em que versão do
 * esquema e o resultado do pré-voo. Só leitura, sem senha na tela. A conferência completa (que cria e apaga uma tabela de teste) só
 * roda no botão "Verificar agora". Só o administrador geral; todo POST confere origem e CSRF antes de qualquer outra coisa.
 */
final class TelasDeBanco
{
    use AuxiliaresDeTela;

    public function __construct(
        private readonly Servicos $servicos,
        private readonly Rede $rede,
        private readonly Csrf $csrf,
    ) {
    }

    /** @return string|null `ver` ou `verificar`; null = o `Painel` responde 404 */
    public static function rota(string $prefixo, string $caminho, string $metodo): ?string
    {
        return match (true) {
            $caminho === $prefixo . '/banco' && $metodo === 'GET' => 'ver',
            $caminho === $prefixo . '/banco/verificar' && $metodo === 'POST' => 'verificar',
            default => null,
        };
    }

    public function tratar(SessaoAtiva $sessao, string $tela, Request $requisicao): Response
    {
        $post = $requisicao->getMethod() === 'POST';
        if ($post && !$this->postConfere($sessao, $requisicao)) {
            return $this->recusado();
        }
        $u = $sessao->usuario;
        if (!$this->servicos->permissoes->podeAdministrarContas($u)) {
            if ($post) {
                $this->servicos->auditoria->registrar('banco.negado', 'usuario:' . $u->id, $u->id);
            }

            return Pagina::resposta('Sem acesso', '<div class="alert alert-warning" role="alert">Só administradores veem o banco de dados.</div>', Response::HTTP_FORBIDDEN, false, $this->barra($sessao));
        }
        if ($tela === 'verificar') {
            $this->servicos->auditoria->registrar('banco.verificar', 'usuario:' . $u->id, $u->id);

            return $this->pagina($sessao, true);
        }

        return $this->pagina($sessao, false);
    }

    private function pagina(SessaoAtiva $sessao, bool $completo): Response
    {
        $config = (new CarregadorDeConfigBanco($this->servicos->caminhos))->carregar();
        $c = $this->servicos->conexao();
        $itens = PreVoo::verificar($config, $completo);
        $ok = PreVoo::tudoCerto($itens);
        $migrador = new Migrador($c);
        $esperada = $migrador->ultimaVersao();
        $atual = $migrador->versaoAtual();
        $emDia = $atual === $esperada;

        $estado = !$ok
            ? Pagina::cartaoDeEstado('erro', 'O banco tem um problema', Pagina::h((string) PreVoo::primeiroProblema($itens)))
            : (!$emDia
                ? Pagina::cartaoDeEstado('atencao', 'O esquema do banco está desatualizado', 'Está na versão ' . $atual . ' e o código espera a ' . $esperada . '. Rode <code>bin/pbl migrar</code> ou atualize pelo painel.')
                : Pagina::cartaoDeEstado('ok', 'Banco em dia', 'Conexão certa e esquema na versão ' . $atual . '.'));

        $linhas = [
            ['Banco', Pagina::h(PreVoo::nomeDoBanco($c))],
            ['Onde está', $config->ehSqlite() ? 'Arquivo <code>dados/' . Pagina::h(basename($config->nome)) . '</code>' : '<code>' . Pagina::h($config->host . ':' . $config->porta) . '</code>'],
            ['Nome do banco', $config->ehSqlite() ? '—' : '<code>' . Pagina::h($config->nome) . '</code>'],
            ['Usuário', $config->ehSqlite() ? '—' : '<code>' . Pagina::h($config->usuario) . '</code>'],
            ['Esquema do Publicare', 'versão ' . $atual . ' de ' . $esperada],
            ['Tabelas', (string) count($c->createSchemaManager()->listTableNames())],
        ];
        $tabela = '<div class="table-responsive"><table class="table align-middle"><caption class="visually-hidden">Banco em uso</caption><tbody>';
        foreach ($linhas as [$rotulo, $valor]) {
            $tabela .= '<tr><th scope="row">' . Pagina::h($rotulo) . '</th><td>' . $valor . '</td></tr>';
        }
        $tabela .= '</tbody></table></div>';

        $lista = '<ul class="list-unstyled">';
        foreach ($itens as $i) {
            $marca = $i['ok'] ? '<span class="badge text-bg-success">certo</span>' : ($i['obrigatorio'] ? '<span class="badge text-bg-danger">corrigir</span>' : '<span class="badge text-bg-warning">aviso</span>');
            $lista .= '<li class="mb-2">' . $marca . ' <strong>' . Pagina::h($i['item']) . '</strong>: ' . Pagina::h($i['detalhe']) . '</li>';
        }
        $lista .= '</ul>';
        $botao = '<form method="post" action="' . Painel::PREFIXO . '/banco/verificar">' . $this->campoCsrf($sessao)
            . '<button type="submit" class="btn btn-primary">Verificar agora</button> <span class="small text-body-secondary">Cria e apaga uma tabela de teste para conferir as permissões.</span></form>';

        $corpo = $estado . $tabela
            . '<h2 class="h5" id="titulo-conferencia">Conferência</h2>' . $lista . ($completo ? '' : '<p class="small text-body-secondary">A conferência de permissões só roda no botão abaixo.</p>') . $botao
            . '<p class="mt-4 small text-body-secondary">Para passar o site para outro banco, use <code>bin/pbl banco-trocar</code> (veja o <a href="https://manual.publicare.org/" target="_blank" rel="noopener noreferrer">manual<span class="visually-hidden"> (abre em nova aba)</span></a>).</p>';

        return Pagina::resposta('Banco de dados', $corpo, Response::HTTP_OK, false, $this->barra($sessao), [['Início', Painel::PREFIXO . '/'], ['Banco de dados', null]], 'O banco que guarda o conteúdo do site.');
    }
}
