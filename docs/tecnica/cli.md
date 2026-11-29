# Linha de comando (`bin/pbl`)

No ambiente de desenvolvimento: `make pbl ARGS="<comando> …"`. Em um servidor: `php bin/pbl <comando> …`.

| Comando | O que faz |
|---|---|
| `versao` | mostra a versão do PBL4 (`Pbl\Versao::ATUAL`) |
| `instalar [--nome=…] [--host=…]` | cria `dados/`, o banco SQLite, copia a pele básica e cria um site de exemplo. Recusa rodar duas vezes (trava `dados/config/instalado.lock`) |
| `publicar` | (em lotes, com progresso, pela mesma fila do painel e do cron; retoma uma republicação já começada) renderiza todas as páginas visíveis de todos os sites para o cache e **remove do cache** o que deixou de estar visível (despublicado, vencido, rascunho) ou ficou órfão (a página de um endereço que mudou) |
| `cron [--listar] [--tarefa=ID] [--orcamento=S]` | **a única linha de cron** (a cada minuto): roda as tarefas do catálogo que venceram e têm trabalho; silencioso se não há nada; sem sobreposição. Veja [cron.md](cron.md) |
| `agendados [--simular]` | aplica a passagem do tempo no cache: põe no ar o que teve a `data_publicacao` liberada e tira o que passou da `data_validade`, republicando o site só se houve mudança. **Idempotente e silencioso** quando não há nada a fazer, feito para o cron (veja abaixo). `--simular` só mostra quantos entrariam e sairiam |
| `sanitizar-html [--simular] [--site=ID] [--limite=N]` | varre e limpa (`HtmlSeguro`) o HTML gravado antes da fase 5g, de qualquer site e qualquer estado (inclusive a lixeira). **Idempotente**; `--simular` só mostra um resumo do que mudaria, sem gravar |
| `modelos [listar\|ativar <nome\|todos>] [--site=ID] [--sem-exemplos]` | lista ou ativa os modelos opcionais (`evento`, `faq`, `destaque`, `bloco`): cria as classes que faltam, os exemplos e os moldes da pele básica. Idempotente ([ADR 0021](../adr/0021-modelos-opcionais.md)) |
| `demo-popular [--site=ID] [--pele=publicare\|basica] [--forcar] [--sem-publicar]` | popula o site com o exemplo do Publicare 4 (apresentação do próprio produto, com a pele `publicare`: páginas, perguntas frequentes, guias atemporais, blocos e destaques, em uma só árvore) e publica; recusa sites com mais de 30 conteúdos sem `--forcar`. Só para desenvolvimento e demonstração |
| `publicare-oficial-carregar [--email-contato=ENDERECO] [--host=HOST] [--site=ID] [--sem-publicar]` | carrega ou atualiza o conteúdo **oficial** do publicare.org (só conteúdo público: sem contas, rascunhos nem aviso de demonstração), idempotente, e publica (sem `--email-contato`, o contato é só pelo GitHub e não há formulário). Procedimento em [site-oficial.md](site-oficial.md) |
| `demo-resetar [--agora] [--simular]` | só em instalação de demo (recusa fora dela): reinicia a demonstração (backup, reinstalação e conteúdo de exemplo). Sem `--agora` só reinicia se a hora marcada já chegou (é o que o cron central faz); `--agora` reinicia já; `--simular` só mostra o que faria |
| `instalar … [--modelos=evento,faq\|todos]` | (opção) ativa modelos opcionais já na instalação |
| `instalar … --banco=sqlite\|mysql\|pgsql [--banco-host=… --banco-porta=… --banco-nome=… --banco-usuario=… --banco-senha-env=VAR --banco-schema=… --banco-tls=…]` | (opção) instala em MySQL, MariaDB ou PostgreSQL: roda o pré-voo do banco (conexão, versão, privilégios, codificação), grava `dados/config/banco.json` (0600) e recusa um banco que já tem um site. A senha vem da variável indicada ou de pergunta oculta, nunca de argumento. Guia: [banco.md](banco.md) |
| `converter-moldes <origem> <destino> [--seguro]` | converte moldes do PBL3 em moldes PBL4 e escreve `RELATORIO.md` |
| `importar-pbl3 --origem-sqlite=ARQ\|--origem-mysql=host/banco [--gravar] [--raiz=N] [--uploads=DIR] …` | importa conteúdo, arquivos, contas e tags de uma base do PBL3 (só leitura na origem; simula sem `--gravar`). Passo a passo em [migrar-do-pbl3](migrar-do-pbl3.md), decisões no [ADR 0027](../adr/0027-importador-pbl3.md) |
| `limpar-uploads [--simular]` | apaga arquivos de propriedade `arquivo`/`imagem` que nenhum objeto, nem versão antiga, referencia mais (carência de 1 hora). `--simular` só mostra o que seria apagado. Pensado para o cron, de vez em quando ([fluxo 7](../fluxos/07-upload-blobs.md), [ADR 0014](../adr/0014-upload-de-arquivos.md)) |

