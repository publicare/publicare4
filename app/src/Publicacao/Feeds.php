<?php

declare(strict_types=1);

namespace Pbl\Publicacao;

use Pbl\Arquivos\ArquivoController;
use Pbl\Arquivos\ArquivoRepositorio;
use Pbl\Conteudo\ConfigDoSiteRepositorio;
use Pbl\Conteudo\Objeto;
use Pbl\Conteudo\ObjetoRepositorio;
use Pbl\Conteudo\Site;

/**
 * Feed RSS 2.0 de uma seção (ADR 0009, adendo de 2026-11-04). O XML é montado como árvore (DOM), nunca por concatenação, então o
 * escape é sempre correto; o resultado é gravado como arquivo estático na publicação (`Publicador`), ao lado da página.
 *
 * O feed de um contêiner (a página inicial ou qualquer objeto com conteúdo abaixo) traz os itens publicados e vigentes da
 * subárvore, do mais recente ao mais antigo, até `rss_itens` (padrão 20). Só entra o que o público já vê: rascunho, agendado,
 * vencido, lixeira e `seo_nao_indexar` ficam de fora. Os endereços são absolutos, com o host do domínio principal
 * (`EnderecoDoSite`); sem domínio principal não há feed. A descrição é texto puro (resumo, senão o começo do corpo sem marcação).
 *
 * @phpstan-type Colecao array{base: string, titulo: string, descricao: string, idioma: string, home: string, itens: list<array{id: int, titulo: string, url: string, data: \DateTimeImmutable, resumo: string, imagem: string}>, atualizado: \DateTimeImmutable, conteiner: Objeto}
 */
final class Feeds
{
    public const MAX_DESCRICAO = 300;

    /** Arquivos de saída de uma seção, na pasta dela (ADR 0047): o RSS de sempre e as saídas extras. */
    public const ARQUIVOS = ['feed.xml', 'feed.atom', 'feed.json', 'conteudo.csv', 'conteudo.xml'];

    /** `Content-Type` de cada arquivo de saída. */
    public const TIPOS = [
        'feed.xml' => 'application/rss+xml; charset=utf-8',
        'feed.atom' => 'application/atom+xml; charset=utf-8',
        'feed.json' => 'application/feed+json; charset=utf-8',
        'conteudo.csv' => 'text/csv; charset=utf-8',
        'conteudo.xml' => 'application/xml; charset=utf-8',
    ];

    public function __construct(
        private readonly ObjetoRepositorio $objetos,
        private readonly ConfigDoSiteRepositorio $configs,
        private readonly EnderecoDoSite $enderecos,
        private readonly ArquivoRepositorio $arquivos,
    ) {
    }

    /** Endereço absoluto do feed da seção, ou null se os feeds estão desligados, falta o domínio principal ou a seção não tem itens. */
    public function url(Site $site, Objeto $conteiner): ?string
    {
        $base = $this->enderecos->base($site->id);
        if ($base === '' || !$this->ligado($site) || $this->itens($site, $conteiner, 1) === []) {
            return null;
        }

        return $this->enderecoDoFeed($base, $conteiner);
    }

    /** Endereço do feed do site (o da página inicial), nas mesmas condições de `url`. */
    public function urlDaRaiz(Site $site): ?string
    {
        $raiz = $site->objetoRaizId === null ? null : $this->objetos->porId($site->objetoRaizId);

        return $raiz === null ? null : $this->url($site, $raiz);
    }

