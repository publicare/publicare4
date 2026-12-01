# ADR 0048 — Galeria de peles

Status: aceito em 2026-11-30. Parte do [ADR 0007](0007-galeria-pacotes-peles.md) (galeria oficial); complementa o [ADR 0046](0046-editor-de-peles-arquivos-copia-pacote.md).

## Decisão

1. **Catálogo assinado.** `catalogo.json` (formato 1) lista as peles: `id`, `nome`, `descricao`, `versao`, `autor`, `licenca`, `pbl_minimo`, `pacote` (nome do `.zip`), `sha256` e `tamanho`. A assinatura (`catalogo.json.sig`, Ed25519 destacada em base64) é a da **chave de uso** que já assina as atualizações (ADR 0019), com as mesmas trocas e revogações por manifesto da recuperação. Sem assinatura válida o catálogo é recusado.
2. **Onde mora.** Release fixa `galeria` do repositório (pré-lançamento, nunca "a última"), servida pelo Worker de atualizações em `/galeria/catalogo.json`, `/galeria/catalogo.json.sig` e `/galeria/<id>-<versão>.zip`, no mesmo host do `latest.json`. A instalação deriva o endereço do `atualizacao.json` (pasta do manifesto + `/galeria/`); consulta desligada ou endereço que não seja https desliga a galeria.
3. **Instalação.** O pacote é baixado, conferido contra o tamanho e o SHA-256 do catálogo assinado e entregue ao `PacoteDePele::importar` (ADR 0046): lido sem extrair, moldes compilados, tipos de arquivo da lista, nunca sobrescreve pele existente. Vindo da galeria assinada, some o aviso de "pacote sem assinatura".
4. **Painel.** `Peles › Galeria de peles` (cartões) e `POST …/galeria/instalar`; só quem administra o site, CSRF e senha em modo elevado, auditoria `pele.galeria.instalar`. `galeria` passa a ser nome reservado de pele.
5. **Publicação.** `galeria/<pele>/` no repositório (com `pele.json`: nome, versao, autor, licenca, descricao). `bin/pbl galeria-montar` gera pacotes e catálogo com o mesmo exportador do painel; o workflow `galeria.yml`, disparado por uma tag `galeria-v<N>` (o Environment `release` só aceita tags), assina com aprovação e atualiza a release. Uma pele entra na galeria por PR.

## Fora do escopo

Prévia (miniatura) no cartão, atualização de uma pele já instalada pela galeria (hoje: instalar com outro nome), peles de terceiros com chave própria e peles pagas (ADR 0008).

## Consequências

- A distribuição de peles é independente das versões do produto e herda a custódia de chaves que já existe.
- O catálogo nasce vazio: o canal está pronto, e as peles entram uma a uma pela pasta `galeria/`.
