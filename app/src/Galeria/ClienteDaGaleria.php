<?php

declare(strict_types=1);

namespace Pbl\Galeria;

use Pbl\Atualizacao\Assinatura;
use Pbl\Atualizacao\Baixador;
use Pbl\Atualizacao\BaixadorHttps;
use Pbl\Atualizacao\ChavesLocais;
use Pbl\Atualizacao\Chaves;
use Pbl\Atualizacao\Configuracao;
use Pbl\Atualizacao\ErroDeAtualizacao;
use Pbl\Caminhos;
use Pbl\Publicacao\ArquivosDePele;
use Pbl\Publicacao\GerenciadorDePeles;
use Pbl\Publicacao\OrigemDaPele;
use Pbl\Publicacao\PacoteDePele;
use Pbl\Versao;

/**
 * A galeria de peles vista da instalação (ADR 0048): baixa o `catalogo.json` e a assinatura (`.sig`, a mesma chave de uso que assina
 * as atualizações, com a troca/revogação por manifesto da recuperação), só aceita o catálogo se a assinatura confere e instala uma
 * pele conferindo tamanho e SHA-256 do pacote contra o catálogo assinado. Quem instala é o `PacoteDePele` (mesma validação do
 * pacote por arquivo: lido sem extrair, moldes compilados, nunca sobrescreve pele existente), então a pele da galeria entra como
 * qualquer outra, só que com origem verificada.
 */
final class ClienteDaGaleria
{
    /** Só os testes: troca o baixador HTTPS por um falso. */
    public static ?\Closure $baixadorParaTestes = null;

    /** @var list<string>|null só os testes: as chaves públicas em que se confia no lugar das da instalação */
    public static ?array $chavesParaTestes = null;

    /** O cliente de produção: baixador HTTPS e as chaves da instalação. */
    public static function padrao(Caminhos $caminhos, GerenciadorDePeles $peles): self
    {
        $pacote = new PacoteDePele($caminhos, $peles, new ArquivosDePele($caminhos));
        $baixador = self::$baixadorParaTestes !== null ? (self::$baixadorParaTestes)() : new BaixadorHttps('PBL4/' . Versao::ATUAL);

        return new self($caminhos, $baixador, $pacote, self::$chavesParaTestes, $peles);
    }

    /**
     * @param list<string>|null $chaves chaves em que se confia (padrão: as da instalação); os testes passam as suas
     */
    public function __construct(
        private readonly Caminhos $caminhos,
        private readonly Baixador $baixador,
        private readonly PacoteDePele $pacote,
        private readonly ?array $chaves = null,
        private readonly ?GerenciadorDePeles $peles = null,
    ) {
    }

    /** Endereço da pasta da galeria (termina em `/`), ou null se as consultas estão desligadas ou sem endereço. */
    public static function base(Caminhos $caminhos): ?string
    {
        $c = Configuracao::ler($caminhos);
        if (!$c->verificar) {
            return null;
        }
        $url = $c->url !== '' ? $c->url : Configuracao::URL_ESTAVEL;
        if (!str_starts_with($url, 'https://') || preg_match('#^(https://[^/?\#]+(?:/[^?\#]*)?)/[^/?\#]*$#', $url, $m) !== 1) {
            return null;
        }

        return $m[1] . '/galeria/';
    }

    /** @throws ErroDeAtualizacao se a galeria não está disponível ou a assinatura não confere */
    public function catalogo(): Catalogo
    {
        $base = self::base($this->caminhos);
        if ($base === null) {
            throw new ErroDeAtualizacao('A galeria está desligada nesta instalação (a consulta ao servidor de atualizações está desligada ou sem endereço https).');
        }
        $confiaveis = $this->confiaveis();
        if ($confiaveis === []) {
            throw new ErroDeAtualizacao('Esta instalação não tem chave de assinatura embutida: não é possível confiar na galeria.');
        }
        $texto = $this->baixador->obter($base . 'catalogo.json', 262144);
        $assinatura = $this->baixador->obter($base . 'catalogo.json.sig', 4096);
        if (!Assinatura::verificar($texto, $assinatura, $confiaveis)) {
            throw new ErroDeAtualizacao('A assinatura do catálogo da galeria não confere: o catálogo foi recusado.');
        }
        try {
            return Catalogo::analisar($texto);
        } catch (\InvalidArgumentException $e) {
            throw new ErroDeAtualizacao($e->getMessage());
        }
    }

