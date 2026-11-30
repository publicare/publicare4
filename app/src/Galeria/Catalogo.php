<?php

declare(strict_types=1);

namespace Pbl\Galeria;

use Pbl\Publicacao\GerenciadorDePeles;

/**
 * O catálogo da galeria de peles (`catalogo.json`, formato 1, ADR 0048): a lista de peles que se instalam com um clique. Só se
 * confia nele depois de conferir a assinatura (`ClienteDaGaleria`); aqui cada campo é validado de forma fechada (tamanho, formato,
 * nome do pacote), porque o texto vira tela do painel e o nome do pacote vira endereço de download.
 *
 * @phpstan-type Entrada array{id: string, nome: string, descricao: string, versao: string, autor: string, licenca: string, pbl_minimo: string, pacote: string, sha256: string, tamanho: int}
 */
final class Catalogo
{
    public const MAX_PELES = 100;
    public const MAX_PACOTE = 20_000_000;

    /** @param list<Entrada> $peles */
    private function __construct(public readonly array $peles)
    {
    }

    /** @throws \InvalidArgumentException com a mensagem para o administrador */
    public static function analisar(string $json): self
    {
        $d = json_decode($json, true);
        if (!is_array($d) || ($d['formato'] ?? null) !== 1 || !is_array($d['peles'] ?? null) || !array_is_list($d['peles'])) {
            throw new \InvalidArgumentException('O catálogo da galeria não está no formato esperado.');
        }
        if (count($d['peles']) > self::MAX_PELES) {
            throw new \InvalidArgumentException('O catálogo da galeria tem peles demais.');
        }
        $peles = [];
        $ids = [];
        foreach ($d['peles'] as $p) {
            if (!is_array($p)) {
                throw new \InvalidArgumentException('Uma entrada do catálogo está malformada.');
            }
            $id = self::texto($p, 'id', 50);
            if (!GerenciadorDePeles::nomeDePeleValido($id) || isset($ids[$id])) {
                throw new \InvalidArgumentException('O catálogo tem uma pele com identificador inválido ou repetido.');
            }
            $ids[$id] = true;
            $pacote = self::texto($p, 'pacote', 120);
            if (preg_match('/^[a-z0-9_-]{1,50}-[0-9][0-9A-Za-z.-]{0,29}\.zip$/D', $pacote) !== 1) {
                throw new \InvalidArgumentException("O pacote de {$id} tem nome inválido no catálogo.");
            }
            $sha = self::texto($p, 'sha256', 64);
            $tamanho = $p['tamanho'] ?? null;
            if (preg_match('/^[0-9a-f]{64}$/D', $sha) !== 1 || !is_int($tamanho) || $tamanho < 1 || $tamanho > self::MAX_PACOTE) {
                throw new \InvalidArgumentException("O pacote de {$id} tem hash ou tamanho inválido no catálogo.");
            }
            $peles[] = [
                'id' => $id,
                'nome' => self::texto($p, 'nome', 80) ?: $id,
                'descricao' => self::texto($p, 'descricao', 300),
                'versao' => self::texto($p, 'versao', 30),
                'autor' => self::texto($p, 'autor', 80),
                'licenca' => self::texto($p, 'licenca', 40),
                'pbl_minimo' => self::texto($p, 'pbl_minimo', 30),
                'pacote' => $pacote,
                'sha256' => $sha,
                'tamanho' => $tamanho,
            ];
        }

        return new self($peles);
    }

    /** @return Entrada|null */
    public function porId(string $id): ?array
    {
        foreach ($this->peles as $p) {
            if ($p['id'] === $id) {
                return $p;
            }
        }

        return null;
    }

    /** @param array<mixed> $p */
    private static function texto(array $p, string $chave, int $max): string
    {
        $v = $p[$chave] ?? '';
        if (!is_string($v) || mb_strlen($v) > $max || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $v) === 1) {
            throw new \InvalidArgumentException("O campo {$chave} do catálogo é inválido.");
        }

        return trim($v);
    }
}
