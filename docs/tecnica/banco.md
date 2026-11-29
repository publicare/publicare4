# Banco de dados: configuração, dialetos e cópia

Guia técnico do suporte a SQLite, MySQL, MariaDB e PostgreSQL ([ADR 0028](../adr/0028-suporte-mysql-postgresql.md)). Para quem administra, o guia do manual é [Banco de dados](../usuario/banco-de-dados.md). Estado: pronto e testado no CI nos quatro bancos, ainda em teste e previsto para a 0.2.

## Onde o banco é configurado

1. Variáveis de ambiente `PBL_BANCO_DRIVER` (`sqlite`, `mysql` ou `pgsql`), `PBL_BANCO_HOST`, `PBL_BANCO_PORTA`, `PBL_BANCO_NOME`, `PBL_BANCO_USUARIO`, `PBL_BANCO_SENHA`, `PBL_BANCO_SCHEMA`, `PBL_BANCO_TLS` e `PBL_BANCO_MODO_SIMPLES`. Vencem o arquivo.
2. `dados/config/banco.json` (0600, gravado de forma atômica). Sem ele e sem variáveis, vale o SQLite em `dados/pbl4.sqlite`.

O campo `modo_simples` existe no `banco.json`, mas está reservado para o usuário de banco separado para migrações (D4, depois da 0.2) e hoje não muda nada: um só usuário, com permissão de DDL, faz tudo.

A senha nunca é mostrada em tela, log nem mensagem de erro: o `ConfigBanco` a guarda só em memória e o `ErroDeConexao` traz uma frase em português, sem o texto do driver.

## Dialetos

O SQL específico de cada banco mora em `Pbl\Banco\Dialeto\*` (e a cópia do SQLite em `Pbl\Banco\Copia`). Fora deles, um teste de arquitetura (`SqlPortavelTest`) proíbe `PRAGMA`, `INSERT OR`, `ON CONFLICT` e afins. O DDL das migrações usa a API de esquema do DBAL; as tabelas do MySQL e do MariaDB nascem em `utf8mb4_bin` e InnoDB (`EsquemaPortavel`), para o texto continuar distinguindo maiúsculas e acentos como no SQLite. Versões mínimas: MySQL 8.0, MariaDB 10.6 e PostgreSQL 14 (o CI testa MySQL 8.4, MariaDB 10.11 e PostgreSQL 16).

O `Migrador` trava a migração com um lock nomeado nos bancos de servidor, roda cada migração numa transação onde o DDL é transacional (SQLite e PostgreSQL) e, no MySQL e no MariaDB, registra a versão só depois de aplicar.

## Pré-voo

`Pbl\Banco\PreVoo::verificar()` confere a extensão do PHP, a conexão, a versão do servidor, a codificação, a ordenação (só aviso, no PostgreSQL) e os privilégios (cria, grava, altera e apaga uma tabela `pbl_prevoo_*`).

`Pbl\Banco\HostDoBanco` decide quais endereços o instalador aceita testar (D13): bloqueia metadados de nuvem, link-local e reservados; pede confirmação para rede privada; aceita a própria máquina e endereços públicos. O assistente web ainda limita os testes de conexão a 8 por 10 minutos (`LimiteDeTestesDeBanco`). É usado pelo assistente de instalação, por `bin/pbl instalar --banco=...` (via `PreparoDeBanco`) e pela tela **Banco de dados** do painel.

## Cópia entre bancos e cópia de segurança

O `CopiadorDeTabelas` copia o conteúdo em qualquer direção entre os quatro bancos, preservando os ids, reposicionando as sequências do PostgreSQL e conferindo cada tabela por contagem e impressão digital (soma de hashes, que não depende da ordem). Dois usos:

- `bin/pbl banco-trocar` (`TrocaDeBanco`): copia, confere e só então grava o `banco.json`; `--voltar` devolve a configuração anterior.
- O `InstantaneoDeBanco`, base da cópia de segurança, da atualização e da volta atrás: o instantâneo é sempre um arquivo SQLite. Em MySQL, MariaDB e PostgreSQL o banco é copiado para um SQLite novo, migrado até a mesma versão do esquema; restaurar apaga só as tabelas do Publicare e recria o esquema na versão da cópia.

## Quando o banco cai

Com o banco de servidor fora do ar, o site (páginas públicas e painel) responde 503 com `Retry-After: 30` e uma página curta, sem detalhe do driver. As páginas públicas dependem do banco para achar o site pelo domínio, então não servem do cache nessa situação.

## Testes

A cada PR roda MySQL 8.4, MariaDB 10.11 e PostgreSQL 16. Toda segunda-feira, o workflow `versoes-antigas.yml` roda a suíte inteira nas versões mínimas: MySQL 8.0, MariaDB 11.4 e PostgreSQL 14.

Os testes do grupo `contrato-dialeto` rodam no banco de `PBL_BANCO_*` (ou num SQLite temporário). A suíte inteira roda assim no CI, em jobs por banco (`.github/workflows/ci.yml`, job `suite-banco`); testes que dependem do arquivo SQLite (demonstração, restauração de arquivo) são pulados nos bancos de servidor. Local: suba o banco num contêiner e rode, por exemplo, `PBL_BANCO_DRIVER=mysql PBL_BANCO_HOST=... PBL_BANCO_NOME=... PBL_BANCO_USUARIO=... PBL_BANCO_SENHA=... vendor/bin/phpunit`. Os testes zeram o banco de servidor antes de cada teste (`ExtensaoBancoDeServidor`), então use um banco descartável.