    /**
     * Instala a pele `$id` do catálogo com o nome `$nome` (vazio = o id). Devolve [nome criado, avisos] ou [null, erros].
     *
     * @return array{0: ?string, 1: list<string>}
     */
    public function instalar(Catalogo $catalogo, string $id, string $nome = ''): array
    {
        $e = $catalogo->porId($id);
        $base = self::base($this->caminhos);
        if ($e === null || $base === null) {
            return [null, ['Esta pele não está na galeria.']];
        }
        $tmp = $this->baixar($base, $e, $erro);
        if ($tmp === null) {
            return [null, [(string) $erro]];
        }
        try {
            [$criada, $avisos] = $this->pacote->importar($tmp, $nome !== '' ? $nome : $id);
            if ($criada !== null) {
                // Veio da galeria assinada: o aviso de "pacote sem assinatura" não vale.
                $avisos = array_values(array_filter($avisos, static fn (string $a): bool => !str_starts_with($a, 'Pacote sem assinatura')));
                (new OrigemDaPele('galeria', $id, $e['versao'], OrigemDaPele::hashesDe($this->caminhos->peles() . '/' . $criada)))->gravar($this->caminhos, $criada);
            }

            return [$criada, $avisos];
        } finally {
            @unlink($tmp);
        }
    }

    /** A pele instalada tem versão mais nova no catálogo? Devolve a versão nova, ou null. */
    public function novaVersao(Catalogo $catalogo, string $pele): ?string
    {
        $o = OrigemDaPele::ler($this->caminhos, $pele);
        $e = $o === null || $o->origem !== 'galeria' ? null : $catalogo->porId($o->id);

        return $e !== null && version_compare(self::normalizar($e['versao']), self::normalizar($o->versao), '>') ? $e['versao'] : null;
    }

    /**
     * Atualiza a pele instalada para a versão do catálogo (ADR 0049). Arquivo igual ao que veio é trocado (o antigo fica guardado:
     * modelos no histórico, o resto em `.anterior/`); arquivo que a administração alterou **não** é tocado, e a versão nova dele
     * espera em `.atualizacao/` para a pessoa escolher. Devolve [resumo, erros]; o resumo traz trocados, novos, removidos e
     * `mantidos` (arquivos alterados com versão nova esperando).
     *
     * @return array{0: ?array{versao: string, trocados: int, novos: int, removidos: int, mantidos: list<string>}, 1: list<string>}
     */
    public function atualizar(Catalogo $catalogo, string $pele, ?int $usuarioId): array
    {
        $o = OrigemDaPele::ler($this->caminhos, $pele);
        $e = $o === null || $o->origem !== 'galeria' ? null : $catalogo->porId($o->id);
        $base = self::base($this->caminhos);
        if ($o === null || $e === null || $base === null || $this->peles === null) {
            return [null, ['Esta pele não veio da galeria, ou não está mais no catálogo.']];
        }
        if (!version_compare(self::normalizar($e['versao']), self::normalizar($o->versao), '>')) {
            return [null, ['Esta pele já está na versão mais nova.']];
        }
        $tmp = $this->baixar($base, $e, $erro);
        if ($tmp === null) {
            return [null, [(string) $erro]];
        }
        $temp = null;
        try {
            [$temp, $erros] = $this->pacote->importar($tmp, '', true);
            if ($temp === null) {
                return [null, $erros];
            }

            return [$this->aplicar($pele, $o, $e, $this->caminhos->peles() . '/' . $temp, $usuarioId), []];
        } finally {
            @unlink($tmp);
            if ($temp !== null) {
                $this->pacote->descartar($temp);
            }
        }
    }

    /**
     * @param array<string, mixed> $e entrada do catálogo
     * @return array{versao: string, trocados: int, novos: int, removidos: int, mantidos: list<string>}
     */
    private function aplicar(string $pele, OrigemDaPele $o, array $e, string $nova, ?int $usuarioId): array
    {
        \assert($this->peles !== null);
        $dir = $this->caminhos->peles() . '/' . $pele;
        $novos = OrigemDaPele::hashesDe($nova);
        $antigos = $o->arquivos;
        $resumo = ['versao' => (string) $e['versao'], 'trocados' => 0, 'novos' => 0, 'removidos' => 0, 'mantidos' => []];
        $pendentes = $dir . '/' . OrigemDaPele::PENDENTES;
        $this->apagarArvore($pendentes);
        foreach (array_unique([...array_keys($novos), ...array_keys($antigos)]) as $rel) {
            $hashNovo = $novos[$rel] ?? null;
            $hashAntigo = $antigos[$rel] ?? null;
            $disco = is_file("{$dir}/{$rel}") && !is_link("{$dir}/{$rel}") ? (string) hash_file('sha256', "{$dir}/{$rel}") : null;
            if ($rel === 'pele.json') {
                if ($hashNovo !== null) {
                    $this->gravarArquivo($pele, $dir, $rel, (string) file_get_contents("{$nova}/{$rel}"), $usuarioId, false);
                }
                continue;
            }
            if ($hashNovo === null) {
                // Saiu na versão nova: some só se não foi mexido.
                if ($disco !== null && $disco === $hashAntigo) {
                    $this->remover($pele, $dir, $rel, $usuarioId);
                    $resumo['removidos']++;
                } elseif ($disco !== null) {
                    $resumo['mantidos'][] = $rel;
                }
                continue;
            }
            if ($disco === $hashNovo) {
                continue;
            }
            if ($disco === null) {
                if ($hashAntigo === null) {
                    $this->gravarArquivo($pele, $dir, $rel, (string) file_get_contents("{$nova}/{$rel}"), $usuarioId, false);
                    $resumo['novos']++;
                }
                continue; // quem apagou de propósito continua sem o arquivo
            }
            if ($disco === $hashAntigo) {
                $this->gravarArquivo($pele, $dir, $rel, (string) file_get_contents("{$nova}/{$rel}"), $usuarioId, true);
                $resumo['trocados']++;
            } elseif ($hashNovo !== $hashAntigo) {
                $destino = "{$pendentes}/{$rel}";
                if (!is_dir(dirname($destino))) {
                    @mkdir(dirname($destino), 0775, true);
                }
                @copy("{$nova}/{$rel}", $destino);
                $resumo['mantidos'][] = $rel;
            }
        }
        (new OrigemDaPele('galeria', $o->id, (string) $e['versao'], $novos))->gravar($this->caminhos, $pele);

        return $resumo;
    }

