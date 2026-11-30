<?php

declare(strict_types=1);

namespace Pbl\Galeria;

use Pbl\Banco\Conexao;
use Pbl\Caminhos;
use Pbl\Publicacao\ArquivosDePele;
use Pbl\Publicacao\GerenciadorDePeles;
use Pbl\Publicacao\PacoteDePele;

/**
 * Lado de quem publica a galeria (ADR 0048): de uma pasta com uma pasta por pele (cada uma com `pele.json`, moldes `.pbl` e
 * `assets/`) monta os pacotes `<id>-<versão>.zip` e o `catalogo.json` (sem assinatura: quem assina é a pipeline, com a chave de uso).
 * Usa o mesmo `PacoteDePele::exportar` do painel, então o pacote sai com a mesma lista de arquivos e os mesmos hashes que a
 * instalação vai conferir. A pasta de origem nunca é alterada.
 */
final class MontadorDaGaleria
{
    /**
     * @return array{catalogo: string|null, pacotes: list<string>, erros: list<string>}
     */
    public function montar(string $origem, string $saida): array
    {
        $erros = [];
        $raiz = realpath($origem);
        if ($raiz === false || !is_dir($raiz)) {
            return ['catalogo' => null, 'pacotes' => [], 'erros' => ["A pasta de origem {$origem} não existe."]];
        }
        if (!is_dir($saida) && !@mkdir($saida, 0775, true) && !is_dir($saida)) {
            return ['catalogo' => null, 'pacotes' => [], 'erros' => ["Não foi possível criar {$saida}."]];
        }
        // Raiz de mentira: `dados/peles` aponta para a pasta de origem, e o resto do produto a enxerga como uma instalação.
        $tmp = sys_get_temp_dir() . '/pbl-galeria-' . bin2hex(random_bytes(4));
        mkdir($tmp . '/dados', 0775, true);
        symlink($raiz, $tmp . '/dados/peles');
        $caminhos = new Caminhos($tmp);
        $gerenciador = new GerenciadorDePeles($caminhos, Conexao::sqlite(':memory:'));
        $pacote = new PacoteDePele($caminhos, $gerenciador, new ArquivosDePele($caminhos));
        $entradas = [];
        $pacotes = [];
        try {
            foreach ($gerenciador->peles() as $id) {
                $manifesto = $this->manifesto($raiz . '/' . $id);
                if ($manifesto === null) {
                    $erros[] = "{$id}: falta um pele.json válido (com nome, versao, autor, licenca e descricao).";
                    continue;
                }
                if (!in_array('padrao', $gerenciador->moldes($id), true)) {
                    $erros[] = "{$id}: falta o modelo de página padrao.pbl.";
                    continue;
                }
                $zip = $pacote->exportar($id);
                if ($zip === null) {
                    $erros[] = "{$id}: não foi possível montar o pacote.";
                    continue;
                }
                $nome = "{$id}-{$manifesto['versao']}.zip";
                $destino = rtrim($saida, '/') . '/' . $nome;
                rename($zip, $destino);
                $bytes = (int) filesize($destino);
                $entradas[] = [
                    'id' => $id, 'nome' => $manifesto['nome'], 'descricao' => $manifesto['descricao'], 'versao' => $manifesto['versao'],
                    'autor' => $manifesto['autor'], 'licenca' => $manifesto['licenca'], 'pbl_minimo' => \Pbl\Versao::ATUAL,
                    'pacote' => $nome, 'sha256' => (string) hash_file('sha256', $destino), 'tamanho' => $bytes,
                ];
                $pacotes[] = $destino;
            }
            // O catálogo montado tem de passar pela mesma análise que a instalação fará.
            $json = json_encode(['formato' => 1, 'peles' => $entradas], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
            try {
                Catalogo::analisar($json);
            } catch (\InvalidArgumentException $e) {
                $erros[] = $e->getMessage();
            }
            $arquivo = rtrim($saida, '/') . '/catalogo.json';
            if ($erros === []) {
                file_put_contents($arquivo, $json);
            }
        } finally {
            @unlink($tmp . '/dados/peles');
            @rmdir($tmp . '/dados');
            @rmdir($tmp);
        }

        return ['catalogo' => $erros === [] ? $arquivo : null, 'pacotes' => $pacotes, 'erros' => $erros];
    }

    /** @return array{nome: string, versao: string, autor: string, licenca: string, descricao: string}|null */
    private function manifesto(string $pasta): ?array
    {
        $arquivo = $pasta . '/pele.json';
        $d = is_file($arquivo) && !is_link($arquivo) ? json_decode((string) file_get_contents($arquivo), true) : null;
        if (!is_array($d)) {
            return null;
        }
        $campos = [];
        foreach (['nome', 'versao', 'autor', 'licenca', 'descricao'] as $c) {
            if (!is_string($d[$c] ?? null) || trim($d[$c]) === '') {
                return null;
            }
            $campos[$c] = trim($d[$c]);
        }

        return preg_match('/^[0-9][0-9A-Za-z.-]{0,29}$/D', $campos['versao']) === 1 ? $campos : null;
    }
}
