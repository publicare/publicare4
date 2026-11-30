<?php

declare(strict_types=1);

namespace Pbl\Banco;

/**
 * Política do endereço do servidor de banco que o instalador aceita testar (ADR 0028, decisão D13). O teste de conexão faz o servidor
 * do site abrir uma conexão para onde a pessoa digitar; sem regra, isso serviria para sondar a rede de dentro do servidor.
 *
 * - **bloqueado**: metadados de nuvem (169.254.169.254, `metadata.google.internal`…), link-local, "este host" e multicast;
 * - **confirmar**: rede privada (10/8, 172.16/12, 192.168/16, 100.64/10, fc00::/7…): vale com confirmação explícita;
 * - **ok**: a própria máquina (127.0.0.1, ::1, localhost) e endereços públicos.
 *
 * Vale para o assistente web e para `bin/pbl instalar`. Quem já tem acesso ao servidor por terminal não ganha nada com isso, então
 * `bin/pbl banco-trocar` não passa por aqui.
 */
final class HostDoBanco
{
    public const OK = 'ok';
    public const CONFIRMAR = 'confirmar';
    public const BLOQUEADO = 'bloqueado';

    /** Nomes de serviços de metadados de nuvem, bloqueados mesmo sem resolver o nome. */
    private const NOMES_BLOQUEADOS = ['metadata.google.internal', 'metadata', 'instance-data', 'metadata.azure.com'];

    private const BLOQUEADOS = ['169.254.0.0/16', '0.0.0.0/8', '224.0.0.0/4', '240.0.0.0/4', '100.100.100.200/32', '::/128', 'fe80::/10', 'ff00::/8', 'fd00:ec2::254/128'];
    private const PRIVADOS = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10', '198.18.0.0/15', 'fc00::/7'];
    private const LOCAIS = ['127.0.0.0/8', '::1/128'];

    /**
     * @param (\Closure(string): list<string>)|null $resolver devolve os IPs de um nome; só os testes trocam
     * @return array{estado: string, motivo: string}
     */
    public static function avaliar(string $host, ?\Closure $resolver = null): array
    {
        $host = strtolower(trim($host, " \t\n\r\0\x0B[]"));
        if ($host === '') {
            return ['estado' => self::OK, 'motivo' => ''];
        }
        if (in_array($host, self::NOMES_BLOQUEADOS, true)) {
            return ['estado' => self::BLOQUEADO, 'motivo' => 'é o serviço de metadados da nuvem'];
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ($resolver ?? self::resolver(...))($host);
        $pior = ['estado' => self::OK, 'motivo' => ''];
        foreach ($ips as $ip) {
            $r = self::classificar($ip);
            if ($r['estado'] === self::BLOQUEADO) {
                return $r;
            }
            if ($r['estado'] === self::CONFIRMAR) {
                $pior = $r;
            }
        }

        return $pior;
    }

    /** @return array{estado: string, motivo: string} */
    private static function classificar(string $ip): array
    {
        // IPv4 escrito como IPv6 (::ffff:10.0.0.1): vale o IPv4 de dentro.
        if (preg_match('/^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/i', $ip, $m) === 1) {
            $ip = $m[1];
        }
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return ['estado' => self::BLOQUEADO, 'motivo' => 'não é um endereço válido'];
        }
        foreach (self::BLOQUEADOS as $faixa) {
            if (self::dentro($ip, $faixa)) {
                return ['estado' => self::BLOQUEADO, 'motivo' => "{$ip} é endereço de metadados da nuvem, link-local ou reservado"];
            }
        }
        foreach (self::LOCAIS as $faixa) {
            if (self::dentro($ip, $faixa)) {
                return ['estado' => self::OK, 'motivo' => ''];
            }
        }
        foreach (self::PRIVADOS as $faixa) {
            if (self::dentro($ip, $faixa)) {
                return ['estado' => self::CONFIRMAR, 'motivo' => "{$ip} fica numa rede privada"];
            }
        }

        return ['estado' => self::OK, 'motivo' => ''];
    }

    /** O IP está na faixa CIDR? Compara os bits, sem depender de extensões. */
    private static function dentro(string $ip, string $cidr): bool
    {
        [$base, $bits] = explode('/', $cidr);
        $a = @inet_pton($ip);
        $b = @inet_pton($base);
        if ($a === false || $b === false || strlen($a) !== strlen($b)) {
            return false;
        }
        $bits = (int) $bits;
        $inteiros = intdiv($bits, 8);
        if ($inteiros > 0 && substr($a, 0, $inteiros) !== substr($b, 0, $inteiros)) {
            return false;
        }
        $resto = $bits % 8;
        if ($resto === 0) {
            return true;
        }
        $mascara = (0xFF << (8 - $resto)) & 0xFF;

        return (ord($a[$inteiros]) & $mascara) === (ord($b[$inteiros]) & $mascara);
    }

    /** @return list<string> */
    private static function resolver(string $nome): array
    {
        $ips = [];
        foreach (@gethostbynamel($nome) ?: [] as $v4) {
            $ips[] = $v4;
        }
        foreach (@dns_get_record($nome, DNS_AAAA) ?: [] as $r) {
            if (isset($r['ipv6']) && is_string($r['ipv6'])) {
                $ips[] = $r['ipv6'];
            }
        }

        return $ips;
    }
}
