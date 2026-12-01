# Galeria de peles

Cada pasta aqui é uma pele da galeria oficial (ADR 0048): `pele.json` (nome, versao, autor, licenca, descricao), modelos `.pbl` e `assets/`. O workflow **Galeria de peles** (disparado por uma tag `galeria-v<N>` na main) monta os pacotes e o catálogo (`bin/pbl galeria-montar`), assina com a chave de uso (Environment `release`, com aprovação) e publica na release `galeria`, que o endereço de atualizações serve em `/galeria/`.

Para propor uma pele: abra um PR com a pasta nova. Ela passa pelas mesmas conferências de uma importação (moldes compilados, tipos de arquivo aceitos, sem scripts em SVG).
