<?php

declare(strict_types=1);

namespace Pbl\Publicacao;

use Pbl\Caminhos;
use Pbl\Versao;

/**
 * Pele própria: copiar uma pele, exportar como pacote `.zip` e importar um pacote (ADR 0046, parte do ADR 0007 sem galeria).
 *
 * Pacote = `pele.json` (manifesto), moldes `.pbl` e `assets/…`. A importação confere tudo ANTES de a pele existir: o `.zip`
 * é lido sem extrair (nada de nome absoluto, `..`, barra invertida, link simbólico, arquivo fora da lista ou grande demais), os
 * moldes passam pelo compilador de moldes (que não executa nada) e os assets pelas mesmas regras do `ArquivosDePele`. Só então
 * a pasta é montada com nome temporário e renomeada. Pacote importado nunca sobrescreve uma pele que já existe. Sem assinatura:
 * a tela avisa que o pacote é "não verificado" (ADR 0007 §3).
 */
final class PacoteDePele
{
    public const MAX_ENTRADAS = 700;
    public const MAX_DESCOMPACTADO = 40_000_000;
    public const MAX_ZIP = 20_000_000;

    private const RESERVADOS = ['ativar', 'importar', 'nova', 'galeria'];

    public function __construct(
        private readonly Caminhos $caminhos,
        private readonly GerenciadorDePeles $peles,
        private readonly ArquivosDePele $arquivos,
    ) {
    }

    public static function nomeLivre(string $nome): ?string
    {
        if (!GerenciadorDePeles::nomeDePeleValido($nome) || str_starts_with($nome, 'zz-importando-')) {
            return 'O nome da pele só pode ter letras minúsculas, números, hífen e sublinhado (até 50).';
        }

        return in_array($nome, self::RESERVADOS, true) ? 'Este nome é reservado. Escolha outro.' : null;
    }

    /** Cria `$novo` como cópia de `$origem` (moldes e assets; sem histórico, rascunhos nem `.anterior`). Erro ou null. */
    public function copiar(string $origem, string $novo): ?string
    {
        $erro = self::nomeLivre($novo);
        if ($erro !== null) {
            return $erro;
        }
        if (!$this->peles->peleExiste($origem)) {
            return 'A pele de origem não existe.';
        }
        if ($this->peles->peleExiste($novo) || file_exists($this->caminhos->peles() . '/' . $novo)) {
            return 'Já existe uma pele com este nome.';
        }
        if (count($this->peles->peles()) >= GerenciadorDePeles::MAX_PELES) {
            return 'Já existem peles demais (máximo ' . GerenciadorDePeles::MAX_PELES . ').';
        }
        $tmp = $this->caminhos->peles() . '/zz-importando-' . bin2hex(random_bytes(4));
        try {
            foreach ($this->arquivosDaPele($origem) as $relativo => $caminho) {
                $destino = $tmp . '/' . $relativo;
                if (!is_dir(dirname($destino)) && !@mkdir(dirname($destino), 0775, true) && !is_dir(dirname($destino))) {
                    throw new \RuntimeException('mkdir');
                }
                if (!@copy($caminho, $destino)) {
                    throw new \RuntimeException('copy');
                }
            }
            if (!is_dir($tmp) && !@mkdir($tmp, 0775)) {
                throw new \RuntimeException('mkdir');
            }
            if (!@rename($tmp, $this->caminhos->peles() . '/' . $novo)) {
                throw new \RuntimeException('rename');
            }
        } catch (\RuntimeException) {
            $this->apagarPasta($tmp);

            return 'Não foi possível copiar a pele.';
        }

        return null;
    }

