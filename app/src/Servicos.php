<?php

declare(strict_types=1);

namespace Pbl;

use Doctrine\DBAL\Connection;
use Pbl\Acesso\Auditoria;
use Pbl\Arquivos\ArmazenamentoDeArquivos;
use Pbl\Arquivos\ArquivoRepositorio;
use Pbl\Arquivos\ServicoDeMiniaturas;
use Pbl\Arquivos\ServicoDeUpload;
use Pbl\Acesso\Csrf;
use Pbl\Acesso\LimiteDeEnvios;
use Pbl\Acesso\LimiteDeTentativas;
use Pbl\Acesso\ModoElevado;
use Pbl\Acesso\Segredo;
use Pbl\Acesso\SessaoRepositorio;
use Pbl\Acesso\Permissoes;
use Pbl\Acesso\UsuarioRepositorio;
use Pbl\Banco\CarregadorDeConfigBanco;
use Pbl\Banco\Conexao;
use Pbl\Consulta\MotorDeConsulta;
use Pbl\Conteudo\ClasseRepositorio;
use Pbl\Conteudo\ConfigDoSiteRepositorio;
use Pbl\Conteudo\DominioRepositorio;
use Pbl\Conteudo\FluxoDeRevisao;
use Pbl\Conteudo\ObjetoRepositorio;
use Pbl\Conteudo\Servico\ServicoDeConteudo;
use Pbl\Conteudo\Servico\SincronizadorDePaginas;
use Pbl\Conteudo\Servico\ValidadorDeCampos;
use Pbl\Conteudo\Pilha;
use Pbl\Conteudo\RedirecionamentoRepositorio;
use Pbl\Conteudo\SiteRepositorio;
use Pbl\Conteudo\TagRepositorio;
use Pbl\Formularios\FormularioParaMolde;
use Pbl\Formularios\FormularioRepositorio;
use Pbl\Linguagem\Compilador;
use Pbl\Publicacao\Aparencia;
use Pbl\Publicacao\EnderecoDoSite;
use Pbl\Publicacao\Feeds;
use Pbl\Publicacao\FonteRepositorio;
use Pbl\Publicacao\MenuDoSite;
use Pbl\Publicacao\GerenciadorDePeles;
use Pbl\Publicacao\FilaDeRepublicacao;
use Pbl\Publicacao\Publicador;
use Pbl\Publicacao\Renderizador;

/** Monta os serviços a partir do banco instalado. Sem container: o grafo ainda é pequeno. */
final class Servicos
{
    public readonly ClasseRepositorio $classes;
    public readonly ObjetoRepositorio $objetos;
    public readonly TagRepositorio $tags;
    public readonly SiteRepositorio $sites;
    public readonly ConfigDoSiteRepositorio $configs;
    public readonly MotorDeConsulta $motor;
    public readonly DominioRepositorio $dominios;
    public readonly RedirecionamentoRepositorio $redirecionamentos;
    public readonly Auditoria $auditoria;
    public readonly UsuarioRepositorio $usuarios;
    public readonly Permissoes $permissoes;
    public readonly Publicador $publicador;
    /** Fila de republicação em lotes, retomável (ADR 0023): painel, `bin/pbl publicar` e cron usam a mesma. */
    public readonly FilaDeRepublicacao $republicacao;
    /** Renderiza um objeto sem publicar (fase 5j): a pré-visualização isolada de rascunho e as páginas dinâmicas (fase 5l) o usam diretamente. */
    public readonly Renderizador $renderizador;
    public readonly MenuDoSite $menu;
    public readonly EnderecoDoSite $enderecos;
    public readonly GerenciadorDePeles $peles;
    public readonly Aparencia $aparencia;
    public readonly FormularioRepositorio $formularios;
    public readonly ArquivoRepositorio $arquivos;
    /** Fluxo de revisão (fase 6): enviar, retirar, aprovar, devolver e a fila de quem revisa. */
    public readonly FluxoDeRevisao $revisao;
    /** A pilha de copiar/recortar/colar de cada conta (fase 5r). */
    public readonly Pilha $pilha;

