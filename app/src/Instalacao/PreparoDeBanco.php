<?php

declare(strict_types=1);

namespace Pbl\Instalacao;

use Pbl\Banco\ConfigBanco;
use Pbl\Banco\ConfigDeBancoInvalida;
use Pbl\Banco\Conexao;
use Pbl\Banco\GravadorDeConfigBanco;
use Pbl\Banco\PreVoo;
use Pbl\Caminhos;

/**
 * Escolha do banco na instalação, pelo assistente web e pela linha de comando (ADR 0028, d2 e d3): SQLite é o padrão e não pede nada;
 * nos outros bancos roda o pré-voo (conexão, versão, privilégios, codificação) e, só se estiver tudo certo, grava o `banco.json`
 * (0600). Recusa um banco que já tem um site do Publicare. A senha nunca volta numa mensagem.
 */
final class PreparoDeBanco
{
    /** @return string|null mensagem de erro, ou null se o banco está pronto para a instalação */
    public static function preparar(
        Caminhos $caminhos,
        string $tipo,
        string $host = '',
        string $porta = '',
        string $nome = '',
        string $usuario = '',
        string $senha = '',
        ?string $schema = null,
        string $tls = 'desligado',
    ): ?string {
        $arquivo = $caminhos->config() . '/banco.json';
        if ($tipo === 'sqlite') {
            @unlink($arquivo); // uma tentativa anterior com outro banco não deve mandar nesta
            return null;
        }
        try {
            $config = new ConfigBanco($tipo, $nome, $host, $porta === '' ? null : (int) $porta, $usuario, $senha, $schema === '' ? null : $schema, $tls);
        } catch (ConfigDeBancoInvalida $e) {
            return 'Não deu para usar o banco de dados: ' . $e->getMessage();
        }
        $itens = PreVoo::verificar($config);
        $problema = PreVoo::primeiroProblema($itens);
        if ($problema !== null) {
            return 'Não deu para usar o banco de dados. ' . $problema;
        }
        try {
            if (Conexao::abrir($config)->createSchemaManager()->tablesExist(['objeto'])) {
                return 'Esse banco já tem um site do Publicare instalado.';
            }
        } catch (\Throwable) {
            return 'Não deu para usar o banco de dados. Confira servidor, nome, usuário e senha.';
        }
        GravadorDeConfigBanco::gravar($caminhos, $config);

        return null;
    }
}
