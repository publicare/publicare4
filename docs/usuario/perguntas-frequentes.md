---
titulo: Perguntas frequentes
resumo: Respostas curtas para as dúvidas mais comuns: custo, requisitos, formulários, busca e mais.
capitulo: consulta
ordem: 30
publico: editor, administrador, desenvolvedor, contribuidor
---

# Perguntas frequentes

## É grátis?

Sim. O Publicare é software livre, com licença Apache-2.0 (o Publicare 3 é MIT): pode usar, estudar, modificar e distribuir sem pagar. Você só paga o que for seu: hospedagem e domínio. (Peles ou serviços opcionais de terceiros, se existirem no futuro, podem ser pagos; o programa em si e o que ele precisa para funcionar continuam livres.)

## Preciso saber programar?

O objetivo do projeto é que **não**: criar páginas, tipos de conteúdo, menus e formulários será por tela, sem código. As telas do painel cobrem o dia a dia (veja os [primeiros passos](primeiros-passos.md)). Mexer na aparência, as peles, ainda pede conhecimento técnico: peça ajuda a um desenvolvedor.

## Como instalo?

Pelo navegador, com um assistente: veja [Como instalar](instalar.md). O instalador baixa e confere o pacote por você.

## Onde posso hospedar?

Funciona em servidores **Apache** (a maioria das hospedagens compartilhadas) e **nginx**, ambos testados. A meta é uma hospedagem comum, daquelas que oferecem PHP e permitem enviar arquivos, sem terminal. Os requisitos são uma versão recente do PHP (a lista de requisitos do instalador mostra qual) e um banco de dados: o SQLite, que não precisa de servidor. MySQL e PostgreSQL ainda não são suportados (estão previstos para o futuro). Painéis como Hestia/VestaCP, que restringem o PHP à pasta do domínio (`open_basedir`), também funcionam: veja a seção correspondente em [Como instalar](instalar.md).

## E o meu site feito no Publicare antigo?

Há dois caminhos em andamento:

1. **Moldes (a aparência)**: já existe um conversor que lê os moldes do Publicare antigo e gera os do novo, com um relatório do que precisa de revisão manual. Moldes antigos costumam misturar código PHP, e esse trecho **não** é aceito no novo (por segurança); o relatório mostra onde.
2. **Conteúdo (páginas, usuários, arquivos)**: um importador está planejado. Ele vai preservar os números e endereços dos conteúdos, para que os links existentes não quebrem.

Enquanto isso, seu site antigo continua funcionando como está.

## Os endereços (links) do meu site vão quebrar?

A regra do projeto é que **não**. Já funciona assim: quando você muda o endereço de uma página, o endereço antigo passa a levar automaticamente ao novo (redirecionamento permanente). Endereços já divulgados são tratados como compromisso: o plano inclui domínios antigos, histórico de endereços e redirecionamentos. A virada de um site só deve ser feita quando todos os endereços tiverem destino.

## Quem pode editar o quê?

Cada pessoa recebe um **papel numa seção** do site: leitor (só vê), autor (cria e edita o que ele mesmo criou) ou editor (edita tudo, publica e apaga). O papel vale também para tudo dentro da seção, e se a pessoa tiver papéis diferentes em níveis diferentes, vale o mais forte. Só o administrador geral cuida de contas, domínios e aparência. As senhas são guardadas de forma que nem a equipe consegue lê-las. Hoje as contas e os papéis se criam por linha de comando. No painel, cada pessoa só vê as seções que recebeu. O servidor confere o papel em cada pedido; esconder o botão não basta.

## Como o login é protegido?

A senha é guardada de um jeito que nem a equipe consegue ler. Cada login abre uma sessão nova, que vence após 12 horas ou por inatividade. Depois de algumas senhas erradas, o login espera antes de aceitar outra tentativa (até 15 minutos, mesmo trocando de navegador). Os formulários são protegidos contra pedidos forjados por outros sites. A mensagem de erro é a mesma para login inexistente e para senha errada, para não revelar quem tem conta. Ative sempre o HTTPS no site.

## Perdi a senha do administrador (ou o login ficou travado). E agora?