    /**
     * Monta o `.zip` da pele num arquivo temporário e devolve o caminho (quem chama apaga depois), ou null.
     */
    public function exportar(string $pele): ?string
    {
        if (!$this->peles->peleExiste($pele) || !class_exists(\ZipArchive::class)) {
            return null;
        }
        $zipPath = tempnam(sys_get_temp_dir(), 'pbl-pele-');
        if ($zipPath === false) {
            return null;
        }
        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            @unlink($zipPath);

            return null;
        }
        $hashes = [];
        foreach ($this->arquivosDaPele($pele) as $relativo => $caminho) {
            if ($relativo === 'pele.json') {
                continue;
            }
            $hashes[$relativo] = hash_file('sha256', $caminho) ?: '';
            $zip->addFile($caminho, $relativo);
        }
        $zip->addFromString('pele.json', json_encode($this->manifesto($pele, $hashes), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        if (!$zip->close()) {
            @unlink($zipPath);

            return null;
        }

        return $zipPath;
    }

    /**
     * Importa um pacote. `$nome` vazio usa o do manifesto. Devolve [nome criado, avisos] ou [null, erros].
     *
     * @return array{0: ?string, 1: list<string>}
     */
    public function importar(string $arquivoZip, string $nome, bool $soValidar = false): array
    {
        if (!class_exists(\ZipArchive::class)) {
            return [null, ['Falta a extensão zip do PHP.']];
        }
        if (!is_file($arquivoZip) || filesize($arquivoZip) > self::MAX_ZIP) {
            return [null, ['O arquivo passa de ' . (int) (self::MAX_ZIP / 1_000_000) . ' MB.']];
        }
        $zip = new \ZipArchive();
        if ($zip->open($arquivoZip, \ZipArchive::RDONLY) !== true) {
            return [null, ['Isso não é um arquivo .zip válido.']];
        }
        try {
            return $this->importarAberto($zip, $nome, $soValidar);
        } finally {
            $zip->close();
        }
    }

    /** @return array{0: ?string, 1: list<string>} */
    private function importarAberto(\ZipArchive $zip, string $nome, bool $soValidar = false): array
    {
        if ($zip->numFiles < 1 || $zip->numFiles > self::MAX_ENTRADAS) {
            return [null, ['O pacote tem arquivos demais ou nenhum (máximo ' . self::MAX_ENTRADAS . ').']];
        }
        $erros = [];
        $avisos = [];
        $conteudos = [];
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $info = $zip->statIndex($i);
            if ($info === false) {
                return [null, ['O pacote está corrompido.']];
            }
            $entrada = (string) $info['name'];
            if (str_ends_with($entrada, '/')) {
                continue;
            }
            if ($zip->getExternalAttributesIndex($i, $os, $attr) && $os === \ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0170000) === 0120000) {
                $erros[] = "{$entrada}: link simbólico não é aceito.";
                continue;
            }
            $total += (int) $info['size'];
            if ($total > self::MAX_DESCOMPACTADO) {
                return [null, ['O pacote, descompactado, passa de ' . (int) (self::MAX_DESCOMPACTADO / 1_000_000) . ' MB.']];
            }
            $tipo = $this->tipoDeEntrada($entrada);
            if ($tipo === null) {
                $erros[] = "{$entrada}: tipo de arquivo não aceito (só pele.json, moldes .pbl e assets/ com CSS, JS, imagens e fontes).";
                continue;
            }
            $texto = $zip->getFromIndex($i);
            if ($texto === false || strlen($texto) !== (int) $info['size']) {
                $erros[] = "{$entrada}: não foi possível ler.";
                continue;
            }
            $conteudos[$entrada] = [$tipo, $texto];
        }
        if ($erros !== []) {
            return [null, $erros];
        }
        $manifesto = isset($conteudos['pele.json']) ? json_decode($conteudos['pele.json'][1], true) : null;
        if (isset($conteudos['pele.json']) && !is_array($manifesto)) {
            return [null, ['O pele.json não é um JSON válido.']];
        }
        $manifesto = is_array($manifesto) ? $manifesto : [];
        $nome = $nome !== '' ? $nome : $this->nomeDoManifesto($manifesto);
        $erroNome = $soValidar ? null : self::nomeLivre($nome);
        if ($erroNome !== null) {
            return [null, [$nome === '' ? 'Informe um nome para a pele (o pacote não traz um).' : $erroNome]];
        }
        if (!$soValidar && ($this->peles->peleExiste($nome) || file_exists($this->caminhos->peles() . '/' . $nome))) {
            return [null, ["Já existe a pele «{$nome}». Escolha outro nome (um pacote importado nunca troca uma pele existente)."]];
        }
        if (count($this->peles->peles()) >= GerenciadorDePeles::MAX_PELES) {
            return [null, ['Já existem peles demais (máximo ' . GerenciadorDePeles::MAX_PELES . ').']];
        }
        if (!isset($conteudos['padrao.pbl'])) {
            return [null, ['O pacote não tem o modelo de página padrao.pbl, que toda pele precisa.']];
        }
        $hashes = is_array($manifesto['arquivos'] ?? null) ? $manifesto['arquivos'] : [];
        foreach ($hashes as $arq => $hash) {
            if (is_string($arq) && is_string($hash) && isset($conteudos[$arq]) && !hash_equals($hash, hash('sha256', $conteudos[$arq][1]))) {
                $erros[] = "{$arq}: não confere com o hash do pele.json (pacote alterado ou corrompido).";
            }
        }
        $minimo = $manifesto['pbl_minimo'] ?? null;
        if (is_string($minimo) && version_compare(self::normalizar($minimo), self::normalizar(Versao::ATUAL), '>')) {
            $avisos[] = "A pele pede o Publicare {$minimo} ou mais novo; esta instalação é a " . Versao::ATUAL . '.';
        }
        $tmpNome = 'zz-importando-' . bin2hex(random_bytes(4));
        $tmp = $this->caminhos->peles() . '/' . $tmpNome;
        try {
            foreach ($conteudos as $entrada => [$tipo, $texto]) {
                $erro = $this->conferir($tipo, $entrada, $texto);
                if ($erro !== null) {
                    $erros[] = "{$entrada}: {$erro}";
                    continue;
                }
                $destino = $tmp . '/' . $entrada;
                if (!is_dir(dirname($destino)) && !@mkdir(dirname($destino), 0775, true) && !is_dir(dirname($destino))) {
                    throw new \RuntimeException('Não foi possível criar as pastas da pele.');
                }
                if (@file_put_contents($destino, $texto) === false) {
                    throw new \RuntimeException('Não foi possível gravar os arquivos da pele.');
                }
            }
            if ($erros === []) {
                foreach (array_keys($conteudos) as $entrada) {
                    if (str_ends_with($entrada, '.pbl')) {
                        $falha = $this->peles->validar($tmpNome, $conteudos[$entrada][1]);
                        if ($falha !== null) {
                            $erros[] = "{$entrada}: " . $falha['mensagem'] . ($falha['linha'] !== null ? ' (linha ' . $falha['linha'] . ')' : '');
                        }
                    }
                }
            }
            if ($erros !== []) {
                $this->apagarPasta($tmp);

                return [null, $erros];
            }
            if ($soValidar) {
                return [$tmpNome, $avisos];
            }
            if (!@rename($tmp, $this->caminhos->peles() . '/' . $nome)) {
                throw new \RuntimeException('Não foi possível colocar a pele no lugar.');
            }
        } catch (\RuntimeException $e) {
            $this->apagarPasta($tmp);

            return [null, [$e->getMessage()]];
        }
        $avisos[] = 'Pacote sem assinatura: confira os modelos de página antes de usar a pele num site.';

