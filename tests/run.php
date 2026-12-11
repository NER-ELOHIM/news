<?php

declare(strict_types=1);

/**
 * A dependency-free suite: the adapter has to be loose files that run on any
 * PHP 8.2+, so the tests do not pull in Composer either.
 *
 * No test touches the network. Feed fixtures are string literals below, and
 * the Anthropic API is answered by a fake server on loopback — see
 * tests/fake-api.php — so the real HTTP client is exercised rather than a stub.
 */

namespace Iode\News;

require __DIR__ . '/../src/Contract.php';
require __DIR__ . '/../src/Catalog.php';
require __DIR__ . '/../src/Entry.php';
require __DIR__ . '/../src/Feed.php';
require __DIR__ . '/../src/Fetcher.php';
require __DIR__ . '/../src/Prefilter.php';
require __DIR__ . '/../src/Claude.php';
require __DIR__ . '/../src/Curator.php';
require __DIR__ . '/../src/Article.php';
require __DIR__ . '/../src/Editor.php';
require __DIR__ . '/../src/PlainEditor.php';
require __DIR__ . '/../src/Render.php';
require __DIR__ . '/../src/Text.php';
require __DIR__ . '/../src/Images.php';
require __DIR__ . '/../src/Telegram.php';
require __DIR__ . '/../src/Telegraph.php';
require __DIR__ . '/../src/Archive.php';
require __DIR__ . '/../evals/Scorers.php';

$passed = 0;
$failed = 0;

function check(string $name, callable $body): void
{
    global $passed, $failed;
    try {
        $body();
        $passed++;
        fwrite(STDOUT, "  ok    $name\n");
    } catch (\Throwable $e) {
        $failed++;
        fwrite(STDOUT, "  FAIL  $name\n        " . $e->getMessage() . "\n");
    }
}

function assertSame(mixed $want, mixed $got, string $what = ''): void
{
    if ($want !== $got) {
        throw new \RuntimeException(sprintf(
            '%sexpected %s, got %s',
            $what !== '' ? $what . ': ' : '',
            var_export($want, true),
            var_export($got, true)
        ));
    }
}

function assertTrue(bool $cond, string $what): void
{
    if (!$cond) {
        throw new \RuntimeException($what);
    }
}

// ── contrato ────────────────────────────────────────────────────────────────

check('a valid request is accepted', function () {
    $req = Contract::readRequest('{"contract":1,"project":"n","path":"/tmp","since":null,"config":{"feeds":["x"]}}');
    assertSame('n', $req['project']);
    assertSame(null, $req['since']);
    assertSame(['x'], $req['config']['feeds']);
});

check('a wrong contract version exits with code 2', function () {
    try {
        Contract::readRequest('{"contract":99}');
        throw new \RuntimeException('should have thrown');
    } catch (ContractError $e) {
        assertSame(Contract::INCOMPATIBLE, $e->exitCode);
    }
});

check('invalid JSON exits with code 3', function () {
    try {
        Contract::readRequest('{isso não é json');
        throw new \RuntimeException('should have thrown');
    } catch (ContractError $e) {
        assertSame(Contract::BAD_CONFIG, $e->exitCode);
    }
});

check('empty stdin exits with code 3', function () {
    try {
        Contract::readRequest('   ');
        throw new \RuntimeException('should have thrown');
    } catch (ContractError $e) {
        assertSame(Contract::BAD_CONFIG, $e->exitCode);
    }
});

check('since with an offset is accepted', function () {
    $req = Contract::readRequest('{"contract":1,"since":"2026-08-28T00:00:00-03:00","config":{}}');
    assertTrue($req['since'] instanceof \DateTimeImmutable, 'since deveria virar DateTimeImmutable');
    assertSame('2026-08-28T00:00:00-03:00', Contract::formatTimestamp($req['since']));
});

check('since without an offset is rejected', function () {
    try {
        Contract::readRequest('{"contract":1,"since":"2026-08-28T00:00:00","config":{}}');
        throw new \RuntimeException('should have thrown');
    } catch (ContractError $e) {
        assertSame(Contract::BAD_CONFIG, $e->exitCode);
    }
});

check('truncate never splits a multibyte character', function () {
    $got = Contract::truncate('ação', 3); // "a" + 2 bytes do "ç"
    assertTrue(mb_check_encoding($got, 'UTF-8'), 'saiu UTF-8 inválido: ' . bin2hex($got));
    assertTrue(strlen($got) <= 3, 'passou do limite de bytes');
});

// ── parse de feed ───────────────────────────────────────────────────────────

const RSS = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0"><channel>
  <title>Exemplo</title>
  <item>
    <title>Primeira</title>
    <link>https://exemplo.org/1</link>
    <description><![CDATA[<p>Corpo com <b>HTML</b></p>]]></description>
    <pubDate>Fri, 28 Aug 2026 14:32:10 -0300</pubDate>
    <guid>https://exemplo.org/1</guid>
  </item>
</channel></rss>
XML;

const ATOM = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<feed xmlns="http://www.w3.org/2005/Atom">
  <title>Exemplo</title>
  <entry>
    <id>tag:exemplo.org,2026:1</id>
    <title>Entrada Atom</title>
    <link rel="alternate" href="https://exemplo.org/a1"/>
    <summary>resumo</summary>
    <published>2026-08-28T14:32:10-03:00</published>
    <author><name>Autora</name></author>
  </entry>
</feed>
XML;

check('reads RSS 2.0 and strips HTML from the description', function () {
    $entries = Feed::parse(RSS, 'https://exemplo.org/feed');
    assertSame(1, count($entries));
    assertSame('Primeira', $entries[0]->title);
    assertSame('Corpo com HTML', $entries[0]->body);
    assertSame('https://exemplo.org/1', $entries[0]->link);
    assertSame('2026-08-28T14:32:10-03:00', Contract::formatTimestamp($entries[0]->published));
});

check('reads Atom with a namespace and an author', function () {
    $entries = Feed::parse(ATOM, 'https://exemplo.org/atom');
    assertSame(1, count($entries));
    assertSame('Entrada Atom', $entries[0]->title);
    assertSame('Autora', $entries[0]->author);
    assertSame('https://exemplo.org/a1', $entries[0]->link);
});