    /** O XML do feed, ou null quando não há feed (desligado, sem domínio principal ou sem itens). */
    public function gerar(Site $site, Objeto $conteiner): ?string
    {
        $base = $this->enderecos->base($site->id);
        if ($base === '' || !$this->ligado($site)) {
            return null;
        }
        $itens = $this->itens($site, $conteiner, $this->limite($site));
        if ($itens === []) {
            return null;
        }
        $idioma = $this->configs->valor($site->id, 'idioma');
        $nome = $this->texto($this->configs->valor($site->id, 'nome')) ?: $site->nome;
        $ehRaiz = $site->objetoRaizId === $conteiner->id;
        $titulo = $ehRaiz ? $nome : $conteiner->titulo . ' - ' . $nome;
        $descricao = $this->texto($conteiner->dados['resumo'] ?? '')
            ?: ($this->texto($conteiner->descricao) ?: ($ehRaiz ? $this->texto($this->configs->valor($site->id, 'descricao')) : ''));

        $doc = new \DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $rss = $doc->createElement('rss');
        $rss->setAttribute('version', '2.0');
        $rss->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:atom', 'http://www.w3.org/2005/Atom');
        $doc->appendChild($rss);
        $canal = $doc->createElement('channel');
        $rss->appendChild($canal);

        $this->no($doc, $canal, 'title', $titulo);
        $this->no($doc, $canal, 'link', $base . '/' . $conteiner->urlAmigavel);
        $this->no($doc, $canal, 'description', $descricao !== '' ? $descricao : $titulo);
        $this->no($doc, $canal, 'language', is_string($idioma) && $idioma !== '' ? $idioma : 'pt-BR');
        $self = $doc->createElementNS('http://www.w3.org/2005/Atom', 'atom:link');
        $self->setAttribute('href', $this->limpar($this->enderecoDoFeed($base, $conteiner)));
        $self->setAttribute('rel', 'self');
        $self->setAttribute('type', 'application/rss+xml');
        $canal->appendChild($self);

        $maisRecente = $this->data($itens[0]['data']);
        foreach ($itens as $par) {
            $item = $par['objeto'];
            $data = $this->data($par['data']);
            $link = $base . '/' . $item->urlAmigavel;
            $no = $doc->createElement('item');
            $this->no($doc, $no, 'title', $item->titulo);
            $this->no($doc, $no, 'link', $link);
            $this->no($doc, $no, 'guid', $link)->setAttribute('isPermaLink', 'true');
            $this->no($doc, $no, 'pubDate', $data->format(\DATE_RFC2822));
            $resumo = $this->resumo($item);
            if ($resumo !== '') {
                $this->no($doc, $no, 'description', $resumo);
            }
            $enclosure = $this->enclosure($site, $item, $base);
            if ($enclosure !== null) {
                $e = $doc->createElement('enclosure');
                $e->setAttribute('url', $this->limpar($enclosure['url']));
                $e->setAttribute('length', (string) $enclosure['tamanho']);
                $e->setAttribute('type', $this->limpar($enclosure['tipo']));
                $no->appendChild($e);
            }
            $canal->appendChild($no);
        }
        // Estável entre publicações sem mudança (nada de "agora"): a data do item mais recente.
        $this->no($doc, $canal, 'lastBuildDate', $maisRecente->format(\DATE_RFC2822));

        $xml = $doc->saveXML();

        return $xml === false ? null : $xml;
    }

    /** Endereço absoluto de um arquivo de saída (`ARQUIVOS`) da seção; null nas mesmas condições de `url` ou se o formato está desligado. */
    public function urlDoArquivo(Site $site, Objeto $conteiner, string $arquivo): ?string
    {
        if ($arquivo === 'feed.xml') {
            return $this->url($site, $conteiner);
        }
        $base = $this->enderecos->base($site->id);
        if (!isset(self::TIPOS[$arquivo]) || $base === '' || !$this->extrasLigados($site) || $this->itens($site, $conteiner, 1) === []) {
            return null;
        }

        return $base . '/' . ($conteiner->urlAmigavel === '' ? '' : $conteiner->urlAmigavel . '/') . $arquivo;
    }

    /** As saídas extras (Atom, JSON Feed, CSV, XML) estão ligadas? Dependem do RSS ligado e da opção `saidas_extras`. */
    public function extrasLigados(Site $site): bool
    {
        return $this->ligado($site) && $this->configs->valor($site->id, 'saidas_extras') !== false;
    }