## `usuario`

Contas de serviço (agentes e scripts, sem senha e sem painel): `usuario criar claudim --servico --nome="Claudim"`. Editar conteúdo por comando: [`conteudo`](cli-conteudo.md).

```bash
make pbl ARGS="usuario criar ana --email=ana@exemplo.org --nome='Ana Souza' --admin"   # pede a senha duas vezes (oculta)
make pbl ARGS="usuario conceder bia editor 12"     # bia é editora do objeto 12 e de tudo abaixo dele
make pbl ARGS="usuario acessos bia"
make pbl ARGS="usuario revogar bia 12"
make pbl ARGS="usuario senha bia"
make pbl ARGS="usuario desativar bia"              # e "ativar"
make pbl ARGS="usuario listar"
make pbl ARGS="usuario auditoria"                  # as últimas 50 ações registradas
```

- A senha **nunca** vai em argumento (apareceria no histórico e em `ps`): é pedida de forma oculta e repetida, ou lida da entrada padrão com `--senha-stdin` (`printf '%s\n' "$SENHA" | php bin/pbl usuario criar ana --senha-stdin …`).
- Perfis: `leitor`, `autor`, `editor`. `--admin` cria administrador global (todos os poderes, inclusive contas, domínios e redirecionamentos).
- Cada ação fica na auditoria com o ator `cli`.
- As mesmas operações existem pelo navegador para o administrador geral (`/_pbl/contas`), com regras a mais: a tela não desativa a própria conta nem a última de administrador ativa (a linha de comando não tem essa trava).

## `conta-senha` e `conta-destravar` (recuperação de acesso)

```bash
make pbl ARGS="conta-senha admin --gerar"      # senha aleatória, mostrada uma única vez
make pbl ARGS="conta-senha admin"              # ou pergunta oculta com confirmação (também --senha-stdin)
make pbl ARGS="conta-destravar admin"          # libera o login travado por tentativas erradas
make pbl ARGS="conta-destravar admin --ip=203.0.113.5"
```

