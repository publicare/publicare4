<?php

declare(strict_types=1);

namespace Pbl\Publicacao;

use Pbl\Caminhos;

/**
 * De onde veio uma pele instalada e em que versão (ADR 0049): `dados/peles/<pele>/.origem.json`, gravado quando a pele é instalada
 * da galeria. Guarda o SHA-256 de cada arquivo **como veio** (`arquivos`), que é a régua da atualização: arquivo igual ao que veio
 * não foi personalizado e pode ser trocado; arquivo diferente foi alterado pela administração e nunca é sobrescrito sem aviso.
 * Também guarda as pendências de uma atualização (`.atualizacao/`: a versão nova dos arquivos que a administração tinha alterado).
 * O arquivo não entra em cópia nem em pacote (a lista de arquivos de pele só aceita `pele.json`, `.pbl` e `assets/`).
 */
final class OrigemDaPele
{
    public const ARQUIVO = '.origem.json';
    public const PENDENTES = '.atualizacao';

    /**
     * @param array<string, string> $arquivos relativo => SHA-256 como veio
     */
    public function __construct(
        public readonly string $origem,
        public readonly string $id,
        public readonly string $versao,
        public readonly array $arquivos,
    ) {
    }

    public static function ler(Caminhos $caminhos, string $pele): ?self
    {
        if (!GerenciadorDePeles::nomeDePeleValido($pele)) {
            return null;
        }
        $arquivo = $caminhos->peles() . '/' . $pele . '/' . self::ARQUIVO;
        $d = is_file($arquivo) && !is_link($arquivo) && filesize($arquivo) < 200_000 ? json_decode((string) file_get_contents($arquivo), true) : null;
        if (!is_array($d) || ($d['formato'] ?? null) !== 1 || !is_string($d['origem'] ?? null) || !is_string($d['id'] ?? null) || !is_string($d['versao'] ?? null) || !is_array($d['arquivos'] ?? null)) {
            return null;
        }
        $arquivos = [];
        foreach ($d['arquivos'] as $rel => $hash) {
            if (is_string($rel) && is_string($hash) && preg_match('/^[0-9a-f]{64}$/D', $hash) === 1) {
                $arquivos[$rel] = $hash;
            }
        }

        return new self($d['origem'], $d['id'], $d['versao'], $arquivos);
    }

    public function gravar(Caminhos $caminhos, string $pele): void
    {
        $arquivo = $caminhos->peles() . '/' . $pele . '/' . self::ARQUIVO;
        $json = json_encode(['formato' => 1, 'origem' => $this->origem, 'id' => $this->id, 'versao' => $this->versao, 'arquivos' => $this->arquivos], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        $tmp = $arquivo . '.tmp-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $json) === false || !@rename($tmp, $arquivo)) {
            @unlink($tmp);
            throw new \RuntimeException('Não foi possível gravar a origem da pele.');
        }
    }

    /**
     * SHA-256 dos arquivos que contam numa pele (`pele.json`, moldes `.pbl`, `assets/`) numa pasta.
     *
     * @return array<string, string> relativo => hash
     */
    public static function hashesDe(string $pasta): array
    {
        $achados = [];
        if (!is_dir($pasta)) {
            return $achados;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($pasta, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f instanceof \SplFileInfo || !$f->isFile() || $f->isLink()) {
                continue;
            }
            $rel = substr($f->getPathname(), strlen($pasta) + 1);
            if (PacoteDePele::entradaAceita($rel)) {
                $achados[$rel] = (string) hash_file('sha256', $f->getPathname());
            }
        }
        ksort($achados);

        return $achados;
    }

    /**
     * Arquivos com versão nova esperando decisão (a pasta `.atualizacao/` da pele).
     *
     * @return list<string>
     */
    public static function pendentes(Caminhos $caminhos, string $pele): array
    {
        if (!GerenciadorDePeles::nomeDePeleValido($pele)) {
            return [];
        }
        $pasta = $caminhos->peles() . '/' . $pele . '/' . self::PENDENTES;
        $lista = [];
        foreach (array_keys(self::hashesDe($pasta)) as $rel) {
            $lista[] = $rel;
        }

        return $lista;
    }
}
