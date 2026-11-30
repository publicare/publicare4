# ADR 0046 — Editor de peles: arquivos, cópia e pacote

Status: aceito em 2026-11-30. Parte do [ADR 0007](0007-galeria-pacotes-peles.md) (pacote de pele), sem galeria nem pele filha.

## Contexto

O painel editava só os moldes `.pbl` de uma pele (ADR 0012, fases 5e e 5j). Para ter uma pele própria era preciso entrar no servidor: copiar a pasta, trocar CSS e imagens por FTP. O ADR 0007 prevê pacote `.zip`, galeria assinada e pele filha. Para a 0.2 basta o miolo: **ter uma pele sua, editar tudo pelo painel e levar para outro site**.

## Decisão

1. **Arquivos de apoio** (`dados/peles/<pele>/assets/…`): listar, enviar, apagar e, para CSS e JS, editar no painel. `ArquivosDePele` é a porta de escrita: nome ancorado (até 4 níveis, sem `..`), extensão da lista do `AssetsDePele`, imagens e fontes conferidas pelos primeiros bytes, SVG sem script, texto em UTF-8, limites (2 MB por arquivo, 500 mil bytes de texto, 300 arquivos, 30 MB por pele), sem link simbólico, gravação atômica. Antes de sobrescrever um texto a versão antiga vai para `<pele>/.anterior/`; uma troca volta a ela. Não há histórico completo como nos moldes (decisão de custo: um nível de desfazer cobre o erro comum).
2. **Cópia**: `PacoteDePele::copiar` cria uma pele nova com moldes, `pele.json` e assets (sem histórico, rascunhos nem `.anterior`). É o caminho de "personalizar sem perder atualizações": as peles do produto seguem atualizáveis, a cópia é do dono.
3. **Pacote `.zip`**: `pele.json` (formato 1: `id`, `nome`, `versao`, `autor`, `licenca`, `pbl_minimo`, `arquivos` com SHA-256) + moldes + `assets/`. Exportar monta o manifesto. Importar lê o zip **sem extrair**, recusa nome absoluto, `..`, barra invertida, link, tipo fora da lista e tamanho/quantidade acima do limite; confere os hashes do manifesto; passa cada molde pelo compilador (que não executa); monta numa pasta temporária (`zz-importando-…`) e só então renomeia. **Nunca sobrescreve uma pele existente.** Pacote sem assinatura: a tela avisa.
4. **Segurança das telas**: só quem administra o site, CSRF e origem em todo POST, senha (modo elevado) em toda gravação, auditoria só com ids e nomes validados (`pele.arquivo.*`, `pele.copiar`, `pele.exportar`, `pele.importar`).
5. **Fora do escopo** (continuam planejados): galeria/catálogo assinado, instalação por URL, mapeamento de campos, pele filha com diff de atualização, histórico completo dos assets, prévia de CSS.

## Consequências

- Quem administra o site cria, ajusta e leva uma pele sem FTP.
- Um pacote ruim não deixa rastro: a validação roda antes de a pele existir.
- Editar CSS/JS muda o hash da versão dos assets (`#pele_v`): o site é republicado ao salvar para o endereço novo valer.
