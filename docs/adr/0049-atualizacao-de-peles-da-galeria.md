# ADR 0049 — Atualização de peles da galeria

Status: aceito em 2026-12-01. Fecha o ciclo do [ADR 0048](0048-galeria-de-peles.md) (galeria) com a "personalização sem perder atualizações" do [ADR 0007](0007-galeria-pacotes-peles.md), item 7.

## Decisão

1. **Origem registrada.** Instalar da galeria grava `dados/peles/<pele>/.origem.json`: origem, id, versão e o SHA-256 de cada arquivo **como veio** (`pele.json`, moldes, `assets/`). O arquivo não entra em cópia nem em pacote.
2. **Aviso.** A tela da galeria lista as peles instaladas cuja versão no catálogo assinado é maior (`version_compare`), com o botão **Atualizar**. Não há consulta ao servidor ao abrir a lista de peles.
3. **Atualizar, arquivo por arquivo**, comparando o disco com o que veio e com a versão nova:
   - **igual ao que veio** (não personalizado): trocado pela versão nova. Moldes passam pelo `GerenciadorDePeles` (ficam no histórico, dá para voltar); o resto vai antes para `.anterior/`;
   - **novo na versão nova**: entra; **removido na nova**: some se não foi mexido;
   - **alterado pela administração**: **nunca é sobrescrito**. Se a versão nova dele difere da que veio, ela espera em `.atualizacao/` (pendência); se a nova é igual à antiga, não há o que decidir;
   - **apagado pela administração**: continua apagado.
4. **Pendências.** `Peles › <pele> › Atualização` mostra, por arquivo, a diferença (a mesma do histórico de modelos) entre o seu e o novo, e dois botões: **Usar a versão nova** (confere o molde, grava com histórico, pede a senha) ou **Manter o meu** (descarta a pendência). A lista de peles mostra quantos arquivos esperam.
5. **Conferência antes de tocar em nada.** O pacote novo passa pela mesma validação de uma importação, numa pasta temporária (`importar(…, soValidar: true)`), e pelas conferências de assinatura, tamanho e SHA-256 do catálogo. Pacote ruim não altera a pele.
6. **Segurança.** Só quem administra o site, CSRF e origem, senha (modo elevado), auditoria (`pele.galeria.atualizar`, `pele.atualizacao.usar`).

## Fora do escopo

Atualização automática (sem o clique), mesclagem de texto dentro de um arquivo alterado (hoje a escolha é por arquivo) e aviso por e-mail. Para o futuro mercado de peles (ADR 0008), este é o contrato: versão no catálogo, hashes do que veio, e a administração decide o que vale.