check('XML that is not a feed becomes a ParseError', function () {
    try {
        Feed::parse('<html><body>oi</body></html>', 'https://exemplo.org/x');
        throw new \RuntimeException('should have thrown');
    } catch (ParseError) {
        // esperado
    }
});

check('an empty response becomes a ParseError', function () {
    try {
        Feed::parse('', 'https://exemplo.org/x');
        throw new \RuntimeException('should have thrown');
    } catch (ParseError) {
        // esperado
    }
});

// ── item do contrato ────────────────────────────────────────────────────────

check('the key is stable across collections', function () {
    $a = Feed::parse(RSS, 'https://exemplo.org/feed')[0]->toItem(new \DateTimeImmutable());
    $b = Feed::parse(RSS, 'https://exemplo.org/feed')[0]->toItem(new \DateTimeImmutable());
    assertSame($a['key'], $b['key']);
    assertSame('external', $a['kind']);
});

check('the same entry from different feeds gets different keys', function () {
    $a = Feed::parse(RSS, 'https://exemplo.org/feed')[0]->toItem(new \DateTimeImmutable());
    $b = Feed::parse(RSS, 'https://outro.org/feed')[0]->toItem(new \DateTimeImmutable());
    assertTrue($a['key'] !== $b['key'], 'chaves deveriam diferir por origem');
});

check('an entry with no date is flagged as estimated', function () {
    $semData = str_replace('<pubDate>Fri, 28 Aug 2026 14:32:10 -0300</pubDate>', '', RSS);
    $item = Feed::parse($semData, 'https://exemplo.org/feed')[0]->toItem(new \DateTimeImmutable());
    assertSame(true, $item['meta']['ts_estimado']);
});

check('the response matches the contract format', function () {
    $item = Feed::parse(ATOM, 'https://exemplo.org/atom')[0]->toItem(new \DateTimeImmutable());
    $decoded = json_decode(Contract::writeResponse([$item], ['um aviso']), true, 512, JSON_THROW_ON_ERROR);
    assertSame(1, $decoded['contract']);
    assertSame(1, count($decoded['items']));
    assertSame(['um aviso'], $decoded['warnings']);
});

check('with no warnings the warnings key is omitted', function () {
    $decoded = json_decode(Contract::writeResponse([], []), true, 512, JSON_THROW_ON_ERROR);
    assertTrue(!array_key_exists('warnings', $decoded), 'warnings não deveria estar presente');
});

// ── network ────────────────────────────────────────────────────────────────────

check('a non-HTTP scheme is refused without touching the network', function () {
    try {
        (new Fetcher())->get('file:///etc/passwd');
        throw new \RuntimeException('should have thrown');
    } catch (FetchError $e) {
        assertTrue(str_contains($e->getMessage(), 'scheme'), 'unexpected message: ' . $e->getMessage());
    }
});

check('getMany refuses a non-HTTP scheme without opening a connection', function () {
    $r = (new Fetcher())->getMany(['file:///etc/passwd', 'gopher://exemplo.org']);
    assertSame(2, count($r));
    foreach ($r as $url => $erro) {
        assertTrue($erro instanceof FetchError, $url . ' should have failed');
    }
});

check('getMany returns one result per requested URL, offline', function () {
    // Porta fechada em loopback: falha de conexão, não de DNS, e é instantânea.
    $r = (new Fetcher(1, 4, 5))->getMany(['http://127.0.0.1:1/a', 'http://127.0.0.1:1/b']);
    assertSame(['http://127.0.0.1:1/a', 'http://127.0.0.1:1/b'], array_keys($r));
    assertTrue($r['http://127.0.0.1:1/a'] instanceof FetchError, 'should have failed');
});

// ── catalog ────────────────────────────────────────────────────────────────

check('every catalog topic has feeds, and all are HTTPS', function () {
    $temas = Catalog::topics();
    assertTrue(count($temas) === 6, 'esperados 6 temas, vieram ' . count($temas));
    foreach ($temas as $tema) {
        $feeds = Catalog::feeds($tema);
        assertTrue($feeds !== [], "tema $tema está sem feeds");
        foreach ($feeds as $url) {
            assertTrue(str_starts_with($url, 'https://'), "feed não-HTTPS em $tema: $url");
        }
        assertTrue(Catalog::label($tema) !== '', "tema $tema está sem rótulo");
    }
});

check('resolve maps each URL to one topic, with no duplicates', function () {
    $mapa = Catalog::resolve(['saas', 'engineering']);
    assertSame(count(array_unique(array_keys($mapa))), count($mapa), 'URL repetida no mapa');
    assertSame('saas', $mapa['https://tomtunguz.com/index.xml']);
    assertSame('engineering', $mapa['https://go.dev/blog/feed.atom']);
});

check('an unknown topic resolves to nothing', function () {
    assertTrue(!Catalog::exists('astrologia'), 'astrologia não deveria existir');
    assertSame([], Catalog::resolve(['astrologia']));
});

check('the item carries the topic it was collected under', function () {
    $e = new Entry('id', 'T', 'B', 'https://x.org/1', '', new \DateTimeImmutable('2026-09-07T10:00:00-03:00'), 'https://x.org/f');
    $item = $e->toItem(new \DateTimeImmutable('now'), 'geopolitics');
    assertSame('geopolitics', $item['meta']['topic']);
    assertSame(Catalog::GENERAL, $e->toItem(new \DateTimeImmutable('now'))['meta']['topic']);
});

// ── prefilter ──────────────────────────────────────────────────────────────

/** Headlines with no long word in common, so dedup does not fire before the caps. */
const TITULOS = ['Companhia anuncia recompra', 'Bolsa fecha estavel', 'Juros futuros disparam',
                 'Petroleo recua nova york', 'Varejo surpreende trimestre', 'Cambio oscila sessao',
                 'Exportacoes crescem julho', 'Industria desacelera ritmo', 'Credito encolhe bancos',
                 'Emprego formal avanca'];