Quem cuida do servidor resolve pela linha de comando, na pasta do PBL4: `bin/pbl conta-senha SEU_LOGIN --gerar`. Isso cria uma senha nova e a mostra uma única vez. Anote em lugar seguro e troque depois, se quiser. Se só ficou travado por tentativas erradas, `bin/pbl conta-destravar SEU_LOGIN` libera sem mudar a senha. Não existe recuperação por e-mail nem pelo navegador.

## O que já dá para fazer pela administração?

Entre em `/_pbl/` com seu login. Você vê os sites e as seções que pode acessar e anda pelas páginas, inclusive as que ainda não estão no ar. A lista de conteúdo ordena por peso, título ou data e filtra por tipo e estado. Conforme o seu papel, você também:

- **cria** conteúdo dentro de uma página (escolhe entre os tipos que ela aceita e preenche os campos); o conteúdo novo começa fora do ar;
- **edita** todos os campos (título, descrição, endereço, peso e os campos do tipo; os obrigatórios precisam ser preenchidos);
- **publica ou tira do ar**, com data para entrar e para sair (editor). Data futura aparece como "agendado"; a página entra no ar quando o servidor roda `bin/pbl agendados`, de preferência a cada poucos minutos, no cron;
- **move** um conteúdo, com tudo o que está dentro dele, escolhendo o novo lugar na árvore, ou o manda para a **lixeira** (editor). Da lixeira dá para tirar de volta;
- vê o **histórico** e volta a uma versão antiga (isso cria uma versão nova; nada se perde).

Ao salvar, a página no ar já mostra a mudança. Se outra pessoa salvou o mesmo conteúdo enquanto você mexia, aparece um aviso e nada é sobrescrito sem você decidir. O administrador também cuida dos **tipos de conteúdo** (veja abaixo). O administrador também cuida das **contas** e dos **domínios** (veja abaixo) e edita os **redirecionamentos** e as **peles** de cada site. Nas peles, ele edita o texto dos moldes com a sintaxe conferida antes de salvar, vê o histórico com a diferença entre versões, volta a uma versão antiga e salva rascunho com pré-visualização.

## Colei HTML num campo e ele mudou. Por quê?

Campos de HTML são **limpos ao salvar**: ficam só marcações comuns e seguras (parágrafos, títulos, listas, tabelas, citações, links e imagens). Scripts, estilos, formulários, `iframe`, eventos (como `onclick`) e links `javascript:` são removidos, para que um texto colado não possa atacar quem visita o site. O visual das páginas vem da pele, não do campo. Isso vale também para quem grava pela linha de comando.

## Programei uma publicação para o futuro e nada aconteceu. E agora?

O servidor precisa rodar `bin/pbl agendados` de tempos em tempos (por exemplo, a cada 5 minutos, no agendador "cron" da hospedagem). O comando não faz nada se não houver o que mudar. Sem ele, o conteúdo agendado só entra quando alguém rodar `bin/pbl publicar`. Veja a [linha de comando](../tecnica/cli.md).

## Como crio um tipo de conteúdo novo (por exemplo, "Evento")?

Se você é administrador, clique em **Tipos de conteúdo** na barra da administração e em **Novo tipo de conteúdo**. Dê um nome técnico (minúsculas, como `evento`) e uma descrição; depois adicione os campos (data, local…), um de cada vez. Para cada campo você escolhe o rótulo que a equipe vai ver, o tipo, a ordem e se é obrigatório. Os tipos valem para todos os sites da instalação.

## Posso apagar um campo ou mudar o tipo dele?

Se nenhum conteúdo tem valor nesse campo, sim. Se já tem, o Publicare **não deixa apagar nem trocar o tipo**, para nada se perder. Você pode **arquivar** o campo: ele sai dos formulários, os valores ficam guardados e dá para voltar atrás. Se precisar de outro tipo, crie um campo novo. Antes de arquivar, a tela mostra quantos conteúdos têm valor. Um tipo de conteúdo inteiro só pode ser apagado quando nenhum conteúdo o usa.

## Posso trocar o domínio do meu site sem perder os links?