`conta-senha` aplica a política de senha, encerra as sessões da conta, destrava o login e audita `senha.trocar` sem a senha. `usuario senha` continua valendo para o dia a dia. Detalhes em [segurança](seguranca.md#senha-perdida-e-login-travado-s-05).

## `conta-recuperar` e `conta-convidar` (links de uso único)

```bash
make pbl ARGS="conta-recuperar bia"            # imprime UMA vez o link de redefinição (30 min); sem SMTP é o caminho
make pbl ARGS="conta-recuperar bia --email"    # envia o link ao e-mail da conta
make pbl ARGS="conta-convidar carlos carlos@exemplo.org --nome='Carlos' --sem-envio"   # cria o convite e imprime o link (72 h)
```

O link é um segredo de uso único: entregue só à pessoa. Os comandos exigem o domínio principal do site (os links o usam) e nunca imprimem senha. Auditoria com ator `cli`.

## `conta-exportar` e `conta-anonimizar` (LGPD)

```bash
make pbl ARGS="conta-exportar bia"                    # JSON com os dados da conta, sem a senha
make pbl ARGS="conta-anonimizar bia"                  # só explica; nada é alterado
make pbl ARGS="conta-anonimizar bia --confirmar"      # anonimiza, sem volta
```

Ver [LGPD](lgpd.md). A retenção da auditoria roda no cron (tarefa `retencao`).

## `dominio` e `redirecionamento`

Os domínios também se gerenciam pelo navegador (`/_pbl/site/{id}/dominios`); aqui ficam os comandos, que também alcançam o redirecionamento de endereços antigos (ainda sem tela).

```bash
make pbl ARGS="dominio listar"
make pbl ARGS="dominio adicionar antigo.exemplo.org --modo=redirecionar"   # 301 para o principal
make pbl ARGS="dominio adicionar apelido.exemplo.org --modo=servir"         # mesmo conteúdo + Link rel=canonical
make pbl ARGS="dominio principal novo.exemplo.org"                          # o principal anterior passa a redirecionar
make pbl ARGS="redirecionamento adicionar /Sistemas/Agenda.PHP https://agenda.exemplo.org/ --codigo=302"
make pbl ARGS="redirecionamento adicionar /antigo /novo --prefixo"          # /antigo/x → /novo/x
make pbl ARGS="redirecionamento listar"
make pbl ARGS="redirecionamento remover 3"
```

- `--site=N` escolhe o site (padrão: o primeiro). O domínio principal não pode ser removido: defina outro antes.
- As mesmas regras também se gerenciam pelo navegador (`/_pbl/site/{id}/redirecionamentos`, só administrador), com aviso de laço e de encadeamento.
- Regras de redirecionamento: origem é um caminho (`/antigo`), destino é um caminho do site ou `https://…`; a regra exata vence a de prefixo, e entre prefixos vence o mais longo. Só valem para endereços que **não** são uma página publicada nem o endereço antigo de um conteúdo. A consulta (`?a=1`) do pedido é mantida.

## `atualizar`, `reverter`, `verificar-atualizacao`, `migrar`, `empacotar`, `assinar`, `gerar-chaves`

`atualizar [--verificar] [--manifesto=ARQ] [--canal=…]` verifica e aplica uma atualização assinada; `reverter [--confirmar]` desfaz uma atualização **já concluída** (sem `--confirmar`, só mostra para qual versão voltaria e o que se perde, sem alterar nada); `verificar-atualizacao` atualiza o cache de 24 h da verificação de versão nova, pensado para o cron (idempotente e silencioso quando não há nada de novo); `migrar` aplica as migrações pendentes; `banco-trocar --para=sqlite|mysql|pgsql [--simular|--voltar] …` copia o site para outro banco, confere tabela a tabela e só então troca o `banco.json` (ADR 0028); `verificar-assinatura ARQUIVO [--assinatura=ARQ] [--canal=…]` (dono) confere `ARQUIVO.sig` contra as chaves públicas embutidas antes de publicar; `empacotar`, `assinar` e `gerar-chaves` (alias `chaves:gerar`) são do dono do projeto: `gerar-chaves --saida=PASTA --nome=uso` grava `uso.privada` (0600) e `uso.publica` e nunca imprime a privada; `assinar ARQUIVO --chave-privada=ARQ` grava `ARQUIVO.sig` e mostra a pública correspondente; `empacotar` aceita `--sem-assinar` (CI), `--canal=teste`, `--nova-chave-de-uso` e `--revogar`. Tudo em [atualização](atualizacao.md). O botão "Atualizar agora" do painel (`/_pbl/atualizacao`) executa este mesmo `atualizar`, e o botão "Voltar atrás" executa `reverter --confirmar`, os dois em segundo plano.

```
*/5 * * * * cd /caminho/do/projeto && php bin/pbl verificar-atualizacao >/dev/null 2>&1
```

## `converter-moldes`

```bash
make pbl ARGS="converter-moldes /caminho/do/site/html dados/peles/minha-pele"
```

- Lê arquivos `.php`, `.pbl`, `.html`, `.htm` com tags `<@…@>` (e os moldes sem tags que algum outro inclua).
- `--seguro` converte o `eco` do PBL3 (que não escapava HTML) para `eco` (que escapa) em vez de `ecocru`.
- Nunca escreve fora da pasta de destino nem através de link simbólico.
- O `RELATORIO.md` lista, por molde, o que foi convertido, o que exige revisão (`<@-- REVISAR … --@>` no próprio arquivo), campos de classe que precisam ser indexáveis e moldes incluídos que não existem na origem.
- Código de saída diferente de zero se algum resultado for rejeitado pelo parser do PBL4.

Regras completas de conversão: [linguagem-pbl4.md](../linguagem-pbl4.md#conversor-de-moldes-pbl3--pbl4).

## Quando a página aparece para o visitante

`publicar` é o que grava as páginas no cache. Páginas com `data_validade` ganham um arquivo `.expira` ao lado e deixam de ser servidas quando a data passa, mesmo sem nova publicação. Para algo entrar no ar numa data futura (`data_publicacao`), é preciso rodar `publicar` ou **`agendados`** depois dessa data.

## `agendados` (publicação por data)

> Desde o [ADR 0023](../adr/0023-cron-central-e-republicacao-em-lotes.md), prefira a linha única `bin/pbl cron` ([cron.md](cron.md)), que inclui esta tarefa. O comando abaixo continua funcionando.

Datas de publicação e de validade são sempre gravadas em UTC (ISO 8601). A consulta pública e os moldes só enxergam o que está dentro da vigência, mas a **página pronta** só existe no cache depois de publicada; `agendados` fecha essa lacuna: compara o banco com o cache (`Publicador::pendentes`) e, se algo deveria estar no ar e não está (ou o contrário), republica o site inteiro (assim as listas dos pais também mudam). Sem pendências não grava nada, então pode rodar com frequência. Exemplo de cron a cada 5 minutos, a partir da raiz do projeto:

```
*/5 * * * * cd /caminho/do/projeto && php bin/pbl agendados >/dev/null 2>&1
```

Quando o comando age, escreve uma linha por site (`Meu Site: 1 entrou(aram) no ar, 0 saiu(saíram) do ar; site republicado`); `--simular` mostra o que mudaria sem publicar. Código de saída diferente de zero se algo falhar.

## `sanitizar-html` (varredura do HTML gravado antes da fase 5g)

A limpeza de `html` por lista de permissões (`HtmlSeguro`; a lista inclui, desde o editor de texto rico — [ADR 0020](../adr/0020-editor-de-texto-rico.md) —, tabelas completas e `style` limitado a alinhamento e tamanho do texto, e remove lixo de Word/Google Docs) só passou a rodar na gravação a partir da fase 5g: conteúdo gravado antes disso, ou trazido de fora sem passar pela gravação normal, podia continuar guardando marcação perigosa (`script`, `on*`, `javascript:`…). Este comando varre tudo isso de uma vez:

```bash
make pbl ARGS="sanitizar-html --simular"             # só mostra o que mudaria
make pbl ARGS="sanitizar-html"                        # limpa e grava
make pbl ARGS="sanitizar-html --site=2"               # só um site
make pbl ARGS="sanitizar-html --limite=500"           # tamanho do lote lido do banco por vez (padrão 200)
```

- Alcança **todo objeto, de qualquer site e qualquer estado** — publicado, privado, rejeitado, submetido ou na lixeira: o valor html continua gravado mesmo fora do ar, e um dia pode voltar a aparecer (restaurar uma versão, publicar, tirar da lixeira).
- Lê o banco **em lotes**, sem carregar todos os objetos na memória de uma vez; `--limite` ajusta o tamanho de cada lote (não muda o resultado, só o uso de memória).
- Quando a limpeza muda o campo, grava uma **nova versão** pelo caminho normal do repositório (autoria "sistema", auditoria só com o nome do campo e o id do objeto — nunca o conteúdo). Nada é sobrescrito sem versão: o histórico continua inteiro.
- `--simular` não grava nada; mostra, por objeto e campo, um resumo do que seria retirado (tags e atributos, por nome, e o tamanho antes/depois em bytes) — nunca o HTML inteiro.
- Ao fim, cada site com objeto alterado tem o cache inteiro refeito (uma vez por site, como `bin/pbl publicar`), já que o conteúdo pode aparecer em qualquer página. Se isso falhar, o comando conta erro e sai com código diferente de zero; rode `bin/pbl publicar` ou repita o comando.
- **Idempotente**: como a própria limpeza é idempotente, rodar de novo depois não encontra mais nada para mudar.
- Usa a mesma trava de `atualizar`/`reverter` (`dados/atualizacao.lock`): não roda ao mesmo tempo que uma atualização do PBL4.
- Código de saída diferente de zero se algum objeto falhar (por exemplo, um campo obrigatório que ficaria vazio depois da limpeza); o resumo final mostra quantos foram varridos, alterados e com erro.