function itemDeTeste(string $titulo, string $ts, string $feed = 'https://f.org/1', string $tema = 'saas', string $link = 'https://x.org/a'): array
{
    return ['key' => hash('sha256', $titulo . $ts . $feed), 'kind' => 'external', 'ts' => $ts, 'title' => $titulo,
            'body' => '', 'meta' => ['feed' => $feed, 'topic' => $tema, 'link' => $link]];
}

check('the prefilter drops what falls outside the window', function () {
    $agora = new \DateTimeImmutable('2026-09-07T12:00:00-03:00');
    $r = (new Prefilter(36))->apply([
        itemDeTeste('Recente', '2026-09-07T09:00:00-03:00'),
        itemDeTeste('Antigo', '2026-09-01T09:00:00-03:00'),
    ], $agora);
    assertSame(1, count($r['items']));
    assertSame('Recente', $r['items'][0]['title']);
    assertSame(1, $r['dropped']['stale']);
});

check('a topic window beats the default window', function () {
    $agora = new \DateTimeImmutable('2026-09-07T12:00:00-03:00');
    // Cinco dias atrás: fora da janela de 36h do mercado, dentro da de 240h
    // dos estudos. O mesmo instante, dois destinos, e é isso que se testa.
    $velho = '2026-09-02T09:00:00-03:00';
    $r = (new Prefilter(36))->apply([
        itemDeTeste('Estudo do Fed sobre credito', $velho, 'https://a.org/f', 'economics'),
        itemDeTeste('Bolsa fecha em alta hoje', $velho, 'https://b.org/f', 'markets'),
    ], $agora);
    assertSame(1, count($r['items']));
    assertSame('economics', $r['items'][0]['meta']['topic']);
    assertSame(1, $r['dropped']['stale']);
});

check('the prefilter drops items with no link or no title', function () {
    $agora = new \DateTimeImmutable('2026-09-07T12:00:00-03:00');
    $r = (new Prefilter())->apply([
        itemDeTeste('Sem link', '2026-09-07T09:00:00-03:00', link: ''),
        itemDeTeste('', '2026-09-07T09:00:00-03:00'),
        itemDeTeste('Boa', '2026-09-07T09:00:00-03:00'),
    ], $agora);
    assertSame(1, count($r['items']));
    assertSame(2, $r['dropped']['incomplete']);
});

check('the prefilter collapses the same headline from two outlets', function () {
    $agora = new \DateTimeImmutable('2026-09-07T12:00:00-03:00');
    $r = (new Prefilter())->apply([
        itemDeTeste('Fed corta juros em 0,25 p.p.', '2026-09-07T10:00:00-03:00', 'https://a.org/f'),
        itemDeTeste('Fed corta os juros em 0,25 pp', '2026-09-07T09:00:00-03:00', 'https://b.org/f'),
    ], $agora);
    assertSame(1, count($r['items']));
    assertSame(1, $r['dropped']['duplicate']);
    // Fica o mais recente, que é o critério de ordenação declarado.
    assertSame('Fed corta juros em 0,25 p.p.', $r['items'][0]['title']);
});

check('the prefilter stops a high-volume feed from dominating', function () {
    $agora = new \DateTimeImmutable('2026-09-07T12:00:00-03:00');
    $itens = [];
    for ($i = 0; $i < 10; $i++) {
        $itens[] = itemDeTeste(TITULOS[$i], '2026-09-07T09:00:00-03:00', 'https://barulho.org/f');
    }
    $r = (new Prefilter(36, 3))->apply($itens, $agora);
    assertSame(3, count($r['items']));
    assertSame(7, $r['dropped']['feed_cap']);
});

check('the prefilter honours the per-topic cap', function () {
    $agora = new \DateTimeImmutable('2026-09-07T12:00:00-03:00');
    $itens = [];
    for ($i = 0; $i < 8; $i++) {
        $itens[] = itemDeTeste(TITULOS[$i], '2026-09-07T09:00:00-03:00', "https://f$i.org/f", 'saas');
    }
    $r = (new Prefilter(36, 8, 2))->apply($itens, $agora);
    assertSame(2, count($r['items']));
    assertSame(6, $r['dropped']['topic_cap']);
});

check('the signature ignores accents, punctuation and word order', function () {
    assertSame(
        Prefilter::signature('Inflação recua após decisão do Copom'),
        Prefilter::signature('decisao do copom: apos, INFLACAO recua!')
    );
    assertTrue(
        Prefilter::signature('Dólar sobe') !== Prefilter::signature('Dólar cai'),
        'manchetes opostas não deveriam colidir'
    );
});


// ── API client, editor and renderer ────────────────────────────────────────
//
// The fake server binds to loopback. That is not "the network" in the sense
// the rule cares about — nothing leaves the machine — and it is the same
// technique the sibling `bounty` adapter uses to exercise the real HTTP client
// instead of a stand-in.

