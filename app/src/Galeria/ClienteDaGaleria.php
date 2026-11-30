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
    public static function padrao(Caminhos $caminhos, PacoteDePele $pacote): self
    {
        $baixador = self::$baixadorParaTestes !== null ? (self::$baixadorParaTestes)() : new BaixadorHttps('PBL4/' . Versao::ATUAL);

        return new self($caminhos, $baixador, $pacote, self::$chavesParaTestes);
    }

    /**
     * @param list<string>|null $chaves chaves em que se confia (padrão: as da instalação); os testes passam as suas
     */
    public function __construct(
        private readonly Caminhos $caminhos,
        private readonly Baixador $baixador,
        private readonly PacoteDePele $pacote,
        private readonly ?array $chaves = null,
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
        $tmp = tempnam(sys_get_temp_dir(), 'pbl-galeria-');
        if ($tmp === false) {
            return [null, ['Não foi possível criar um arquivo temporário.']];
        }
        try {
            try {
                $this->baixador->copiar($base . $e['pacote'], $tmp, $e['tamanho'] + 1024);
            } catch (ErroDeAtualizacao $erro) {
                return [null, [$erro->getMessage()]];
            }
            if (filesize($tmp) !== $e['tamanho'] || !hash_equals($e['sha256'], (string) hash_file('sha256', $tmp))) {
                return [null, ['O pacote baixado não confere com o catálogo assinado (tamanho ou SHA-256): nada foi instalado.']];
            }
            [$criada, $avisos] = $this->pacote->importar($tmp, $nome !== '' ? $nome : $id);
            if ($criada !== null) {
                // Veio da galeria assinada: o aviso de "pacote sem assinatura" não vale.
                $avisos = array_values(array_filter($avisos, static fn (string $a): bool => !str_starts_with($a, 'Pacote sem assinatura')));
            }

            return [$criada, $avisos];
        } finally {
            @unlink($tmp);
        }
    }

    /** @return list<string> */
    private function confiaveis(): array
    {
        if ($this->chaves !== null) {
            return $this->chaves;
        }
        $local = ChavesLocais::ler($this->caminhos);
        $uso = $local->uso !== null ? [$local->uso] : Chaves::USO;

        return array_values(array_filter($uso, static fn (string $c): bool => !in_array($c, [...Chaves::REVOGADAS, ...$local->revogadas], true)));
    }
}
