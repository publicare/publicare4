<?php

declare(strict_types=1);

namespace Pbl\Testes\Banco;

use Pbl\Banco\HostDoBanco;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Política do endereço do servidor de banco no instalador (ADR 0028, D13): bloqueia metadados e link-local, confirma rede privada. */
final class HostDoBancoTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function enderecos(): array
    {
        return [
            'metadados AWS/GCP/Azure' => ['169.254.169.254', HostDoBanco::BLOQUEADO],
            'link-local IPv4' => ['169.254.10.20', HostDoBanco::BLOQUEADO],
            'metadados Alibaba' => ['100.100.100.200', HostDoBanco::BLOQUEADO],
            'link-local IPv6' => ['fe80::1', HostDoBanco::BLOQUEADO],
            'metadados AWS IPv6' => ['fd00:ec2::254', HostDoBanco::BLOQUEADO],
            'este host' => ['0.0.0.0', HostDoBanco::BLOQUEADO],
            'multicast' => ['224.0.0.1', HostDoBanco::BLOQUEADO],
            'nome de metadados' => ['metadata.google.internal', HostDoBanco::BLOQUEADO],
            'IPv4 mapeado em IPv6 de metadados' => ['::ffff:169.254.169.254', HostDoBanco::BLOQUEADO],
            'rede privada 10/8' => ['10.0.0.5', HostDoBanco::CONFIRMAR],
            'rede privada 172.16/12' => ['172.20.1.1', HostDoBanco::CONFIRMAR],
            'rede privada 192.168/16' => ['192.168.1.10', HostDoBanco::CONFIRMAR],
            'CGNAT' => ['100.64.0.1', HostDoBanco::CONFIRMAR],
            'privada IPv6' => ['fd12:3456::1', HostDoBanco::CONFIRMAR],
            'privada mapeada em IPv6' => ['::ffff:10.1.2.3', HostDoBanco::CONFIRMAR],
            'a própria máquina' => ['127.0.0.1', HostDoBanco::OK],
            'a própria máquina IPv6' => ['::1', HostDoBanco::OK],
            'público' => ['8.8.8.8', HostDoBanco::OK],
            'público IPv6' => ['2606:4700:4700::1111', HostDoBanco::OK],
            'fora das faixas (172.32)' => ['172.32.0.1', HostDoBanco::OK],
            'vazio (SQLite)' => ['', HostDoBanco::OK],
        ];
    }

    #[DataProvider('enderecos')]
    public function testClassificaOEndereco(string $host, string $esperado): void
    {
        self::assertSame($esperado, HostDoBanco::avaliar($host)['estado'], $host);
    }

    public function testNomeQueResolvePeloPiorDosIps(): void
    {
        $dns = static fn (string $nome): array => ['8.8.8.8', '169.254.169.254'];
        self::assertSame(HostDoBanco::BLOQUEADO, HostDoBanco::avaliar('banco.exemplo.org', $dns)['estado'], 'um IP de metadados entre os resolvidos bloqueia');
        $privado = static fn (string $nome): array => ['8.8.8.8', '10.0.0.9'];
        self::assertSame(HostDoBanco::CONFIRMAR, HostDoBanco::avaliar('banco.exemplo.org', $privado)['estado']);
        $publico = static fn (string $nome): array => ['203.0.113.7'];
        self::assertSame(HostDoBanco::OK, HostDoBanco::avaliar('banco.exemplo.org', $publico)['estado']);
    }

    public function testNomeQueNaoResolveNaoBloqueia(): void
    {
        self::assertSame(HostDoBanco::OK, HostDoBanco::avaliar('nao-existe.exemplo.org', static fn (string $n): array => [])['estado'], 'a conexão falha depois, com mensagem própria');
    }

    public function testEspacosEColchetesSaoIgnorados(): void
    {
        self::assertSame(HostDoBanco::BLOQUEADO, HostDoBanco::avaliar(' [fe80::1] ')['estado']);
        self::assertSame(HostDoBanco::BLOQUEADO, HostDoBanco::avaliar('METADATA.GOOGLE.INTERNAL')['estado']);
    }

    public function testMensagemDizOPorqueSemDadosSensiveis(): void
    {
        $r = HostDoBanco::avaliar('169.254.169.254');
        self::assertStringContainsString('metadados', $r['motivo']);
    }
}