    /** Edição de conteúdo sem HTTP, compartilhada por painel e CLI (ADR 0030). */
    public readonly ServicoDeConteudo $conteudo;
    public readonly SincronizadorDePaginas $paginas;
    public readonly ValidadorDeCampos $validador;

    private ?string $segredo = null;

    /** @param string|null $canal origem das ações na auditoria (`cli`); null = painel (ADR 0032) */
    public function __construct(public readonly Caminhos $caminhos, private readonly Connection $conexao, ?string $canal = null)
    {
        $this->classes = new ClasseRepositorio($conexao);
        $this->auditoria = new Auditoria($conexao, $canal);
        $this->objetos = new ObjetoRepositorio($conexao, $this->auditoria);
        $this->tags = new TagRepositorio($conexao);
        $this->arquivos = new ArquivoRepositorio($conexao);
        $this->pilha = new Pilha($conexao);
        $this->sites = new SiteRepositorio($conexao);
        $this->motor = new MotorDeConsulta($conexao, $this->objetos);
        $this->dominios = new DominioRepositorio($conexao);
        $this->redirecionamentos = new RedirecionamentoRepositorio($conexao);
        $this->usuarios = new UsuarioRepositorio($conexao, $this->auditoria);
        $this->permissoes = new Permissoes($conexao);
        $this->revisao = new FluxoDeRevisao($conexao, $this->objetos, $this->permissoes, $this->auditoria, $this->usuarios);
        $this->formularios = new FormularioRepositorio($this->objetos, $this->classes);
        $this->configs = new ConfigDoSiteRepositorio($conexao, $this->arquivos);
        $this->menu = new MenuDoSite($conexao, $caminhos, $this->auditoria, (int) (getenv('PBL_MENU_PROFUNDIDADE') ?: MenuDoSite::PROFUNDIDADE_PADRAO), $this->configs);
        $this->enderecos = new EnderecoDoSite($this->dominios, EnderecoDoSite::esquemaDoAmbiente());
        $fonte = new FonteRepositorio($this->objetos, $this->classes, $this->motor, new FormularioParaMolde($this->formularios, fn (): Csrf => $this->csrf()), $this->sites, $this->arquivos, $this->menu, $this->configs, $this->enderecos, $this->tags);
        $this->renderizador = $renderizador = new Renderizador($caminhos, $fonte, $this->classes, new Compilador($caminhos->cachePbl()), $this->aparencia = new Aparencia($caminhos, $conexao), $feeds = new Feeds($this->objetos, $this->configs, $this->enderecos, $this->arquivos));
        $this->publicador = new Publicador($caminhos, $this->objetos, $renderizador, $this->menu, $feeds);
        $this->republicacao = new FilaDeRepublicacao($caminhos, $this->publicador, $this->objetos);
        $this->peles = new GerenciadorDePeles($caminhos, $conexao);
        $this->paginas = new SincronizadorDePaginas($this->objetos, $this->sites, $this->publicador, $this->tags);
        $this->validador = new ValidadorDeCampos($this->objetos, $this->classes, $this->permissoes);
        $this->conteudo = new ServicoDeConteudo($this->objetos, $this->classes, $this->tags, $this->permissoes, $this->revisao, $this->motor, $this->auditoria, $this->paginas, $this->validador, $this->republicacao, fn (): ServicoDeUpload => $this->uploads());
    }

    /** Segredo do site (criado na primeira vez se ainda não existir). Lido só quando preciso, para a área pública não depender dele. */
    public function segredo(): string
    {
        return $this->segredo ??= Segredo::obter($this->caminhos);
    }

    public function sessoes(?\Closure $relogio = null): SessaoRepositorio
    {
        return new SessaoRepositorio($this->conexao, $this->usuarios, $relogio);
    }

    public function csrf(?\Closure $relogio = null): Csrf
    {
        return new Csrf($this->segredo(), $relogio);
    }

    public function dadosDeConta(): \Pbl\Privacidade\DadosDeConta
    {
        return new \Pbl\Privacidade\DadosDeConta($this->conexao, $this->auditoria, $this->limiteDeTentativas());
    }