    /** O conteúdo de um arquivo de saída da seção, ou null (desligado, sem domínio principal ou sem itens). */
    public function gerarArquivo(Site $site, Objeto $conteiner, string $arquivo): ?string
    {
        if ($arquivo === 'feed.xml') {
            return $this->gerar($site, $conteiner);
        }
        if (!isset(self::TIPOS[$arquivo]) || !$this->extrasLigados($site)) {
            return null;
        }
        $c = $this->colecao($site, $conteiner);
        if ($c === null) {
            return null;
        }

        return match ($arquivo) {
            'feed.atom' => $this->atom($c),
            'feed.json' => $this->jsonFeed($c),
            'conteudo.csv' => $this->csv($c),
            default => $this->xmlSimples($c),
        };
    }

    /**
     * Os dados comuns às saídas extras, já em texto puro e com endereço absoluto.
     *
     * @return Colecao|null
     */
    private function colecao(Site $site, Objeto $conteiner): ?array
    {
        $base = $this->enderecos->base($site->id);
        if ($base === '') {
            return null;
        }
        $itens = $this->itens($site, $conteiner, $this->limite($site));
        if ($itens === []) {
            return null;
        }
        $idioma = $this->configs->valor($site->id, 'idioma');
        $nome = $this->texto($this->configs->valor($site->id, 'nome')) ?: $site->nome;
        $ehRaiz = $site->objetoRaizId === $conteiner->id;
        $descricao = $this->texto($conteiner->dados['resumo'] ?? '')
            ?: ($this->texto($conteiner->descricao) ?: ($ehRaiz ? $this->texto($this->configs->valor($site->id, 'descricao')) : ''));
        $lista = [];
        foreach ($itens as $par) {
            $o = $par['objeto'];
            $enclosure = $this->enclosure($site, $o, $base);
            $lista[] = [
                'id' => $o->id,
                'titulo' => $this->texto($o->titulo),
                'url' => $base . '/' . $o->urlAmigavel,
                'data' => $this->data($par['data']),
                'resumo' => $this->resumo($o),
                'imagem' => $enclosure !== null ? $enclosure['url'] : '',
            ];
        }

        return [
            'base' => $base,
            'titulo' => $ehRaiz ? $nome : $this->texto($conteiner->titulo) . ' - ' . $nome,
            'descricao' => $descricao,
            'idioma' => is_string($idioma) && $idioma !== '' ? $idioma : 'pt-BR',
            'home' => $base . '/' . $conteiner->urlAmigavel,
            'itens' => $lista,
            'atualizado' => $lista[0]['data'],
            'conteiner' => $conteiner,
        ];
    }

    /** @param Colecao $c */
    private function atom(array $c): ?string
    {
        $doc = new \DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $feed = $doc->createElementNS('http://www.w3.org/2005/Atom', 'feed');
        $feed->setAttribute('xml:lang', $c['idioma']);
        $doc->appendChild($feed);
        $proprio = $this->endereco($c, 'feed.atom');
        $this->no($doc, $feed, 'id', $proprio);
        $this->no($doc, $feed, 'title', $c['titulo']);
        if ($c['descricao'] !== '') {
            $this->no($doc, $feed, 'subtitle', $c['descricao']);
        }
        $this->no($doc, $feed, 'updated', $c['atualizado']->format(\DATE_ATOM));
        foreach ([['alternate', $c['home'], 'text/html'], ['self', $proprio, 'application/atom+xml']] as [$rel, $href, $tipo]) {
            $l = $doc->createElement('link');
            $l->setAttribute('rel', $rel);
            $l->setAttribute('type', $tipo);
            $l->setAttribute('href', $this->limpar($href));
            $feed->appendChild($l);
        }
        foreach ($c['itens'] as $i) {
            $e = $doc->createElement('entry');
            $this->no($doc, $e, 'id', $i['url']);
            $this->no($doc, $e, 'title', $i['titulo']);
            $l = $doc->createElement('link');
            $l->setAttribute('rel', 'alternate');
            $l->setAttribute('href', $this->limpar($i['url']));
            $e->appendChild($l);
            $this->no($doc, $e, 'updated', $i['data']->format(\DATE_ATOM));
            if ($i['resumo'] !== '') {
                $this->no($doc, $e, 'summary', $i['resumo'])->setAttribute('type', 'text');
            }
            if ($i['imagem'] !== '') {
                $l = $doc->createElement('link');
                $l->setAttribute('rel', 'enclosure');
                $l->setAttribute('href', $this->limpar($i['imagem']));
                $e->appendChild($l);
            }
            $feed->appendChild($e);
        }
        $xml = $doc->saveXML();

        return $xml === false ? null : $xml;
    }

