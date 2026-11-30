<?php

declare(strict_types=1);

namespace Pbl\Banco;

use Doctrine\DBAL\Connection;
use Pbl\Banco\Dialeto\Dialetos;

/**
 * Pré-voo do banco (ADR 0028, e1): confere, antes de instalar ou quando o administrador pede, se o banco serve ao Publicare.
 * Extensão do PHP, conexão, versão do servidor, privilégio de criar/alterar/apagar tabela (com uma tabela de teste que some em seguida)
 * e codificação. No SQLite só confere a extensão e a conexão. Nunca devolve senha nem texto cru do driver.
 */
final class PreVoo
{
    /** Versões mínimas dos servidores (D2 do ADR 0028: o que o CI testa e uma folga abaixo). */
    public const MINIMAS = ['mysql' => '8.0', 'mariadb' => '10.6', 'pgsql' => '14'];

    /**
     * @return list<array{item: string, ok: bool, obrigatorio: bool, detalhe: string}>
     */
    public static function verificar(ConfigBanco $config, bool $comEscrita = true): array
    {
        $itens = [];
        $extensao = 'pdo_' . $config->driver;
        $temExtensao = extension_loaded($extensao);
        $itens[] = self::item('Extensão do PHP', $temExtensao, true, $temExtensao ? "{$extensao} carregada." : "Falta a extensão {$extensao}: peça à hospedagem para ativá-la.");
        if (!$config->ehSqlite()) {
            $temSqlite = extension_loaded('pdo_sqlite');
            $itens[] = self::item('Extensão para cópias de segurança', $temSqlite, true, $temSqlite ? 'pdo_sqlite carregada.' : 'Falta a extensão pdo_sqlite: cópias de segurança e atualizações a usam como formato da cópia, mesmo com MySQL, MariaDB ou PostgreSQL. Peça à hospedagem para ativá-la (e confira a do PHP da linha de comando).');
        }
        if (!$temExtensao) {
            return $itens;
        }
        try {
            $c = Conexao::abrir($config);
            $c->fetchOne('SELECT 1');
        } catch (ErroDeConexao $e) {
            $itens[] = self::item('Conexão', false, true, $e->getMessage());

            return $itens;
        } catch (\Throwable) {
            $itens[] = self::item('Conexão', false, true, 'Não deu para conectar. Confira servidor, porta, nome, usuário e senha.');

            return $itens;
        }
        $itens[] = self::item('Conexão', true, true, $config->ehSqlite() ? 'Arquivo SQLite aberto.' : 'Conectou ao servidor.');
        if ($config->ehSqlite()) {
            return $itens;
        }
        $itens[] = self::versao($c, $config);
        if ($config->driver === 'pgsql') {
            $itens[] = self::codificacaoPostgres($c);
            $itens[] = self::ordenacaoPostgres($c);
        } else {
            $itens[] = self::codificacaoMysql($c);
        }
        if ($comEscrita) {
            $itens[] = self::privilegios($c);
        }

        return $itens;
    }

    /** @param list<array{item: string, ok: bool, obrigatorio: bool, detalhe: string}> $itens */
    public static function tudoCerto(array $itens): bool
    {
        foreach ($itens as $i) {
            if ($i['obrigatorio'] && !$i['ok']) {
                return false;
            }
        }

        return true;
    }

    /**
     * O primeiro problema obrigatório, em uma frase (para mostrar num erro).
     *
     * @param list<array{item: string, ok: bool, obrigatorio: bool, detalhe: string}> $itens
     */
    public static function primeiroProblema(array $itens): ?string
    {
        foreach ($itens as $i) {
            if ($i['obrigatorio'] && !$i['ok']) {
                return $i['item'] . ': ' . $i['detalhe'];
            }
        }

        return null;
    }

    /** @return array{item: string, ok: bool, obrigatorio: bool, detalhe: string} */
    private static function item(string $nome, bool $ok, bool $obrigatorio, string $detalhe): array
    {
        return ['item' => $nome, 'ok' => $ok, 'obrigatorio' => $obrigatorio, 'detalhe' => $detalhe];
    }

    /** @return array{item: string, ok: bool, obrigatorio: bool, detalhe: string} */
    private static function versao(Connection $c, ConfigBanco $config): array
    {
        try {
            $bruta = (string) ($config->driver === 'pgsql' ? $c->fetchOne('SHOW server_version') : $c->fetchOne('SELECT VERSION()'));
        } catch (\Throwable) {
            return self::item('Versão do servidor', false, false, 'Não deu para ler a versão.');
        }
        $mariadb = $config->driver === 'mysql' && stripos($bruta, 'mariadb') !== false;
        $familia = $config->driver === 'pgsql' ? 'pgsql' : ($mariadb ? 'mariadb' : 'mysql');
        $nome = ['pgsql' => 'PostgreSQL', 'mariadb' => 'MariaDB', 'mysql' => 'MySQL'][$familia];
        if (preg_match('/(\d+(?:\.\d+){0,2})/', $bruta, $m) !== 1) {
            return self::item('Versão do servidor', false, false, "{$nome}: não reconheci a versão ({$bruta}).");
        }
        $ok = version_compare($m[1], self::MINIMAS[$familia], '>=');

        return self::item('Versão do servidor', $ok, true, $ok
            ? "{$nome} {$m[1]}."
            : "{$nome} {$m[1]} é antigo demais: o mínimo é " . self::MINIMAS[$familia] . '.');
    }