        return [$nome, $avisos];
    }

    /** O caminho (relativo à pasta da pele) é de um arquivo que entra em pele, cópia e pacote? */
    public static function entradaAceita(string $entrada): bool
    {
        return self::tipo($entrada) !== null;
    }

    private function tipoDeEntrada(string $entrada): ?string
    {
        return self::tipo($entrada);
    }

    /** `pele`, `molde` ou `asset` conforme o caminho dentro do pacote; null se não for aceito. */
    private static function tipo(string $entrada): ?string
    {
        if ($entrada === 'pele.json') {
            return 'manifesto';
        }
        if (str_contains($entrada, '\\') || str_starts_with($entrada, '/') || str_contains($entrada, '..') || str_contains($entrada, "\0") || strlen($entrada) > 220) {
            return null;
        }
        if (str_starts_with($entrada, 'assets/')) {
            return ArquivosDePele::nomeValido(substr($entrada, 7)) ? 'asset' : null;
        }
        if (str_ends_with($entrada, '.pbl') && GerenciadorDePeles::nomeDeMoldeValido(substr($entrada, 0, -4))) {
            return 'molde';
        }

        return null;
    }

    private function conferir(string $tipo, string $entrada, string $texto): ?string
    {
        return match ($tipo) {
            'molde' => $this->peles->validarBasico($texto),
            'asset' => $this->arquivos->validar(substr($entrada, 7), $texto),
            default => strlen($texto) > 100_000 ? 'pele.json grande demais.' : null,
        };
    }

    /** @param array<mixed> $manifesto */
    private function nomeDoManifesto(array $manifesto): string
    {
        $id = is_string($manifesto['id'] ?? null) ? $manifesto['id'] : '';
        $id = strtolower(substr($id, (int) strrpos('/' . $id, '/')));

        return preg_replace('/[^a-z0-9_-]+/', '-', $id) ?? '';
    }

    /**
     * @param array<string, string> $hashes
     * @return array<string, mixed>
     */
    private function manifesto(string $pele, array $hashes): array
    {
        $atual = [];
        $arquivo = $this->caminhos->peles() . '/' . $pele . '/pele.json';
        if (is_file($arquivo) && !is_link($arquivo) && filesize($arquivo) < 100_000) {
            $lido = json_decode((string) file_get_contents($arquivo), true);
            $atual = is_array($lido) ? $lido : [];
        }
        ksort($hashes);

        return [
            'formato' => 1,
            'id' => is_string($atual['id'] ?? null) ? $atual['id'] : $pele,
            'nome' => is_string($atual['nome'] ?? null) ? $atual['nome'] : $pele,
            'versao' => is_string($atual['versao'] ?? null) ? $atual['versao'] : '1.0.0',
            'descricao' => is_string($atual['descricao'] ?? null) ? $atual['descricao'] : '',
            'autor' => is_string($atual['autor'] ?? null) ? $atual['autor'] : '',
            'licenca' => is_string($atual['licenca'] ?? null) ? $atual['licenca'] : '',
            'pbl_minimo' => Versao::ATUAL,
            'arquivos' => $hashes,
        ];
    }

    private static function normalizar(string $v): string
    {
        return str_replace('-rc.', 'RC', $v);
    }

    /**
     * Arquivos da pele que entram em cópia e pacote: moldes `.pbl`, `pele.json` e `assets/` (sem links, sem `.anterior`).
     *
     * @return array<string, string> relativo => caminho real
     */
    private function arquivosDaPele(string $pele): array
    {
        $base = $this->caminhos->peles() . '/' . $pele;
        $achados = [];
        if (!is_dir($base)) {
            return $achados;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f instanceof \SplFileInfo || !$f->isFile() || $f->isLink()) {
                continue;
            }
            $relativo = substr($f->getPathname(), strlen($base) + 1);
            if ($this->tipoDeEntrada($relativo) !== null) {
                $achados[$relativo] = $f->getPathname();
            }
        }
        ksort($achados);

        return $achados;
    }

    /** Apaga a pasta temporária que `importar(…, soValidar: true)` devolveu. */
    public function descartar(string $tmpNome): void
    {
        $this->apagarPasta($this->caminhos->peles() . '/' . $tmpNome);
    }

    private function apagarPasta(string $pasta): void
    {
        if (!is_dir($pasta) || is_link($pasta) || !str_starts_with(basename($pasta), 'zz-importando-')) {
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
}