    /**
     * JSON Feed 1.1 (https://jsonfeed.org). O `json_encode` cuida do escape.
     *
     * @param Colecao $c
     */
    private function jsonFeed(array $c): ?string
    {
        $itens = [];
        foreach ($c['itens'] as $i) {
            $item = ['id' => $i['url'], 'url' => $i['url'], 'title' => $i['titulo'], 'date_published' => $i['data']->format(\DATE_ATOM)];
            if ($i['resumo'] !== '') {
                $item['summary'] = $i['resumo'];
            }
            if ($i['imagem'] !== '') {
                $item['image'] = $i['imagem'];
            }
            $itens[] = $item;
        }
        $json = json_encode([
            'version' => 'https://jsonfeed.org/version/1.1',
            'title' => $c['titulo'],
            'home_page_url' => $c['home'],
            'feed_url' => $this->endereco($c, 'feed.json'),
            'language' => $c['idioma'],
        ] + ($c['descricao'] !== '' ? ['description' => $c['descricao']] : []) + ['items' => $itens], \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRETTY_PRINT | \JSON_INVALID_UTF8_SUBSTITUTE);

        return $json === false ? null : $json . "\n";
    }

    /**
     * CSV com cabeçalho; célula que começaria com `=`, `+`, `-`, `@`, tab ou CR leva um apóstrofo antes (injeção de fórmula em planilha).
     *
     * @param Colecao $c
     */
    private function csv(array $c): string
    {
        $linhas = [['id', 'titulo', 'url', 'data', 'resumo', 'imagem']];
        foreach ($c['itens'] as $i) {
            $linhas[] = [(string) $i['id'], $i['titulo'], $i['url'], $i['data']->format(\DATE_ATOM), $i['resumo'], $i['imagem']];
        }
        $saida = '';
        foreach ($linhas as $linha) {
            $saida .= implode(',', array_map(static function (string $v): string {
                if ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false) {
                    $v = "'" . $v;
                }

                return '"' . str_replace('"', '""', $v) . '"';
            }, $linha)) . "\r\n";
        }

