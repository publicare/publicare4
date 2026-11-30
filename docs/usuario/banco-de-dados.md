---
titulo: Banco de dados
resumo: Qual banco o Publicare usa, como escolher na instalação, ver o estado pelo painel e passar o site de um banco para outro.
capitulo: manutencao
ordem: 25
publico: administrador
---

# Banco de dados

O Publicare guarda o conteúdo, as contas e as configurações num banco de dados. Por padrão é um **arquivo SQLite**, que não precisa de servidor nem de senha. Outros bancos (MySQL, MariaDB e PostgreSQL) ainda estão em teste, previstos para uma versão futura. Já funcionam e são testados a cada mudança, mas não use em site de verdade sem apoio técnico.

## Escolher o banco na instalação

No assistente de instalação, o passo **Banco de dados** já vem com o SQLite marcado. Para outro banco, escolha o tipo e preencha servidor, porta, nome do banco, usuário e senha. O banco precisa existir e estar vazio, e o usuário precisa poder criar, alterar e apagar tabelas nele.

Antes de instalar, o Publicare confere a conexão, a versão do servidor, as permissões do usuário e a codificação. Se algo falhar, ele diz o quê, e nada é gravado. A senha do banco fica só no servidor, no arquivo `dados/config/banco.json`, com acesso restrito ao dono, e nunca volta para a tela.

Pelo terminal:

```bash
php bin/pbl instalar --banco=BANCO --banco-host=SERVIDOR --banco-nome=NOME --banco-usuario=USUARIO
```

O comando pergunta a senha do banco de forma oculta. Em scripts, use `--banco-senha-env=VARIAVEL` para ler a senha de uma variável de ambiente. Troque `BANCO` por `sqlite`, `mysql` (também serve para MariaDB) ou `pgsql`.

## Ver o banco pelo painel

No menu **Sistema**, abra **Banco de dados** (só administradores). A tela mostra qual banco o site usa, onde ele está, em que versão do esquema e o resultado da conferência. O botão **Verificar agora** repete a conferência completa, criando e apagando uma tabela de teste para checar as permissões. A tela só mostra: o banco muda pela linha de comando.

## Passar o site para outro banco

O comando `bin/pbl banco-trocar` copia todo o conteúdo para outro banco, confere tabela por tabela e só então aponta o site para o banco novo. Faça antes uma cópia de segurança.

```bash
# 1. Só conferir: mostra o que seria copiado e não grava nada
php bin/pbl banco-trocar --simular --para=BANCO --host=SERVIDOR --nome=NOME --usuario=USUARIO
# 2. Trocar de verdade (pede a senha do banco novo)
php bin/pbl banco-trocar --para=BANCO --host=SERVIDOR --nome=NOME --usuario=USUARIO
```

O banco novo precisa existir e estar vazio. Durante a cópia o site fica em manutenção. Se a conferência achar qualquer diferença, nada é trocado.

O banco antigo não é alterado. Guarde-o por alguns dias. Para voltar, use `bin/pbl banco-trocar --voltar`: o que foi gravado no banco novo depois da troca não volta para o antigo.

Se o banco é definido por variáveis de ambiente (`PBL_BANCO_*`), o comando recusa: tire as variáveis antes.

## Cópia de segurança e atualização

Funcionam com qualquer banco. O banco vai para um arquivo SQLite dentro do pacote de cópia, e a restauração devolve o conteúdo ao banco em uso. A atualização guarda uma cópia do mesmo jeito antes de migrar. Veja [Cópias de segurança](copias-de-seguranca.md) e [Como atualizar o PBL4](atualizar.md).

## Se algo der errado

- **"O usuário do banco não consegue criar tabela":** dê ao usuário permissão de criar, alterar e apagar tabelas no banco do site. Em hospedagem com painel, é nas permissões do usuário do banco.
- **"Falta a extensão":** peça à hospedagem para ativar `pdo_mysql` (MySQL e MariaDB) ou `pdo_pgsql` (PostgreSQL).
- **"Versão antiga demais":** a conferência mostra a versão mínima de cada banco.
- **PostgreSQL sem UTF8:** crie o banco com codificação UTF8.
- **Endereço não permitido:** o instalador recusa endereços de metadados da nuvem e de rede local do servidor. Para um servidor em rede privada (10.x, 172.16 a 31.x, 192.168.x), confirme no assistente que o servidor é da sua rede, ou use `--banco-aceitar-rede-privada` no terminal.
- **Muitos testes de conexão:** o assistente aceita poucos testes em sequência. Espere alguns minutos.
- **Site fora do ar por um momento:** o banco não respondeu. As páginas voltam sozinhas quando ele voltar.