    private function gravarArquivo(string $pele, string $dir, string $rel, string $conteudo, ?int $usuarioId, bool $existia): void
    {
        \assert($this->peles !== null);
        if (str_ends_with($rel, '.pbl')) {
            $this->peles->gravar($pele, substr($rel, 0, -4), $conteudo, $usuarioId, $existia ? 'salvar' : 'criar');

            return;
        }
        if ($existia && str_starts_with($rel, 'assets/')) {
            $guardado = "{$dir}/.anterior/" . str_replace('/', '__', substr($rel, 7));
            if (!is_dir(dirname($guardado))) {
                @mkdir(dirname($guardado), 0775, true);
            }
            @copy("{$dir}/{$rel}", $guardado);
        }
        $destino = "{$dir}/{$rel}";
        if (!is_dir(dirname($destino))) {
            @mkdir(dirname($destino), 0775, true);
        }
        $tmp = $destino . '.tmp-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $conteudo) !== false) {
            @rename($tmp, $destino);
        }
        @unlink($tmp);
    }

    private function remover(string $pele, string $dir, string $rel, ?int $usuarioId): void
    {
        \assert($this->peles !== null);
        if (str_ends_with($rel, '.pbl')) {
            $this->peles->apagar($pele, substr($rel, 0, -4), $usuarioId);

            return;
        }
        if (str_starts_with($rel, 'assets/')) {
            $guardado = "{$dir}/.anterior/" . str_replace('/', '__', substr($rel, 7));
            if (!is_dir(dirname($guardado))) {
                @mkdir(dirname($guardado), 0775, true);
            }
            @copy("{$dir}/{$rel}", $guardado);
        }
        @unlink("{$dir}/{$rel}");
    }

    private function apagarArvore(string $pasta): void
    {
        if (!is_dir($pasta) || is_link($pasta)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($pasta, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            if ($f instanceof \SplFileInfo) {
                $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
        }
        @rmdir($pasta);
    }

    /**
     * Baixa o pacote de uma entrada do catálogo e confere tamanho e SHA-256. Devolve o arquivo temporário (quem chama apaga) ou null.
     *
     * @param array<string, mixed> $e
     */
    private function baixar(string $base, array $e, ?string &$erro): ?string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'pbl-galeria-');
        if ($tmp === false) {
            $erro = 'Não foi possível criar um arquivo temporário.';

            return null;
        }
        try {
            $this->baixador->copiar($base . $e['pacote'], $tmp, (int) $e['tamanho'] + 1024);
        } catch (ErroDeAtualizacao $x) {
            @unlink($tmp);
            $erro = $x->getMessage();

            return null;
        }
        if (filesize($tmp) !== $e['tamanho'] || !hash_equals((string) $e['sha256'], (string) hash_file('sha256', $tmp))) {
            @unlink($tmp);
            $erro = 'O pacote baixado não confere com o catálogo assinado (tamanho ou SHA-256): nada foi instalado.';

            return null;
        }

        return $tmp;
    }

    private static function normalizar(string $v): string
    {
        return str_replace('-rc.', 'RC', $v);
    }

    /** @return list<string> */
    private function confiaveis(): array
    {
        if ($this->chaves !== null) {
            return $this->chaves;
        }
        $local = ChavesLocais::ler($this->caminhos);
        $uso = $local->uso !== null ? [$local->uso] : Chaves::USO;

        return array_filter($uso, static fn (string $c): bool => !in_array($c, [...Chaves::REVOGADAS, ...$local->revogadas], true));
    }
}
