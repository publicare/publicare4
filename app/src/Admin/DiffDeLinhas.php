<?php

declare(strict_types=1);

namespace Pbl\Admin;

/** Diferença linha a linha entre dois textos (histórico de modelos e atualização de peles). */
final class DiffDeLinhas
{
    /** Limite de células da tabela de LCS (depois de cortar prefixo/sufixo iguais): acima disso, o meio vira "tudo removido, tudo adicionado" (correto, só não é o diff mínimo), para não travar com um molde grande trocado por completo. */
    private const MAX_CELULAS = 4_000_000;

    /**
     * Diferença linha a linha: corta cedo o que já é igual nas pontas (uma mudança pequena num arquivo grande fica barata) e
     * roda o algoritmo da maior subsequência comum só no meio que ainda difere.
     *
     * @param list<string> $de
     * @param list<string> $para
     * @return list<array{tipo: 'igual'|'rem'|'add', linha: string}>
     */
    public static function calcular(array $de, array $para): array
    {
        $nDe = count($de);
        $nPara = count($para);
        $inicio = 0;
        while ($inicio < $nDe && $inicio < $nPara && $de[$inicio] === $para[$inicio]) {
            $inicio++;
        }
        $fimDe = $nDe;
        $fimPara = $nPara;
        while ($fimDe > $inicio && $fimPara > $inicio && $de[$fimDe - 1] === $para[$fimPara - 1]) {
            $fimDe--;
            $fimPara--;
        }
        $saida = [];
        for ($i = 0; $i < $inicio; $i++) {
            $saida[] = ['tipo' => 'igual', 'linha' => $de[$i]];
        }
        $meioDe = array_slice($de, $inicio, $fimDe - $inicio);
        $meioPara = array_slice($para, $inicio, $fimPara - $inicio);
        if (count($meioDe) * count($meioPara) > self::MAX_CELULAS) {
            foreach ($meioDe as $l) {
                $saida[] = ['tipo' => 'rem', 'linha' => $l];
            }
            foreach ($meioPara as $l) {
                $saida[] = ['tipo' => 'add', 'linha' => $l];
            }
        } else {
            array_push($saida, ...self::lcs($meioDe, $meioPara));
        }
        for ($i = $fimDe; $i < $nDe; $i++) {
            $saida[] = ['tipo' => 'igual', 'linha' => $de[$i]];
        }

        return $saida;
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     * @return list<array{tipo: 'igual'|'rem'|'add', linha: string}>
     */
    private static function lcs(array $a, array $b): array
    {
        $n = count($a);
        $m = count($b);
        $tabela = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $tabela[$i][$j] = $a[$i] === $b[$j] ? $tabela[$i + 1][$j + 1] + 1 : max($tabela[$i + 1][$j], $tabela[$i][$j + 1]);
            }
        }
        $saida = [];
        $i = 0;
        $j = 0;
        while ($i < $n && $j < $m) {
            if ($a[$i] === $b[$j]) {
                $saida[] = ['tipo' => 'igual', 'linha' => $a[$i]];
                $i++;
                $j++;
            } elseif ($tabela[$i + 1][$j] >= $tabela[$i][$j + 1]) {
                $saida[] = ['tipo' => 'rem', 'linha' => $a[$i]];
                $i++;
            } else {
                $saida[] = ['tipo' => 'add', 'linha' => $b[$j]];
                $j++;
            }
        }
        while ($i < $n) {
            $saida[] = ['tipo' => 'rem', 'linha' => $a[$i]];
            $i++;
        }
        while ($j < $m) {
            $saida[] = ['tipo' => 'add', 'linha' => $b[$j]];
            $j++;
        }

        return $saida;
    }
}