        return $saida;
    }

    /**
     * XML simples (`<conteudo><item id="…">…`), montado em DOM.
     *
     * @param Colecao $c
     */
    private function xmlSimples(array $c): ?string
    {
        $doc = new \DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = true;
        $raiz = $doc->createElement('conteudo');
        $raiz->setAttribute('titulo', $this->limpar($c['titulo']));
        $raiz->setAttribute('url', $this->limpar($c['home']));
        $raiz->setAttribute('atualizado', $c['atualizado']->format(\DATE_ATOM));
        $doc->appendChild($raiz);
        foreach ($c['itens'] as $i) {
            $e = $doc->createElement('item');
            $e->setAttribute('id', (string) $i['id']);
            $this->no($doc, $e, 'titulo', $i['titulo']);
            $this->no($doc, $e, 'url', $i['url']);
            $this->no($doc, $e, 'data', $i['data']->format(\DATE_ATOM));
            if ($i['resumo'] !== '') {
                $this->no($doc, $e, 'resumo', $i['resumo']);
            }
            if ($i['imagem'] !== '') {
                $this->no($doc, $e, 'imagem', $i['imagem']);
            }
            $raiz->appendChild($e);
        }
        $xml = $doc->saveXML();

        return $xml === false ? null : $xml;
    }

    /** @param Colecao $c */
    private function endereco(array $c, string $arquivo): string
    {
        return $c['home'] . ($c['conteiner']->urlAmigavel === '' ? '' : '/') . $arquivo;
    }

    private function enderecoDoFeed(string $base, Objeto $conteiner): string
    {
        return $base . '/' . ($conteiner->urlAmigavel === '' ? '' : $conteiner->urlAmigavel . '/') . 'feed.xml';
    }

    private function ligado(Site $site): bool
    {
        return $this->configs->valor($site->id, 'rss_ligado') !== false;
    }

    private function limite(Site $site): int
    {
        $n = $this->configs->valor($site->id, 'rss_itens');

        return is_int($n) ? max(1, min(100, $n)) : 20;
    }

    /** @return list<array{objeto: Objeto, data: string}> */
    private function itens(Site $site, Objeto $conteiner, int $limite): array
    {
        // Os `seo_nao_indexar` saem depois da consulta: se a leva veio cheia e ainda falta item, busca uma leva maior.
        $busca = $limite * 3;
        while (true) {
            $lista = [];
            $achados = $this->objetos->itensDeFeed($site->id, $conteiner, $busca);
            foreach ($achados as $par) {
                $v = $par['objeto']->dados['seo_nao_indexar'] ?? null;
                if ($v === 1 || $v === '1') {
                    continue;
                }
                $lista[] = $par;
                if (count($lista) >= $limite) {
                    return $lista;
                }
            }
            if (count($achados) < $busca || $busca >= 10000) {
                return $lista;
            }
            $busca *= 4;
        }
    }

    private function data(string $texto): \DateTimeImmutable
    {
        try {
            return new \DateTimeImmutable($texto, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return new \DateTimeImmutable('@0');
        }
    }

    /** Resumo, senão a descrição do objeto, senão o começo do corpo sem marcação. Sempre texto puro. */
    private function resumo(Objeto $o): string
    {
        $resumo = $this->texto($o->dados['resumo'] ?? '');
        if ($resumo === '') {
            $resumo = $this->texto($o->descricao);
        }
        if ($resumo === '') {
            $corpo = $o->dados['corpo'] ?? '';
            if (is_string($corpo) && $corpo !== '') {
                $separado = str_ireplace(['</p>', '<br>', '<br/>', '<br />', '</li>', '</h1>', '</h2>', '</h3>'], ' ', $corpo);
                $resumo = $this->texto(html_entity_decode(strip_tags($separado), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'));
            }
        }

        return mb_strlen($resumo) > self::MAX_DESCRICAO ? rtrim(mb_substr($resumo, 0, self::MAX_DESCRICAO - 1)) . '…' : $resumo;
    }

    /** @return array{url: string, tamanho: int, tipo: string}|null só se o arquivo é do site e o objeto dono está publicado e vigente */
    private function enclosure(Site $site, Objeto $item, string $base): ?array
    {
        $id = $item->dados['imagem_destaque'] ?? null;
        if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
            return null;
        }
        $arquivo = $this->arquivos->porId((int) $id);
        if ($arquivo === null || $arquivo->siteId !== $site->id || !$arquivo->ehImagem()) {
            return null;
        }
        $dono = $arquivo->objetoId === $item->id ? $item : $this->objetos->porId($arquivo->objetoId);
        if ($dono === null || $dono->siteId !== $site->id || !$dono->visivel(gmdate('c'))) {
            return null;
        }

        return ['url' => $base . ArquivoController::PREFIXO . '/' . $arquivo->id, 'tamanho' => $arquivo->tamanho, 'tipo' => $arquivo->mime];
    }

    private function no(\DOMDocument $doc, \DOMElement $pai, string $nome, string $valor): \DOMElement
    {
        $e = $doc->createElement($nome);
        $e->appendChild($doc->createTextNode($this->limpar($valor)));
        $pai->appendChild($e);

        return $e;
    }

    private function texto(mixed $v): string
    {
        return is_string($v) ? trim((string) preg_replace('/\s+/u', ' ', $this->limpar($v))) : '';
    }

    /** Tira o que o XML 1.0 não admite (controles, substitutos soltos); o resto o DOM escapa. */
    private function limpar(string $texto): string
    {
        return (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $texto);
    }
}
