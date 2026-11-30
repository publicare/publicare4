<?php

declare(strict_types=1);

namespace Pbl\Publicacao;

use Pbl\Caminhos;

/**
 * Arquivos de apoio de uma pele (`dados/peles/<pele>/assets/…`: CSS, JS, imagens e fontes) pela administração (ADR 0046).
 *
 * Mesma disciplina do `GerenciadorDePeles`: o nome do arquivo passa por uma expressão ancorada (até 4 níveis, sem `..`, sem
 * ponto no começo de parte), a extensão tem de estar na lista do `AssetsDePele`, o conteúdo é conferido (imagens e fontes pelos
 * primeiros bytes, SVG sem script, texto em UTF-8 sem NUL), nada é link simbólico e o caminho real fica dentro da pasta de assets.
 * Gravação atômica; antes de sobrescrever um texto (CSS/JS) a versão antiga vai para `<pele>/.anterior/` e dá para voltar a ela.
 */
final class ArquivosDePele
{
    public const MAX_BYTES = 2_000_000;
    public const MAX_BYTES_TEXTO = 500_000;
    public const MAX_ARQUIVOS = 300;
    public const MAX_TOTAL = 30_000_000;

    private const NOME = '#^(?:[A-Za-z0-9_-][A-Za-z0-9._-]{0,80}/){0,3}[A-Za-z0-9_-][A-Za-z0-9._-]{0,80}$#D';

    /** Extensões de texto: abertas no editor. */
    private const TEXTO = ['css', 'js'];

    public function __construct(private readonly Caminhos $caminhos)
    {
    }

    public static function nomeValido(string $nome): bool
    {
        return strlen($nome) <= 200 && !str_contains($nome, '..') && preg_match(self::NOME, $nome) === 1
            && isset(AssetsDePele::TIPOS[self::extensao($nome)]);
    }

    public static function extensao(string $nome): string
    {
        return strtolower(pathinfo($nome, PATHINFO_EXTENSION));
    }

    public static function ehTexto(string $nome): bool
    {
        return in_array(self::extensao($nome), self::TEXTO, true);
    }