Pode. O site pode ter vários domínios: o antigo continua funcionando e leva ao novo (redirecionamento permanente) ou mostra o mesmo conteúdo avisando qual é o oficial. Endereços de sistemas que acabaram também podem ser redirecionados. Quem administra o site faz isso pelo navegador: no painel, ao lado do nome do site, clique em **Domínios**. Você pode adicionar um domínio como alias (mostra o mesmo conteúdo) ou como redirecionador (leva ao principal), escolher qual é o **principal**, trocar um domínio entre alias e redirecionador e remover os que não servem mais. O domínio principal não se remove (escolha outro antes), e o endereço pelo qual você está acessando também não. O DNS e o certificado do domínio novo precisam estar apontados para a hospedagem; isso se faz fora do Publicare. O redirecionamento de endereços antigos que não são páginas é cadastrado em **Redirecionamentos**, no mesmo painel (ou por linha de comando).

## Como crio uma conta para alguém da equipe?

Se você é administrador, clique em **Contas** e depois em **Nova conta**. Informe login (não muda depois), nome, e-mail e uma senha de pelo menos 10 caracteres, sem nada óbvio. Abra a conta para: dar um **papel numa seção** (leitor, autor ou editor, pelo número da seção); editar nome e e-mail; tornar a pessoa administradora; **redefinir a senha** (ela sai de todas as sessões); ou **desativar** a conta (a pessoa não entra mais, e nada do que ela fez se perde). Você não pode desativar a própria conta nem tirar a sua marca de administrador, e a última conta de administrador ativa fica sempre protegida.

## Como atualizo o PBL4 pelo painel?

Se você é administrador, clique em **Atualização** na barra: a tela mostra a versão instalada e se há uma nova. Para aplicar, digite sua senha de novo, marque a confirmação e clique em **Atualizar agora**; a atualização roda em segundo plano e você acompanha recarregando a página. É preciso antes configurar o endereço das atualizações (`dados/config/atualizacao.json`), e a tela só funciona depois que o PBL4 trouxer uma chave de assinatura (ainda não traz: ela avisa isso). Se a atualização falhar, o código anterior volta sozinho. Detalhes em [como atualizar](atualizar.md).

## É seguro?

Segurança é critério de aceite do projeto. As peles rodam em ambiente restrito, o texto é protegido contra injeção de HTML, as entradas são validadas e há testes automáticos a cada mudança. Isso não dispensa as boas práticas de quem administra (senhas fortes, atualizações em dia, cópia de segurança). Se achar uma falha, veja a [política de segurança](../../SECURITY.md).

## A busca ignora maiúsculas e acentos?

Sim. Procurar por `presidencia` acha `Presidência`, e `ORGAO` acha `órgão`.

## Como funciona a busca por várias palavras?

Todas as palavras digitadas precisam aparecer (em qualquer ordem) no título, na descrição ou no texto da página. Vale o começo da palavra (`presid` acha `Presidência`), e o plural acha o singular (`ações` acha `ação`, `casas` acha `casa`). Os resultados vêm com os melhores primeiro: título pesa mais que descrição, que pesa mais que o texto, e a palavra inteira pesa mais que só o começo. Palavras como "de", "da" e "para" são ignoradas, e a busca olha no máximo as 8 primeiras palavras. Ainda não corrige erros de digitação (`Fernandha` não acha `Fernanda`): isso está planejado.

## Como recebo inscrições ou mensagens de visitantes?

Com um **formulário público**. Crie (ou use) o tipo de conteúdo do envio, por exemplo `inscricao`, com os campos que quiser e quais são obrigatórios. Crie uma seção para guardar os envios. No site, crie um conteúdo do tipo `formulario` e diga qual é a seção, qual é o tipo e quais campos mostrar. Na pele, o comando `<@formulario@>` desenha o formulário. Cada envio chega **privado**; você vê a lista em "Envios recebidos" na tela do formulário e aprova publicando (ou apaga o que for lixo). Ele não precisa de JavaScript e se protege de robôs, de envios em massa e de conteúdo perigoso. Ainda **não** há aviso por e-mail, etapas de aprovação, anexos nem cadastro de participante; as decisões estão no [ADR 0013](../adr/0013-formularios-publicos.md).

## Como fico sabendo das novidades?

Pelo [CHANGELOG](../../CHANGELOG.md) e pelas *releases* em <https://github.com/publicare/publicare4/releases>. Clique em "Watch", depois em "Custom" e "Releases" no GitHub.

## Posso ajudar?

Pode e é bem-vindo, mesmo sem programar: testar, relatar problemas, escrever e revisar documentação, sugerir ideias. O projeto é aberto e o código público fica em <https://github.com/publicare/publicare4>.