    /** @return array{item: string, ok: bool, obrigatorio: bool, detalhe: string} */
    private static function codificacaoMysql(Connection $c): array
    {
        try {
            $cs = (string) $c->fetchOne('SELECT @@character_set_database');
        } catch (\Throwable) {
            return self::item('Codificação', true, false, 'Não deu para ler; o Publicare cria as tabelas em utf8mb4 de qualquer jeito.');
        }

        return self::item('Codificação', true, false, str_starts_with($cs, 'utf8')
            ? "O banco usa {$cs}."
            : "O banco usa {$cs}, mas o Publicare cria as próprias tabelas em utf8mb4 (acentos e emoji funcionam).");
    }

    /** @return array{item: string, ok: bool, obrigatorio: bool, detalhe: string} */
    private static function codificacaoPostgres(Connection $c): array
    {
        try {
            $enc = (string) $c->fetchOne('SHOW server_encoding');
        } catch (\Throwable) {
            return self::item('Codificação', true, false, 'Não deu para ler a codificação do banco.');
        }
        $ok = strtoupper($enc) === 'UTF8';

        return self::item('Codificação', $ok, true, $ok ? 'O banco é UTF8.' : "O banco usa {$enc}: crie-o em UTF8 (acentos não se guardam de forma confiável nele).");
    }

    /**
     * O PostgreSQL ordena texto pela colação do banco; o SQLite, pela comparação binária. Com a colação "C" a ordem é a mesma nos dois
     * (ADR 0028, D6). Outra colação não impede nada: só ordena acentos e maiúsculas de um jeito um pouco diferente.
     *
     * @return array{item: string, ok: bool, obrigatorio: bool, detalhe: string}
     */
    private static function ordenacaoPostgres(Connection $c): array
    {
        try {
            $col = (string) $c->fetchOne('SHOW lc_collate');
        } catch (\Throwable) {
            return self::item('Ordenação', true, false, 'Não deu para ler a ordenação do banco.');
        }
        $binaria = in_array($col, ['C', 'POSIX', 'C.UTF-8', 'C.utf8'], true);

        return self::item('Ordenação', $binaria, false, $binaria
            ? "O banco ordena em binário ({$col}), como o SQLite."
            : "O banco ordena com {$col}: listas por título saem numa ordem um pouco diferente da do SQLite. Para a ordem binária, crie o banco com LC_COLLATE 'C'.");
    }

    /**
     * Cria, altera e apaga uma tabela de teste: o que as migrações e as atualizações precisam poder fazer.
     *
     * @return array{item: string, ok: bool, obrigatorio: bool, detalhe: string}
     */
    private static function privilegios(Connection $c): array
    {
        $t = 'pbl_prevoo_' . bin2hex(random_bytes(4));
        $q = $c->quoteSingleIdentifier($t);
        $etapa = 'criar tabela';
        try {
            $c->executeStatement("CREATE TABLE {$q} (id INTEGER NOT NULL PRIMARY KEY, v VARCHAR(20) NOT NULL)");
            $etapa = 'gravar linha';
            $c->insert($t, ['id' => 1, 'v' => 'ok']);
            $etapa = 'alterar tabela';
            $c->executeStatement("ALTER TABLE {$q} ADD COLUMN w INTEGER NULL");
            $etapa = 'apagar tabela';
            $c->executeStatement("DROP TABLE {$q}");

            return self::item('Privilégios', true, true, 'O usuário cria, altera e apaga tabelas.');
        } catch (\Throwable) {
            try {
                $c->executeStatement("DROP TABLE IF EXISTS {$q}");
            } catch (\Throwable) {
            }

            return self::item('Privilégios', false, true, "O usuário do banco não consegue {$etapa}. Dê a ele permissão de criar, alterar e apagar tabelas neste banco.");
        }
    }

    /** Nome legível do banco em uso (SQLite, MySQL, MariaDB ou PostgreSQL), pela plataforma do DBAL. */
    public static function nomeDoBanco(Connection $c): string
    {
        $p = $c->getDatabasePlatform()::class;

        return match (true) {
            str_contains($p, 'MariaDB') => 'MariaDB',
            str_contains($p, 'MySQL') => 'MySQL',
            str_contains($p, 'PostgreSQL') => 'PostgreSQL',
            str_contains($p, 'SQLite') => 'SQLite',
            default => Dialetos::paraConexao($c)->nome(),
        };
    }
}