    public function limiteDeTentativas(?\Closure $relogio = null): LimiteDeTentativas
    {
        return new LimiteDeTentativas($this->conexao, $this->segredo(), $relogio);
    }

    public function limiteDeEnvios(?\Closure $relogio = null): LimiteDeEnvios
    {
        return new LimiteDeEnvios($this->conexao, $this->segredo(), $relogio);
    }

    /** "Modo elevado" do painel (ADR 0011/0012, fase 5h): confirmação de senha para ações sensíveis. */
    public function modoElevado(?\Closure $relogio = null): ModoElevado
    {
        return new ModoElevado($this->conexao, $this->usuarios, $this->limiteDeTentativas($relogio), $this->auditoria, $relogio);
    }

    public function configDeEmail(): \Pbl\Email\ConfigDeEmailRepositorio
    {
        return new \Pbl\Email\ConfigDeEmailRepositorio($this->caminhos->config() . '/email.json', $this->segredo());
    }

    public function transporteDeEmail(): \Pbl\Email\Transporte
    {
        return \Pbl\Email\FabricaDeTransporte::criar($this->configDeEmail()->carregar(), $this->caminhos->dados() . '/email/caixa');
    }

    /** E-mails de conta; os links usam o domínio principal do site 1 (nunca o Host da requisição). */
    public function emailsDeConta(): \Pbl\Acesso\EmailsDeConta
    {
        return new \Pbl\Acesso\EmailsDeConta($this->transporteDeEmail(), $this->enderecos->base(1));
    }

    public function tokensDeConta(?\Closure $relogio = null): \Pbl\Acesso\TokenDeConta
    {
        return new \Pbl\Acesso\TokenDeConta($this->conexao, $relogio);
    }

    public function recuperacao(?\Closure $relogio = null): \Pbl\Acesso\RecuperacaoDeAcesso
    {
        return new \Pbl\Acesso\RecuperacaoDeAcesso(
            $this->usuarios, $this->tokensDeConta($relogio), new \Pbl\Acesso\LimiteDeRecuperacao($this->conexao, $this->segredo(), $relogio),
            $this->emailsDeConta(), $this->auditoria, $this->caminhos->dados() . '/email/fila',
        );
    }

    public function convites(?\Closure $relogio = null): \Pbl\Acesso\ConviteDeUsuario
    {
        return new \Pbl\Acesso\ConviteDeUsuario($this->usuarios, $this->tokensDeConta($relogio), $this->emailsDeConta(), $this->auditoria);
    }

    /** A conexão, para o que ainda não tem repositório próprio (hoje só `bin/pbl limpar-uploads`, que varre `objeto`/`objeto_versao` direto). */
    public function conexao(): Connection
    {
        return $this->conexao;
    }

    public function uploads(): ServicoDeUpload
    {
        return new ServicoDeUpload(new ArmazenamentoDeArquivos($this->caminhos), $this->arquivos);
    }

    public function miniaturas(): ServicoDeMiniaturas
    {
        return new ServicoDeMiniaturas($this->caminhos, new ArmazenamentoDeArquivos($this->caminhos));
    }

    public static function doBancoInstalado(Caminhos $caminhos, ?string $canal = null): self
    {
        $config = (new CarregadorDeConfigBanco($caminhos))->carregar();
        if ($config->ehSqlite() && !is_file($config->nome)) {
            throw new \RuntimeException('PBL4 não está instalado. Rode: bin/pbl instalar');
        }

        $conexao = Conexao::abrir($config);
        // Banco de servidor vazio (sem a tabela de versão) = ainda não instalado, como o arquivo SQLite que não existe. Com a trava de
        // instalação no disco a pergunta nem é feita (uma consulta a menos em cada requisição).
        if (!$config->ehSqlite() && !is_file($caminhos->config() . '/instalado.lock') && !$conexao->createSchemaManager()->tablesExist(['schema_versao'])) {
            throw new \RuntimeException('PBL4 não está instalado. Rode: bin/pbl instalar');
        }

        return new self($caminhos, $conexao, $canal);
    }
}