    /** @return list<array{nome: string, bytes: int, texto: bool, anterior: bool}> */
    public function listar(string $pele): array
    {
        $base = $this->pasta($pele);
        if ($base === null) {
            return [];
        }
        $achados = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f instanceof \SplFileInfo || !$f->isFile() || $f->isLink() || count($achados) >= self::MAX_ARQUIVOS) {
                continue;
            }
            $nome = substr($f->getPathname(), strlen($base) + 1);
            if (self::nomeValido($nome)) {
                $achados[] = ['nome' => $nome, 'bytes' => (int) $f->getSize(), 'texto' => self::ehTexto($nome), 'anterior' => is_file($this->arquivoAnterior($pele, $nome))];
            }
        }
        usort($achados, static fn (array $a, array $b): int => strcmp($a['nome'], $b['nome']));

        return $achados;
    }

    public function ler(string $pele, string $nome): ?string
    {
        $arquivo = $this->existente($pele, $nome);

        return $arquivo === null ? null : (string) file_get_contents($arquivo);
    }

    /** Erro em português, ou null se o arquivo pode entrar. */
    public function validar(string $nome, string $conteudo): ?string
    {
        if (!self::nomeValido($nome)) {
            return 'Nome de arquivo inválido. Use letras, números, ponto, hífen e sublinhado, com uma extensão aceita (' . implode(', ', array_keys(AssetsDePele::TIPOS)) . ').';
        }
        $ext = self::extensao($nome);
        if ($conteudo === '') {
            return 'O arquivo está vazio.';
        }
        if (self::ehTexto($nome)) {
            if (strlen($conteudo) > self::MAX_BYTES_TEXTO) {
                return 'O arquivo passa de ' . (int) (self::MAX_BYTES_TEXTO / 1000) . ' mil bytes.';
            }
            if (!mb_check_encoding($conteudo, 'UTF-8') || str_contains($conteudo, "\0")) {
                return 'O texto precisa estar em UTF-8 e sem caracteres de controle.';
            }

            return null;
        }
        if (strlen($conteudo) > self::MAX_BYTES) {
            return 'O arquivo passa de ' . (int) (self::MAX_BYTES / 1_000_000) . ' MB.';
        }

        return match ($ext) {
            'svg' => $this->validarSvg($conteudo),
            'map' => json_decode($conteudo) === null && json_last_error() !== JSON_ERROR_NONE ? 'O mapa de código não é um JSON válido.' : null,
            default => $this->assinaturaConfere($ext, $conteudo) ? null : "O conteúdo não parece ser um arquivo .{$ext} de verdade.",
        };
    }

    /** Grava (cria ou troca). Texto sobrescrito deixa a versão antiga em `.anterior/`. Devolve erro ou null. */
    public function gravar(string $pele, string $nome, string $conteudo): ?string
    {
        $erro = $this->validar($nome, $conteudo);
        if ($erro !== null) {
            return $erro;
        }
        $base = $this->pasta($pele);
        if ($base === null) {
            return 'Esta pele não existe.';
        }
        $caminho = $base . '/' . $nome;
        $existe = is_file($caminho);
        if (!$existe) {
            $lista = $this->listar($pele);
            if (count($lista) >= self::MAX_ARQUIVOS) {
                return 'A pele já tem o máximo de ' . self::MAX_ARQUIVOS . ' arquivos.';
            }
            if (array_sum(array_column($lista, 'bytes')) + strlen($conteudo) > self::MAX_TOTAL) {
                return 'Os arquivos da pele passariam de ' . (int) (self::MAX_TOTAL / 1_000_000) . ' MB.';
            }
        }
        if ($existe && (is_link($caminho) || realpath($caminho) !== $caminho)) {
            return 'Este arquivo não pode ser trocado.';
        }
        $pasta = dirname($caminho);
        if (!is_dir($pasta) && !@mkdir($pasta, 0775, true) && !is_dir($pasta)) {
            return 'Não foi possível criar a pasta do arquivo.';
        }
        $realPasta = realpath($pasta);
        if ($realPasta === false || ($realPasta !== $base && !str_starts_with($realPasta, $base . '/'))) {
            return 'Este arquivo não pode ser gravado aqui.';
        }
        if ($existe && self::ehTexto($nome) && $this->ler($pele, $nome) !== $conteudo) {
            $this->guardarAnterior($pele, $nome, $caminho);
        }
        $tmp = $caminho . '.tmp-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $conteudo) === false || !@rename($tmp, $caminho)) {
            @unlink($tmp);

            return 'Não foi possível gravar o arquivo.';
        }
        @chmod($caminho, 0664);

        return null;
    }

    public function apagar(string $pele, string $nome): bool
    {
        $arquivo = $this->existente($pele, $nome);

        return $arquivo !== null && @unlink($arquivo);
    }

    /** Troca o texto atual pelo guardado em `.anterior/` (o atual vira o anterior: dá para ir e voltar). */
    public function voltarAoAnterior(string $pele, string $nome): bool
    {
        $atual = $this->ler($pele, $nome);
        $guardado = $this->arquivoAnterior($pele, $nome);
        if ($atual === null || !is_file($guardado) || is_link($guardado)) {
            return false;
        }
        $antigo = (string) file_get_contents($guardado);

        return $this->gravar($pele, $nome, $antigo) === null;
    }

    private function guardarAnterior(string $pele, string $nome, string $caminho): void
    {
        $destino = $this->arquivoAnterior($pele, $nome);
        if (!is_dir(dirname($destino))) {
            @mkdir(dirname($destino), 0775, true);
        }
        @copy($caminho, $destino);
    }

    private function arquivoAnterior(string $pele, string $nome): string
    {
        return $this->caminhos->peles() . '/' . $pele . '/.anterior/' . str_replace('/', '__', $nome);
    }

    /** Pasta real `assets` da pele (dentro de `dados/peles`, sem link), ou null. */
    private function pasta(string $pele): ?string
    {
        if (!GerenciadorDePeles::nomeDePeleValido($pele)) {
            return null;
        }
        $raiz = realpath($this->caminhos->peles());
        $dir = $this->caminhos->peles() . '/' . $pele;
        if ($raiz === false || is_link($dir) || !is_dir($dir) || realpath($dir) !== $raiz . '/' . $pele) {
            return null;
        }
        $assets = $dir . '/assets';
        if (is_link($assets)) {
            return null;
        }
        if (!is_dir($assets) && !@mkdir($assets, 0775) && !is_dir($assets)) {
            return null;
        }

        return realpath($assets) === $raiz . '/' . $pele . '/assets' ? $raiz . '/' . $pele . '/assets' : null;
    }

    private function existente(string $pele, string $nome): ?string
    {
        $base = $this->pasta($pele);
        if ($base === null || !self::nomeValido($nome)) {
            return null;
        }
        $arquivo = $base . '/' . $nome;

        return !is_link($arquivo) && is_file($arquivo) && realpath($arquivo) === $arquivo ? $arquivo : null;
    }

    private function assinaturaConfere(string $ext, string $c): bool
    {
        return match ($ext) {
            'png' => str_starts_with($c, "\x89PNG\r\n\x1a\n"),
            'jpg', 'jpeg' => str_starts_with($c, "\xFF\xD8\xFF"),
            'gif' => str_starts_with($c, 'GIF87a') || str_starts_with($c, 'GIF89a'),
            'webp' => str_starts_with($c, 'RIFF') && substr($c, 8, 4) === 'WEBP',
            'ico' => str_starts_with($c, "\x00\x00\x01\x00") || str_starts_with($c, "\x89PNG"),
            'woff' => str_starts_with($c, 'wOFF'),
            'woff2' => str_starts_with($c, 'wOF2'),
            default => false,
        };
    }

    private function validarSvg(string $c): ?string
    {
        if (!mb_check_encoding($c, 'UTF-8') || !str_contains($c, '<svg')) {
            return 'O SVG não parece válido.';
        }
        if (preg_match('/<\s*(script|foreignObject|iframe|object|embed)\b|\son[a-z]+\s*=|javascript:|<!ENTITY|<!DOCTYPE[^>]*\[/i', $c) === 1) {
            return 'O SVG tem script ou elemento que não é aceito (script, eventos, foreignObject, entidades).';
        }

        return null;
    }
}
