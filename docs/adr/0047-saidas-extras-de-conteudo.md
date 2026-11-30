# ADR 0047 — Saídas extras de conteúdo (Atom, JSON Feed, CSV, XML)

Status: aceito em 2026-11-30. Continua o adendo do [ADR 0009](0009-peles-de-saida-headless.md) (feed RSS).

## Decisão

1. **Mesma máquina do RSS.** Cada seção (e o site) ganha, ao lado de `feed.xml`, os arquivos `feed.atom` (Atom 1.0), `feed.json` ([JSON Feed 1.1](https://jsonfeed.org)), `conteudo.csv` e `conteudo.xml`. São serializadores nativos em `Pbl\Publicacao\Feeds` (XML em DOM e JSON por `json_encode`: o escape é sempre correto), gravados como arquivos estáticos na publicação e servidos com o `Content-Type` do formato e `nosniff`.
2. **Mesmos itens e mesmas regras do RSS:** só publicado e vigente, sem `seo_nao_indexar`, do mais recente ao mais antigo, até `rss_itens`; endereço absoluto pelo domínio principal; texto puro.
3. **Campos fixos** (lista branca, sem "tudo do objeto"): id, título, endereço, data, resumo e imagem de destaque.
4. **Configuração:** `saidas_extras` (ligada por padrão) e depende de `rss_ligado`. Desligar tira os arquivos extras e mantém o RSS.
5. **CSV seguro:** toda célula entre aspas; a que começa com `=`, `+`, `-`, `@`, tab ou CR leva um apóstrofo antes (injeção de fórmula em planilha).
6. **Nos modelos:** `#feed_atom_url`, `#feed_json_url`, `#feed_csv_url`, `#feed_xml_url`. As peles do produto não ganham `<link rel="alternate">` extra (continua só o RSS), para não mudar peles instaladas.

## Fora do escopo

Pele de saída declarada no manifesto, API de leitura sob demanda (`/api/v1`), CORS por site, `ETag`/`Vary: Accept` e token de API (ADR 0009, itens 1, 3–7 e 9). Os arquivos estáticos cobrem o caso comum (feed e exportação) sem expor consulta livre.