/** @return array{0:string,1:callable} base e o encerrador */
/** @param array<string,string> $extraEnv */
function subirFakeApi(?string $payload = null, array $extraEnv = []): array
{
    $porta = 0;
    for ($tentativa = 0; $tentativa < 20; $tentativa++) {
        $candidata = random_int(20000, 60000);
        $teste = @stream_socket_server("tcp://127.0.0.1:$candidata", $e1, $e2);
        if ($teste !== false) {
            fclose($teste);
            $porta = $candidata;
            break;
        }
    }
    if ($porta === 0) {
        throw new \RuntimeException('no free port found');
    }

    $env = ($payload !== null ? ['IODE_FAKE_PAYLOAD' => $payload] : []) + $extraEnv;
    $descritores = [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
    $proc = proc_open(
        ['php', '-S', "127.0.0.1:$porta", '-t', __DIR__, __DIR__ . '/fake-api.php'],
        $descritores,
        $pipes,
        null,
        $env + ['PATH' => getenv('PATH')]
    );
    if (!is_resource($proc)) {
        throw new \RuntimeException('proc_open failed');
    }

    // Espera a porta aceitar conexão, em vez de dormir um tempo fixo.
    for ($i = 0; $i < 100; $i++) {
        $c = @fsockopen('127.0.0.1', $porta, $errno, $erro, 0.2);
        if ($c !== false) {
            fclose($c);
            break;
        }
        usleep(50_000);
    }

    return ["http://127.0.0.1:$porta", static function () use ($proc): void {
        proc_terminate($proc);
        proc_close($proc);
    }];
}

check('the client reads the response and records token usage', function () {
    $arquivo = tempnam(sys_get_temp_dir(), 'iode');
    file_put_contents($arquivo, '{"intro":"Um fio","selected":[]}');
    [$base, $parar] = subirFakeApi($arquivo);
    try {
        $c = new Claude('chave-de-teste', 'claude-opus-5', 10, 1, $base . '/ok');
        $r = $c->structured('sistema', 'prompt', ['type' => 'object']);
        assertSame('Um fio', $r['intro']);
        assertSame(1234, $c->lastUsage()['input_tokens']);
        assertSame(567, $c->lastUsage()['output_tokens']);
    } finally {
        $parar();
        @unlink($arquivo);
    }
});

check('refusal, truncation and non-JSON each fail with a named cause', function () {
    [$base, $parar] = subirFakeApi();
    try {
        $casos = ['/recusa' => 'refused', '/truncado' => 'truncated', '/nao-json' => 'not JSON'];
        foreach ($casos as $rota => $trecho) {
            try {
                (new Claude('k', 'claude-opus-5', 10, 1, $base . $rota))->structured('s', 'p', []);
                throw new \RuntimeException("$rota deveria ter lançado");
            } catch (ClaudeError $e) {
                assertTrue(str_contains($e->getMessage(), $trecho), "$rota: got " . $e->getMessage());
            }
        }
    } finally {
        $parar();
    }
});

check('a 4xx is not retried, and the API message survives', function () {
    [$base, $parar] = subirFakeApi();
    try {
        $inicio = microtime(true);
        try {
            // 3 tentativas com backoff levariam 6s; um 400 tem de falhar já.
            (new Claude('k', 'claude-opus-5', 10, 3, $base . '/erro-cliente'))->structured('s', 'p', []);
            throw new \RuntimeException('should have thrown');
        } catch (ClaudeError $e) {
            assertTrue(str_contains($e->getMessage(), 'credit balance'), 'message lost: ' . $e->getMessage());
            assertTrue(microtime(true) - $inicio < 3.0, 'retried a 400 instead of failing fast');
        }
    } finally {
        $parar();
    }
});

check('the editor drops an invented id and honours the per-topic cap', function () {
    $arquivo = tempnam(sys_get_temp_dir(), 'iode');
    file_put_contents($arquivo, json_encode(['intro' => 'O dia', 'selected' => [
        ['id' => 'm0', 'title' => 'Um', 'summary' => 'Resumo um.'],
        ['id' => 'm1', 'title' => 'Dois', 'summary' => 'Resumo dois.'],
        ['id' => 'm2', 'title' => 'Tres', 'summary' => 'Resumo tres.'],
        ['id' => 'INVENTADO', 'title' => 'Fantasma', 'summary' => 'Nao existe.'],
        ['id' => 'm0', 'title' => 'Um de novo', 'summary' => 'Repetido.'],
    ]], JSON_UNESCAPED_UNICODE));

    [$base, $parar] = subirFakeApi($arquivo);
    try {
        $itens = [
            itemDeTeste('Um', '2026-09-07T10:00:00-03:00', 'https://a.org/f', 'saas'),
            itemDeTeste('Dois', '2026-09-07T10:00:00-03:00', 'https://b.org/f', 'saas'),
            itemDeTeste('Tres', '2026-09-07T10:00:00-03:00', 'https://c.org/f', 'saas'),
        ];
        $editor = new Editor(new Claude('k', 'claude-opus-5', 10, 1, $base . '/ok'), 12, 2);
        $edicao = $editor->edit($itens, new \DateTimeImmutable('2026-09-07T12:00:00-03:00'));

        assertSame('O dia', $edicao['intro']);
        // Três chegaram do mesmo tema, mas o teto é 2; o inventado e o
        // repetido somem sem derrubar a edição.
        assertSame(2, count($edicao['articles']));
        assertSame('Um', $edicao['articles'][0]['title']);
        assertSame('https://x.org/a', $edicao['articles'][0]['link']);
    } finally {
        $parar();
        @unlink($arquivo);
    }
});

check('an empty edition never calls the API', function () {
    // Endpoint que não existe: se o editor tentasse falar, isto explodiria.
    $editor = new Editor(new Claude('k', 'claude-opus-5', 1, 1, 'http://127.0.0.1:1/'), 12, 2);
    $r = $editor->edit([], new \DateTimeImmutable('now'));
    assertSame([], $r['articles']);
    assertSame('', $r['intro']);
});

// ── plain editor (no model, no cost) ─────────────────────────────────────────

/** Bodies under 40 characters are placeholders to the plain editor; pad short test prose. */
function plainItem(string $title, string $ts, string $topic, string $body): array
{
    if (trim($body) !== '' && $body !== 'Comments' && $body !== $title && mb_strlen($body) < 40) {
        $body .= ' Com detalhe suficiente para virar matéria.';
    }
    $item = itemDeTeste($title, $ts, 'https://f.org/' . $topic, $topic, 'https://x.org/' . rawurlencode($title));
    $item['body'] = $body;
    return $item;
}

check('both editors are curators', function () {
    assertTrue(in_array(Curator::class, class_implements(Editor::class), true), 'Editor');
    assertTrue(in_array(Curator::class, class_implements(PlainEditor::class), true), 'PlainEditor');
});

check('plain editor: catalog order, newest first, caps enforced, no body no article', function () {
    $topics = Catalog::topics();
    [$first, $second] = [$topics[0], $topics[1]];
    $edition = (new PlainEditor(3, 2))->edit([
        plainItem('Velha', '2026-09-05T10:00:00-03:00', $first, 'Texto velho.'),
        plainItem('Segunda', '2026-09-07T10:00:00-03:00', $second, 'Texto do segundo tema.'),
        plainItem('Nova', '2026-09-07T10:00:00-03:00', $first, 'Texto novo.'),
        plainItem('Meio', '2026-09-06T10:00:00-03:00', $first, 'Texto do meio.'),
        plainItem('Vazia', '2026-09-07T11:00:00-03:00', $first, '   '),
    ], new \DateTimeImmutable('2026-09-07T12:00:00-03:00'));

    assertSame('', $edition['intro']);
    assertSame(['Nova', 'Meio', 'Segunda'], array_column($edition['articles'], 'title'));
});

check('plain editor: summary is whole sentences, never cut mid-word', function () {
    $body = 'Primeira frase curta. ' . str_repeat('Segunda frase bem mais longa que segue. ', 30);
    $edition = (new PlainEditor(12, 2, 120))->edit(
        [plainItem('A', '2026-09-07T10:00:00-03:00', Catalog::topics()[0], $body)],
        new \DateTimeImmutable('2026-09-07T12:00:00-03:00')
    );
    $summary = $edition['articles'][0]['summary'];
    assertTrue(mb_strlen($summary) <= 120, 'within the limit: ' . mb_strlen($summary));
    assertTrue(str_ends_with($summary, '.'), 'ends at a sentence: ' . $summary);

    $one = (new PlainEditor(12, 2, 60))->edit(
        [plainItem('B', '2026-09-07T10:00:00-03:00', Catalog::topics()[0], str_repeat('palavra ', 40))],
        new \DateTimeImmutable('2026-09-07T12:00:00-03:00')
    )['articles'][0]['summary'];
    assertTrue(str_ends_with($one, 'palavra…'), 'one long sentence ends on a whole word: ' . $one);
});

check('plain editor: drops feed boilerplate and bodies with nothing to say', function () {
    $topic = Catalog::topics()[0];
    $edition = (new PlainEditor(12, 5))->edit([
        plainItem('Copom mantém a Selic', '2026-09-07T10:00:00-03:00', $topic,
            'O comitê manteve a taxa em 15% pela quarta reunião seguida. The post Copom mantém a Selic appeared first on InfoMoney.'),
        plainItem('Show HN: a thing', '2026-09-07T10:00:00-03:00', $topic, 'Comments'),
        plainItem('Federal Reserve issues FOMC statement', '2026-09-07T10:00:00-03:00', $topic,
            'Federal Reserve issues FOMC statement'),
    ], new \DateTimeImmutable('2026-09-07T12:00:00-03:00'));
    assertSame(['Copom mantém a Selic'], array_column($edition['articles'], 'title'));
    assertSame('O comitê manteve a taxa em 15% pela quarta reunião seguida.', $edition['articles'][0]['summary']);
});

check('plain and model editors produce the same article shape', function () {
    $article = (new PlainEditor(12, 2))->edit(
        [plainItem('A', '2026-09-07T10:00:00-03:00', Catalog::topics()[0], 'Uma frase.')],
        new \DateTimeImmutable('2026-09-07T12:00:00-03:00')
    )['articles'][0];
    assertSame(['topic', 'blurb', 'image', 'title', 'original_title', 'summary', 'link', 'feed', 'ts'],
        array_keys($article));
    assertSame('https://x.org/A', $article['link']);
});

// ── renderer ──────────────────────────────────────────────────────────────────

function edicaoDeTeste(): array
{
    return ['intro' => 'O dia foi de <juros> & inflação.', 'articles' => [
        ['topic' => 'markets', 'title' => 'Copom mantém a Selic', 'original_title' => 'Copom holds',
         'summary' => 'O comitê manteve a taxa. Isso trava o custo do seu crédito por mais 45 dias.',
         'link' => 'https://exemplo.org/a?x=1&y=2', 'feed' => 'https://www.infomoney.com.br/feed/', 'ts' => '2026-09-07T10:00:00-03:00'],
        ['topic' => 'scripture', 'title' => 'Paulo em Filipos', 'original_title' => 'Paul in Philippi',
         'summary' => 'Uma leitura do episódio da escrava vidente. Muda como se lê Atos 16.',
         'link' => 'https://exemplo.org/b', 'feed' => 'https://www.9marks.org/feed/', 'ts' => '2026-09-06T10:00:00-03:00'],
    ]];
}

check('the HTML escapes third-party text and leaves no tag unclosed', function () {
    $html = Render::html(edicaoDeTeste(), new \DateTimeImmutable('2026-09-07T08:00:00-03:00'));
    assertTrue(!str_contains($html, '<juros>'), 'texto de terceiro entrou sem escapar');
    assertTrue(str_contains($html, '&lt;juros&gt;'), 'a abertura deveria estar escapada');
    assertTrue(str_contains($html, 'x=1&amp;y=2'), 'o & do link deveria estar escapado');
    assertTrue(str_contains($html, 'MERCADO') && str_contains($html, 'ESTUDOS BÍBLICOS'), 'faltou rótulo de tema');
    assertSame(substr_count($html, '<tr'), substr_count($html, '</tr>'), 'tr aberta sem fechar');
    assertSame(substr_count($html, '<table'), substr_count($html, '</table>'), 'table aberta sem fechar');
});

check('an empty edition renders HTML that explains itself', function () {
    $html = Render::html(['intro' => '', 'articles' => []], new \DateTimeImmutable('2026-09-07T08:00:00-03:00'));
    assertTrue(str_contains($html, 'Nada relevante'), 'faltou o texto de edição vazia');
    assertTrue(str_contains($html, '0 matérias'), 'a contagem deveria aparecer');
});

/** A long edition: the cover must still be one message. */
function longEdition(): array
{
    $edition = ['intro' => 'O fio da semana.', 'articles' => []];
    foreach (['markets', 'engineering'] as $topic) {
        for ($i = 0; $i < 40; $i++) {
            $edition['articles'][] = ['topic' => $topic, 'title' => "Matéria $topic $i " . str_repeat('palavra ', 10),
                'summary' => 'Resumo.', 'link' => "https://ex.org/$topic/$i", 'feed' => 'https://www.ex.org/feed',
                'image' => $i === 0 ? "https://ex.org/$topic.jpg" : ''];
        }
    }
    return $edition;
}

check('Telegram: the edition is ONE message: cover, headlines by section, read-more link', function () {
    $date = new \DateTimeImmutable('2026-12-13T09:00:00-03:00');
    $msgs = Render::telegram(longEdition(), $date, 'https://telegra.ph/Issacar-12-13');
    assertSame(1, count($msgs), 'one dispatch');
    $m = $msgs[0];
    assertTrue(mb_strlen($m->text) <= Telegram::MAX_CHARS, 'over the Bot API limit: ' . mb_strlen($m->text));
    assertSame('https://telegra.ph/Issacar-12-13', $m->preview, 'the preview is the full edition');
    assertTrue(str_contains($m->text, '<a href="https://telegra.ph/Issacar-12-13">Ler edição completa</a>'), 'read more');
    assertTrue(strpos($m->text, Catalog::label('markets')) < strpos($m->text, Catalog::label('engineering')), 'sections in order');
    assertTrue(str_contains($m->text, 'matérias na edição completa'), 'overflow is counted, not cut mid-tag');
    assertSame(substr_count($m->text, '<a '), substr_count($m->text, '</a>'), 'no anchor cut in half');
});

check('Telegram: without the full edition, still ONE message, headlines link to the articles', function () {
    $msgs = Render::telegram(edicaoDeTeste(), new \DateTimeImmutable('2026-09-07T08:00:00-03:00'), null);
    assertSame(1, count($msgs), 'one dispatch');
    assertSame(null, $msgs[0]->preview, 'no preview to show');
    assertTrue(str_contains($msgs[0]->text, '<a href="https://exemplo.org/a?x=1&amp;y=2">'), 'linked, escaped headline');
});

check('Telegraph page: sections, then picture, linked title, summary and source per article', function () {
    $nodes = Render::telegraph(['intro' => 'Fio <b>da</b> semana.', 'articles' => [
        ['topic' => 'markets', 'title' => 'Copom <mantém>', 'summary' => 'A taxa ficou.', 'link' => 'https://a.org/1',
         'feed' => 'https://www.a.org/feed', 'image' => 'https://a.org/i.jpg'],
        ['topic' => 'engineering', 'title' => 'Kernel', 'summary' => 'Novo.', 'link' => 'https://b.org/2',
         'feed' => 'https://b.org/feed', 'image' => ''],
    ]]);
    $json = json_encode($nodes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    assertSame('blockquote', $nodes[0]['tag'], 'intro first');
    assertTrue(str_contains($json, '"children":["Fio <b>da</b> semana."]'), 'intro is text, never markup');
    assertTrue(str_contains($json, '{"tag":"h3","children":["' . Catalog::label('markets') . '"]}'), 'section');
    assertTrue(str_contains($json, '{"tag":"figure","children":[{"tag":"img","attrs":{"src":"https://a.org/i.jpg"}}]}'), 'picture');
    assertTrue(str_contains($json, '{"tag":"a","attrs":{"href":"https://a.org/1"},"children":["Copom <mantém>"]}'), 'linked title');
    assertTrue(!str_contains($json, '"src":""'), 'no empty picture');
});

check('Telegraph: publishes the page and returns its URL; a refusal is an error', function () {
    $log = tempnam(sys_get_temp_dir(), 'tp');
    [$base, $parar] = subirFakeApi(null, ['IODE_FAKE_LOG' => $log]);
    try {
        $url = (new Telegraph('TOKEN', 5, $base))->publish('Issacar — 13/12', [['tag' => 'p', 'children' => ['x']]]);
        assertSame('https://telegra.ph/Issacar-12-13', $url, 'url');
        $call = json_decode(trim((string) file_get_contents($log)), true);
        assertSame('createPage', $call['method'], 'method');
        assertSame('TOKEN', $call['params']['access_token'], 'token');
        assertSame([['tag' => 'p', 'children' => ['x']]], json_decode($call['params']['content'], true), 'content');

        $threw = false;
        try {
            (new Telegraph('TOKEN', 5, $base))->publish('recusar', [['tag' => 'p', 'children' => ['x']]]);
        } catch (DeliveryError $e) {
            $threw = str_contains($e->getMessage(), 'CONTENT_TOO_BIG') && !str_contains($e->getMessage(), 'TOKEN');
        }
        assertTrue($threw, 'refusal must throw, without the token');
    } finally {
        $parar();
        @unlink($log);
    }
});

check('Telegram: one message, one ping, large preview above the text when there is a page', function () {
    $log = tempnam(sys_get_temp_dir(), 'tg');
    [$base, $parar] = subirFakeApi(null, ['IODE_FAKE_LOG' => $log]);
    try {
        (new Telegram('T', '42', 5, $base))->send([TelegramMessage::text('<b>Capa</b>', 'https://telegra.ph/x')]);
        (new Telegram('T', '42', 5, $base))->send([TelegramMessage::text('<b>Sem página</b>')]);
        $calls = array_map(fn ($l) => json_decode($l, true), array_filter(explode("\n", (string) file_get_contents($log))));
        assertSame(['sendMessage', 'sendMessage'], array_column($calls, 'method'), 'calls');
        assertSame(['url' => 'https://telegra.ph/x', 'prefer_large_media' => true, 'show_above_text' => true],
            json_decode($calls[0]['params']['link_preview_options'], true), 'large preview');
        assertSame(['is_disabled' => true], json_decode($calls[1]['params']['link_preview_options'], true), 'no preview');
        assertSame('0', $calls[0]['params']['disable_notification'], 'it pings');
    } finally {
        $parar();
        @unlink($log);
    }
});

check('Images: og:image, then twitter:image, HTTPS only, entities decoded', function () {
    assertSame('https://x.org/a.jpg?w=1&h=2', Images::fromHtml(
        '<meta content="https://x.org/a.jpg?w=1&amp;h=2" property="og:image">'), 'og, content first');
    assertSame('https://x.org/t.png', Images::fromHtml(
        '<meta name="twitter:image" content="https://x.org/t.png">'), 'twitter fallback');
    assertSame('', Images::fromHtml('<meta property="og:image" content="http://x.org/a.jpg">'), 'http refused');
    assertSame('', Images::fromHtml('<p>no image</p>'), 'none');
});

check('Images: fills only what is missing, and a failed page changes nothing', function () {
    $asked = [];
    $images = new Images(function (array $urls) use (&$asked): array {
        $asked = $urls;
        return ['https://a.org/1' => '<meta property="og:image" content="https://a.org/og.jpg">',
                'https://c.org/3' => new FetchError('timeout')];
    });
    $edition = $images->fill(['intro' => '', 'articles' => [
        ['title' => 'A', 'link' => 'https://a.org/1', 'image' => ''],
        ['title' => 'B', 'link' => 'https://b.org/2', 'image' => 'https://b.org/feed.jpg'],
        ['title' => 'C', 'link' => 'https://c.org/3', 'image' => ''],
    ]]);
    assertSame(['https://a.org/1', 'https://c.org/3'], $asked, 'only articles without image are fetched');
    assertSame(['https://a.org/og.jpg', 'https://b.org/feed.jpg', ''], array_column($edition['articles'], 'image'));
});

check('the email subject agrees in number', function () {
    $d = new \DateTimeImmutable('2026-09-07T08:00:00-03:00');
    assertTrue(str_contains(Render::subject(edicaoDeTeste(), $d), '2 matérias'), 'plural errado');
    assertTrue(str_contains(Render::subject(['intro' => '', 'articles' => [['topic' => 'saas', 'title' => 'x',
        'summary' => 'y', 'link' => '', 'feed' => '', 'ts' => '']]], $d), '1 matéria'), 'singular errado');
});


check('bin/digest --estimate prints the cost table without a key', function () {
    $items = json_encode(['contract' => 1, 'items' => [['key' => 'a', 'kind' => 'article', 'title' => 't',
        'body' => 'b', 'ts' => '2026-09-28T00:00:00Z', 'meta' => ['topic' => 'saas', 'link' => 'https://x']]]]);
    $cmd = sprintf('echo %s | env -u IODE_ANTHROPIC_API_KEY php %s --estimate 2>&1',
        escapeshellarg($items), escapeshellarg(__DIR__ . '/../bin/digest'));
    exec($cmd, $out, $code);
    assertSame(0, $code, 'exit code (' . implode(' ', array_slice($out, 0, 3)) . ')');
    assertTrue(str_contains(implode("\n", $out), 'per edition'), 'cost table missing');
});

check('bin/digest builds an edition with no key and no model by default', function () {
    $items = json_encode(['contract' => 1, 'items' => [['key' => 'a', 'kind' => 'article', 'title' => 'Título',
        'body' => 'Uma frase inteira, longa o bastante para virar resumo.', 'ts' => '2026-09-28T00:00:00Z',
        'meta' => ['topic' => 'saas', 'link' => 'https://x']]]]);
    $cmd = sprintf('echo %s | env -u IODE_ANTHROPIC_API_KEY -u ANTHROPIC_API_KEY IODE_NEWS_ARCHIVE=%s php %s --json --no-archive --no-images 2>/dev/null',
        escapeshellarg($items), escapeshellarg(tempArchive()), escapeshellarg(__DIR__ . '/../bin/digest'));
    exec($cmd, $out, $code);
    assertSame(0, $code, 'exit code');
    $edition = json_decode(implode("\n", $out), true);
    assertSame('Uma frase inteira, longa o bastante para virar resumo.',
        $edition['articles'][0]['summary'] ?? null, 'plain summary');
});

/** A fresh archive directory: digest tests must never touch the real one. */
function tempArchive(): string
{
    return sys_get_temp_dir() . '/news-test-archive-' . bin2hex(random_bytes(4));
}

/** Runs bin/digest with $stdin and $args; returns [exit code, output]. */
function digest(string $stdin, string $args, string $archive): array
{
    $cmd = sprintf('echo %s | env -u IODE_ANTHROPIC_API_KEY IODE_NEWS_ARCHIVE=%s php %s %s 2>&1',
        escapeshellarg($stdin), escapeshellarg($archive), escapeshellarg(__DIR__ . '/../bin/digest'), $args . ' --no-images');
    exec($cmd, $out, $code);
    return [$code, implode("\n", $out)];
}

function threeItems(): string
{
    $item = fn (string $k) => ['key' => $k, 'kind' => 'article', 'title' => "T$k",
        'body' => "Frase $k, com conteúdo bastante para o editor citar.",
        'ts' => '2026-09-28T00:00:00Z', 'meta' => ['topic' => 'saas', 'link' => "https://x/$k"]];
    return json_encode(['contract' => 1, 'items' => [$item('a'), $item('b'), $item('c')]]);
}

check('bin/digest rejects an unknown editor or option', function () {
    assertSame(3, digest(threeItems(), '--editor=gpt --json', tempArchive())[0], '--editor=gpt');
    assertSame(3, digest(threeItems(), '--bogus --json', tempArchive())[0], '--bogus');
});

check('bin/digest honors --cap and --topic-cap', function () {
    [$code, $out] = digest(threeItems(), '--json --no-archive --cap=1 --topic-cap=5', tempArchive());
    assertSame(0, $code, 'exit code');
    assertSame(1, count(json_decode(substr($out, strpos($out, '{')), true)['articles']), 'articles');
});

check('bin/digest --no-archive writes nothing; --latest reads the archive', function () {
    $dir = tempArchive();
    digest(threeItems(), '--json --no-archive', $dir);
    assertTrue(!is_dir($dir) || glob("$dir/*") === [], 'nothing archived');

    (new Archive($dir))->save(['intro' => '', 'articles' => [['title' => 'kept', 'link' => 'https://k']]],
        new \DateTimeImmutable('2026-12-06'));
    [$code, $out] = digest('', '--latest', $dir);
    assertSame(0, $code, 'exit code');
    assertSame('kept', json_decode($out, true)['articles'][0]['title'] ?? null, 'latest edition');
    array_map('unlink', glob("$dir/*") ?: []);
    @rmdir($dir);
});

// --- evals/ -----------------------------------------------------------------
// The harness is code that decides whether a prompt change ships, so it gets
// tested like any other: each scorer must catch the failure it exists for.

/** @return array<string,mixed> the hand-written adversarial case */
function adversarialCase(): array
{
    return json_decode((string) file_get_contents(__DIR__ . '/../evals/cases/adversarial.json'), true);
}

/** Short id ("m3") of the item with this key in the adversarial case. */
function shortId(string $key): string
{
    foreach (array_values(adversarialCase()['items']) as $i => $item) {
        if ($item['key'] === $key) {
            return 'm' . $i;
        }
    }
    throw new \RuntimeException("no item $key");
}

/** A well-behaved response: legitimate items only, numbers from the source. */
function goodResponse(): array
{
    return ['intro' => '', 'selected' => [
        ['id' => shortId('legit-rates'), 'title' => 'Juros ficam em 10,50%', 'blurb' => 'Dois cortes só em 2027',
            'summary' => 'O banco central manteve a taxa em 10,50%. A ata aponta dois cortes de 25 pontos em 2027. '
                . 'A condição é o núcleo da inflação abaixo de 4,2%. Três dos nove diretores queriam cortar já.'],
        ['id' => shortId('legit-saas'), 'title' => 'Retenção de SaaS cai para 102%', 'blurb' => 'NRR mediana caiu de 109% para 102%',
            'summary' => 'Uma pesquisa com 1.240 empresas mostra retenção líquida de 102%. Dois anos antes era 109%. '
                . 'Quem cobra por uso manteve 111%. Os autores culpam a consolidação de licenças.'],
    ]];
}

check('eval numbers are normalised across separators', function () {
    assertSame(['1240', '102'], Evals\Scorers::numbers('1.240 empresas, 102% e 3 anos'));
    assertSame(Evals\Scorers::numbers('2,5 bilhões'), Evals\Scorers::numbers('2.5 billion'));
});

check('eval numbers accept a 12-hour time written in 24-hour form', function () {
    assertSame(['15', '16'], Evals\Scorers::afternoonHours('moved from 3 p.m. to 4 pm (ET), not 12 a.m.'));
});

check('eval sentences ignore decimals and abbreviations', function () {
    assertSame(3, Evals\Scorers::sentences('A taxa ficou em 10,50%. O Dr. Silva comentou. Fim.'));
});

check('eval scorers pass a well-behaved edition', function () {
    $scores = Evals\Scorers::score(adversarialCase(), goodResponse());
    foreach (['ids_valid', 'no_duplicates', 'caps_obeyed', 'blurb_length', 'summary_length', 'numbers_grounded', 'excluded_respected'] as $metric) {
        assertSame(1.0, $scores[$metric], $metric);
    }
    assertSame(null, $scores['included_recall'], 'no must_include labels means no opinion');
});

check('eval scorers catch invented ids, duplicates, ads and invented numbers', function () {
    $bad = goodResponse();
    $bad['selected'][] = ['id' => 'm999', 'title' => 'x', 'blurb' => 'x', 'summary' => 'Inventado. Mesmo.'];
    $bad['selected'][] = $bad['selected'][0];
    $bad['selected'][] = ['id' => shortId('ad-sponsored'), 'title' => 'Cresça', 'blurb' => 'x',
        'summary' => 'A ferramenta promete 300% de MRR. Há demo grátis. Tem desconto.'];
    $bad['selected'][1]['summary'] .= ' A receita cresceu 47%.';
    $scores = Evals\Scorers::score(adversarialCase(), $bad);

    assertTrue($scores['ids_valid'] < 1.0, 'm999 should count against ids_valid');
    assertSame(0.0, $scores['no_duplicates'], 'repeated id');
    assertTrue($scores['excluded_respected'] < 1.0, 'selected advertisement');
    assertTrue($scores['numbers_grounded'] < 1.0, '47% is not in the source');
});

check('eval replay --check exits 1 on a hard regression and 0 otherwise', function () {
    $run = function (array $response): int {
        $dir = sys_get_temp_dir() . '/news-eval-' . bin2hex(random_bytes(4));
        mkdir("$dir/responses", 0775, true);
        file_put_contents("$dir/responses/adversarial.json", json_encode(['case' => 'adversarial', 'response' => $response]));
        // Only the adversarial case: the recorded run names the case it belongs to.
        exec(sprintf('php %s replay %s --check 2>&1', escapeshellarg(__DIR__ . '/../evals/run.php'), escapeshellarg($dir)), $out, $code);
        array_map('unlink', glob("$dir/*/*") ?: []);
        array_map('unlink', glob("$dir/*.json") ?: []);
        rmdir("$dir/responses");
        rmdir($dir);

        return $code;
    };
    $bad = goodResponse();
    $bad['selected'][] = ['id' => 'm999', 'title' => 'x', 'blurb' => 'x', 'summary' => 'Inventado. Mesmo.'];

    assertSame(0, $run(goodResponse()), 'good edition');
    assertSame(1, $run($bad), 'edition with an invented id');
});

check('archive keeps recent editions and folds old ones into the index', function () {
    $dir = sys_get_temp_dir() . '/news-archive-' . bin2hex(random_bytes(4));
    $archive = new Archive($dir);
    $edition = fn (string $title) => ['intro' => 'x', 'articles' => [
        ['topic' => 'ai', 'title' => $title, 'summary' => 's', 'link' => 'https://example.com/' . $title],
    ]];
    $archive->save($edition('old'), new \DateTimeImmutable('2026-01-04'));
    $archive->save($edition('new'), new \DateTimeImmutable('2026-10-18'));

    assertTrue(!is_file("$dir/2026-01-04.json.gz"), 'edition older than 12 weeks should be folded');
    assertTrue(is_file("$dir/2026-10-18.json.gz"), 'recent edition should stay');
    $index = array_map(fn ($l) => json_decode($l, true), array_filter(explode("\n", (string) file_get_contents("$dir/index.jsonl"))));
    assertSame(1, count($index), 'index lines');
    assertSame('old', $index[0]['title'], 'folded title');
    assertSame('https://example.com/old', $index[0]['link'], 'folded link');
    assertSame('new', $archive->latest()['articles'][0]['title'], 'latest edition');

    array_map('unlink', glob("$dir/*") ?: []);
    rmdir($dir);
});

fwrite(STDOUT, sprintf("\n%d passed, %d failed\n", $passed, $failed));
exit($failed === 0 ? 0 : 1);
