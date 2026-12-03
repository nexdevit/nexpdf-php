<?php
// php tests/sync.php — the sync client's logic (Nexdevit\NexPdf\Sync) against a scripted server
// (tests/sync_fake_server.php, a child process) and a stub engine: SSE parsing, WebSocket framing,
// echo skipping, seq handling, flushing, reconnects, refusals and the WebSocket -> SSE fallback. No
// native library needed (the merge rules are tested in Rust); tests/sync_e2e.php uses the real engine.
declare(strict_types=1);

use Nexdevit\NexPdf\NexPdfException;
use Nexdevit\NexPdf\Sync;
use Nexdevit\NexPdf\SyncEngine;
use Nexdevit\NexPdf\SyncSocket;
use Nexdevit\NexPdf\SyncSseParser;

spl_autoload_register(function (string $class): void {
    $file = __DIR__ . '/../src/' . substr($class, strlen('Nexdevit\\NexPdf\\')) . '.php';
    if (str_starts_with($class, 'Nexdevit\\NexPdf\\') && is_file($file)) {
        require $file;
    }
});

$passed = 0;

function check(bool $ok, string $what): void
{
    if (!$ok) {
        fwrite(STDERR, "check failed: $what\n");
        debug_print_backtrace();
        exit(1);
    }
}

/** Records engine calls; $pending are the local changes export returns. */
final class StubEngine implements SyncEngine
{
    public ?string $clientId = null;
    public array $pending = [];
    public int $clock = 0;
    /** @var list<array> */
    public array $applied = [];
    public bool $failApply = false;

    public function syncSetClientId(string $clientId): void
    {
        $this->clientId = $clientId;
    }

    public function syncExportLocalJson(int $sinceVersion): string
    {
        $changes = array_values(array_filter($this->pending, fn ($c) => $c['version']['lamport'] > $sinceVersion));
        return json_encode(['format' => 'nexpdf-sync/2', 'client' => $this->clientId, 'clock' => $this->clock, 'changes' => $changes]);
    }

    public function syncApplyJson(string $changesJson): string
    {
        if ($this->failApply) {
            throw new NexPdfException('apply failed');
        }
        $set = json_decode($changesJson, true);
        $this->applied[] = ['set' => $set, 'json' => $changesJson];
        $conflicts = [];
        foreach ($set['changes'] as $c) {
            $this->clock = max($this->clock, $c['version']['lamport']);
            if (!empty($c['data']['conflict'])) {
                $conflicts[] = ['id' => $c['id'], 'winner' => 'remote', 'local' => [], 'remote' => $c['version']];
            }
        }
        return json_encode(['ok' => true, 'clock' => $this->clock, 'applied' => array_column($set['changes'], 'id'),
            'ignored' => [], 'conflicts' => $conflicts, 'errors' => []]);
    }

    public function edit(string $id): void
    {
        $this->clock++;
        $this->pending[] = ['id' => $id, 'type' => 'annotation', 'version' => ['lamport' => $this->clock, 'client' => $this->clientId],
            'deleted' => false, 'data' => ['page' => 0]];
    }
}

function change(string $id, string $client, int $lamport, array $data = ['page' => 0]): array
{
    return ['id' => $id, 'type' => 'annotation', 'version' => ['lamport' => $lamport, 'client' => $client], 'deleted' => false, 'data' => $data];
}

/** The scripted server process. */
final class FakeServer
{
    public string $url;
    /** @var list<array> */
    public array $records = [];
    private $proc;
    private $in;
    private $out;
    private string $buf = '';
    private int $acks = 0;

    public function __construct()
    {
        $this->proc = proc_open([PHP_BINARY, __DIR__ . '/sync_fake_server.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
        [$this->in, $this->out] = $pipes;
        stream_set_blocking($this->out, false);
        $port = null;
        for ($i = 0; $i < 500 && $port === null; $i++) {
            $this->pump();
            foreach ($this->records as $r) {
                $port ??= $r['port'] ?? null;
            }
            usleep(10000);
        }
        check($port !== null, 'fake server started');
        $this->records = [];
        $this->url = "http://127.0.0.1:$port/s/abc/";
    }

    public function pump(): void
    {
        while (($d = fread($this->out, 65536)) !== '' && $d !== false) {
            $this->buf .= $d;
        }
        while (($nl = strpos($this->buf, "\n")) !== false) {
            $r = json_decode(substr($this->buf, 0, $nl), true);
            $this->buf = substr($this->buf, $nl + 1);
            if (($r['rec'] ?? '') === 'ack') {
                $this->acks++;
            } else {
                $this->records[] = $r;
            }
        }
    }

    public function cmd(array $c): void
    {
        $want = $this->acks + 1;
        fwrite($this->in, json_encode($c) . "\n");
        fflush($this->in);
        for ($i = 0; $i < 500 && $this->acks < $want; $i++) {
            usleep(2000);
            $this->pump();
        }
        check($this->acks >= $want, 'server ack');
    }

    public function send(int $stream, string $event, array $data): void
    {
        $this->cmd(['cmd' => 'send', 'stream' => $stream, 'event' => $event, 'data' => $data]);
    }

    /** @return list<array> */
    public function of(string $rec): array
    {
        $this->pump();
        return array_values(array_filter($this->records, fn ($r) => ($r['rec'] ?? '') === $rec));
    }

    public function stop(): void
    {
        fclose($this->in);
        fclose($this->out);
        proc_close($this->proc);
    }
}

/** Polls the client (and reads the server's log) until $cond holds. */
function until(Sync $sync, FakeServer $srv, callable $cond, string $what): void
{
    for ($i = 0; $i < 300; $i++) {
        $srv->pump();
        if ($cond()) {
            return;
        }
        $sync->poll(0.01);
    }
    check(false, "timed out waiting for $what");
}

function test(string $name, callable $f): void
{
    global $passed;
    $f();
    $passed++;
    echo "ok - $name\n";
}

test('SSE parser: split chunks, CRLF, comments, multi-line data, lone CR', function (): void {
    $got = [];
    $p = new SyncSseParser(function (string $e, string $d) use (&$got): void {
        $got[] = [$e, $d];
    });
    $p->push(": ping\n\nevent: hel");
    $p->push("lo\r\ndata: {\"seq\":1}\r");
    check($got === [], 'nothing before the blank line');
    $p->push("\n\r\ndata: a\ndata:b\n\nevent: x\rdata: y\r\r");
    check(count($got) === 2, 'a lone CR at the end waits for more');
    $p->push("\n");
    check($got === [['hello', '{"seq":1}'], ['message', "a\nb"], ['x', 'y']], 'events: ' . json_encode($got));
});

test('WebSocket framing: accept key, masked frames, lengths 125/126/65536', function (): void {
    check(SyncSocket::acceptKey('dGhlIHNhbXBsZSBub25jZQ==') === 's3pPLMBiTxaQ9kYGzzhZRbK+xOo=', 'RFC 6455 sample key');
    foreach ([0, 125, 126, 65535, 65536] as $n) {
        $payload = $n ? random_bytes($n) : "";
        $buf = SyncSocket::frame(0x1, $payload) . SyncSocket::frame(0x9, 'p', false) . "\x81";
        $frames = SyncSocket::parseFrames($buf);
        check(count($frames) === 2 && $frames[0] === [0x1, true, $payload] && $frames[1] === [0x9, true, 'p'], "frames of $n bytes");
        check($buf === "\x81", 'an incomplete frame stays');
    }
});

test('SSE: applies others\' changes, skips its own echoes, tracks seq, presence, reload and hello', function (): void {
    $srv = new FakeServer();
    $e = new StubEngine();
    $sync = new Sync($e, ['url' => $srv->url, 'clientId' => 'me', 'name' => 'Ana Lu', 'color' => '#FF0000', 'token' => 'nxt_t',
        'since' => 5, 'flushInterval' => 0, 'transport' => 'sse']);
    check($e->clientId === 'me', 'client id set on the engine');
    $events = ['remote' => [], 'presence' => [], 'conflict' => [], 'reload' => [], 'status' => []];
    foreach (array_keys($events) as $ev) {
        $sync->on($ev, function (...$a) use (&$events, $ev): void {
            $events[$ev][] = $a;
        });
    }
    check($sync->connect(0.01) === false, 'no hello yet');
    until($sync, $srv, fn () => count($srv->of('stream')) === 1, 'stream request');
    $st = $srv->of('stream')[0];
    check($st['kind'] === 'sse' && $st['query'] === ['since' => '5', 'client' => 'me', 'name' => 'Ana Lu', 'color' => '#FF0000'], 'query ' . json_encode($st['query']));
    check($st['headers']['authorization'] === 'Bearer nxt_t' && $st['headers']['x-client'] === 'me' && $st['headers']['accept'] === 'text/event-stream', 'headers');
    $srv->send(0, 'hello', ['seq' => 7, 'clock' => 0, 'client' => 'me', 'role' => 'editor']);
    check($sync->connect(5.0) === true && $sync->status() === 'online' && $sync->transport() === 'sse', 'online over SSE');
    $empty = new stdClass();
    $srv->send(0, 'changes', ['format' => 'nexpdf-sync/2', 'seq' => 9, 'changes' => [
        change('a1', 'bob', 3), change('mine', 'me', 4), change('a2', 'bob', 5, ['conflict' => true]),
        ['id' => 'gone', 'type' => 'annotation', 'version' => ['lamport' => 6, 'client' => 'bob'], 'deleted' => true, 'data' => $empty, 'props' => $empty],
    ]]);
    until($sync, $srv, fn () => $sync->seq() === 9, 'seq 9');
    check(count($e->applied) === 1 && array_column($e->applied[0]['set']['changes'], 'id') === ['a1', 'a2', 'gone'], 'echo skipped');
    check(str_contains($e->applied[0]['json'], '"data":{},"props":{}'), 'empty objects stay objects: ' . $e->applied[0]['json']);
    check(count($events['remote']) === 1 && $events['remote'][0][0]['applied'] === ['a1', 'a2', 'gone'], 'remote event');
    check(count($events['conflict']) === 1 && $events['conflict'][0][0][0]['id'] === 'a2', 'conflict event');
    // Only echoes: nothing to apply, seq still moves.
    $srv->send(0, 'changes', ['seq' => 10, 'changes' => [change('mine2', 'me', 7)]]);
    until($sync, $srv, fn () => $sync->seq() === 10, 'seq 10');
    check(count($e->applied) === 1, 'nothing applied for echoes');
    // A failed apply does not advance seq.
    $e->failApply = true;
    $errors = [];
    $sync->on('error', function (Throwable $t) use (&$errors): void {
        $errors[] = $t->getMessage();
    });
    $srv->send(0, 'changes', ['seq' => 11, 'changes' => [change('b1', 'bob', 8)]]);
    until($sync, $srv, function () use (&$errors) { return $errors !== []; }, 'apply error');
    check($sync->seq() === 10 && $errors === ['apply failed'], 'seq kept after a failed apply');
    $e->failApply = false;
    $srv->send(0, 'presence', ['peers' => [
        ['client' => 'me', 'name' => 'Ana', 'page' => 0, 'cursor' => null],
        ['client' => 'bob', 'name' => 'Bob', 'color' => '#00FF00', 'page' => 2, 'cursor' => ['x' => 1.5, 'y' => 2]],
    ]]);
    until($sync, $srv, fn () => $sync->peers() !== [], 'peers');
    check(count($sync->peers()) === 1 && $sync->peers()[0]['client'] === 'bob' && $sync->peers()[0]['cursor'] === ['x' => 1.5, 'y' => 2], 'own presence filtered');
    $srv->send(0, 'reload', ['seq' => 30]);
    until($sync, $srv, function () use (&$events) { return $events['reload'] !== []; }, 'reload');
    check($events['reload'][0][0] === 30 && $sync->seq() === 30, 'reload seq');
    $sync->handleEvent('hello', '{"seq":4}');
    check($sync->seq() === 0, 'hello below our seq resets seq');
    $sync->handleEvent('hello', ['seq' => 4]);
    check($sync->seq() === 0, 'hello at our seq keeps it');
    $sync->setPresence(1, [3, 4]);
    $pr = $srv->of('presence');
    check(count($pr) === 1 && $pr[0]['via'] === 'http' && $pr[0]['body'] === ['client' => 'me', 'name' => 'Ana Lu', 'color' => '#FF0000', 'page' => 1, 'cursor' => ['x' => 3, 'y' => 4]], 'presence POST');
    check(array_column($events['status'], 0) === ['connecting', 'online'], 'status events ' . json_encode($events['status']));
    $sync->close();
    check($sync->status() === 'closed' && $sync->transport() === null, 'closed');
    $srv->stop();
});

test('flush: pushes only new local changes, null when none, retried after a failure', function (): void {
    $srv = new FakeServer();
    $e = new StubEngine();
    $sync = new Sync($e, ['url' => $srv->url, 'clientId' => 'me', 'flushInterval' => 0, 'transport' => 'sse']);
    $pushed = [];
    $sync->on('pushed', function (array $r) use (&$pushed): void {
        $pushed[] = $r;
    });
    check($sync->flush() === null, 'nothing to push');
    $e->edit('x1');
    $e->edit('x2');
    $r = $sync->flush();
    check($r !== null && $r['ok'] === true && $r['applied'] === ['x1', 'x2'] && $sync->pushedClock() === 2, 'first push');
    check(count($pushed) === 1, 'pushed event');
    $p = $srv->of('push');
    check(count($p) === 1 && $p[0]['headers']['x-client'] === 'me' && $p[0]['headers']['content-type'] === 'application/json', 'POST headers');
    check($sync->flush() === null, 'nothing new');
    $e->edit('x3');
    $srv->cmd(['cmd' => 'set', 'failPush' => true]);
    try {
        $sync->flush();
        check(false, 'a failed push throws');
    } catch (NexPdfException $ex) {
        check(str_contains($ex->getMessage(), 'HTTP 500 boom') && $ex->getCode() === 500, 'push error: ' . $ex->getMessage());
    }
    check($sync->pushedClock() === 2, 'pushedClock kept after a failure');
    $srv->cmd(['cmd' => 'set', 'failPush' => false]);
    $r = $sync->flush();
    check($r['applied'] === ['x3'] && $sync->pushedClock() === 3, 'retried');
    $sync->close();
    $srv->stop();
});

test('the flush interval pushes from the event loop; downloadDocument sets seq', function (): void {
    $srv = new FakeServer();
    $e = new StubEngine();
    $sync = new Sync($e, ['url' => $srv->url, 'clientId' => 'me', 'flushInterval' => 0.05, 'transport' => 'sse']);
    check($sync->downloadDocument() === '%PDF-1.7 fake' && $sync->seq() === 42, 'document and X-Sync-Seq');
    $sync->connect(0.01);
    until($sync, $srv, fn () => count($srv->of('stream')) === 1, 'stream');
    check($srv->of('stream')[0]['query']['since'] === '42', 'since from the download');
    $srv->send(0, 'hello', ['seq' => 42]);
    check($sync->connect(5.0), 'online');
    $e->edit('t1');
    until($sync, $srv, fn () => count($srv->of('push')) === 1, 'timed push');
    check($sync->pushedClock() === 1, 'pushed by the timer');
    $sync->close();
    $srv->stop();
});

test('reconnects after the stream ends, resuming from the last seq', function (): void {
    $srv = new FakeServer();
    $sync = new Sync(new StubEngine(), ['url' => $srv->url, 'clientId' => 'me', 'flushInterval' => 0, 'reconnectDelay' => 0.05, 'transport' => 'sse']);
    $sync->connect(0.01);
    until($sync, $srv, fn () => count($srv->of('stream')) === 1, 'stream');
    $srv->send(0, 'hello', ['seq' => 0]);
    $srv->send(0, 'changes', ['seq' => 12, 'changes' => [change('r1', 'bob', 1)]]);
    until($sync, $srv, fn () => $sync->seq() === 12, 'seq 12');
    $srv->cmd(['cmd' => 'end', 'stream' => 0]);
    until($sync, $srv, fn () => $sync->status() === 'offline', 'offline');
    until($sync, $srv, fn () => count($srv->of('stream')) === 2, 'second stream');
    check($srv->of('stream')[1]['query']['since'] === '12', 'resumes from seq');
    $srv->send(1, 'hello', ['seq' => 12]);
    until($sync, $srv, fn () => $sync->status() === 'online', 'online again');
    $sync->close();
    $srv->stop();
});

test('a refused token is not retried', function (): void {
    $srv = new FakeServer();
    $srv->cmd(['cmd' => 'set', 'streamStatus' => 401]);
    $sync = new Sync(new StubEngine(), ['url' => $srv->url, 'token' => 'bad', 'flushInterval' => 0, 'reconnectDelay' => 0.01, 'transport' => 'sse']);
    $errors = [];
    $sync->on('error', function (Throwable $t) use (&$errors): void {
        $errors[] = $t->getMessage();
    });
    try {
        $sync->connect(5.0);
        check(false, 'connect throws');
    } catch (NexPdfException $ex) {
        check($ex->getCode() === 401 && str_contains($ex->getMessage(), 'HTTP 401'), 'fatal error: ' . $ex->getMessage());
    }
    check($sync->status() === 'closed' && $errors === ['sync stream: HTTP 401'], 'closed, one error');
    $sync->run(null, 0.1);
    check(count($srv->of('stream')) === 1, 'no retry');
    // Forced WebSocket: a refused handshake is final too.
    $srv->cmd(['cmd' => 'set', 'wsStatus' => 403]);
    $ws = new Sync(new StubEngine(), ['url' => $srv->url, 'flushInterval' => 0, 'reconnectDelay' => 0.01, 'transport' => 'websocket']);
    try {
        $ws->connect(5.0);
        check(false, 'connect throws (socket)');
    } catch (NexPdfException $ex) {
        check($ex->getCode() === 403, 'socket refusal: ' . $ex->getMessage());
    }
    $ws->run(null, 0.1);
    check(count($srv->of('stream')) === 2 && $ws->status() === 'closed', 'no socket retry');
    $srv->stop();
});

test('prefers a WebSocket: token as subprotocol, pings, changes, pushes and presence over the socket', function (): void {
    $srv = new FakeServer();
    $e = new StubEngine();
    $sync = new Sync($e, ['url' => $srv->url, 'clientId' => 'me', 'name' => 'Ana', 'token' => 'nxt_t', 'flushInterval' => 0]);
    $sync->connect(0.01);
    until($sync, $srv, fn () => count($srv->of('stream')) === 1, 'socket request');
    $st = $srv->of('stream')[0];
    check($st['kind'] === 'ws' && $st['query']['client'] === 'me' && $st['query']['since'] === '0', 'socket query');
    check($st['headers']['sec-websocket-protocol'] === 'nexpdf-sync, bearer.nxt_t' && $st['headers']['authorization'] === 'Bearer nxt_t'
        && $st['headers']['x-client'] === 'me', 'socket headers ' . json_encode($st['headers']));
    until($sync, $srv, fn () => count($srv->of('pong')) === 1, 'pong');
    check($srv->of('pong')[0]['payload'] === 'hb', 'ping answered');
    $srv->send(0, 'hello', ['seq' => 0, 'transport' => 'websocket']);
    check($sync->connect(5.0) && $sync->transport() === 'websocket', 'online over the socket');
    $srv->send(0, 'changes', ['seq' => 3, 'changes' => [change('w1', 'bob', 1), change('w0', 'me', 2)]]);
    until($sync, $srv, fn () => $sync->seq() === 3, 'socket changes');
    check(array_column($e->applied[0]['set']['changes'], 'id') === ['w1'], 'socket echo skipped');
    $e->edit('p1');
    $r = $sync->flush();
    check($r !== null && $r['status'] === 200 && $r['applied'] === ['p1'] && $sync->pushedClock() === $e->clock, 'socket push');
    $p = $srv->of('push');
    check(count($p) === 1 && $p[0]['via'] === 'ws' && $p[0]['id'] === 1 && $p[0]['set']['changes'][0]['id'] === 'p1', 'push message');
    $sync->setPresence(2, ['x' => 5, 'y' => 6]);
    until($sync, $srv, fn () => count($srv->of('presence')) === 1, 'socket presence');
    $pr = $srv->of('presence')[0];
    check($pr['via'] === 'ws' && $pr['body']['type'] === 'presence' && $pr['body']['page'] === 2 && $pr['body']['cursor'] === ['x' => 5, 'y' => 6], 'presence message');
    $srv->cmd(['cmd' => 'set', 'failPush' => true]);
    $e->edit('p2');
    try {
        $sync->flush();
        check(false, 'a refused socket push throws');
    } catch (NexPdfException $ex) {
        check($ex->getCode() === 500, 'socket push status');
    }
    $sync->close();
    until($sync, $srv, fn () => count($srv->of('wsclose')) === 1, 'close frame');
    $srv->stop();
});

test('falls back to SSE when the socket cannot be opened, and stays there', function (): void {
    $srv = new FakeServer();
    $srv->cmd(['cmd' => 'set', 'wsStatus' => 400]);
    $sync = new Sync(new StubEngine(), ['url' => $srv->url, 'clientId' => 'me', 'flushInterval' => 0, 'reconnectDelay' => 0.05]);
    $errors = [];
    $sync->on('error', function (Throwable $t) use (&$errors): void {
        $errors[] = $t->getMessage();
    });
    $sync->connect(0.01);
    until($sync, $srv, fn () => count($srv->of('stream')) === 2, 'SSE request after the socket');
    check(array_column($srv->of('stream'), 'kind') === ['ws', 'sse'], 'socket then SSE');
    // The refused upgrade is no stream: the SSE connection is the server's stream 0.
    $srv->send(0, 'hello', ['seq' => 0]);
    check($sync->connect(5.0) && $sync->transport() === 'sse', 'online over SSE');
    $srv->cmd(['cmd' => 'end', 'stream' => 0]);
    until($sync, $srv, fn () => count($srv->of('stream')) === 3, 'reconnect');
    check($srv->of('stream')[2]['kind'] === 'sse', 'stays on SSE');
    check($errors === [], 'no error for the fallback: ' . json_encode($errors));
    $sync->close();
    $srv->stop();
});

test('a socket that was online reconnects as a socket', function (): void {
    $srv = new FakeServer();
    $sync = new Sync(new StubEngine(), ['url' => $srv->url, 'clientId' => 'me', 'flushInterval' => 0, 'reconnectDelay' => 0.05]);
    $sync->connect(0.01);
    until($sync, $srv, fn () => count($srv->of('stream')) === 1, 'socket');
    $srv->send(0, 'hello', ['seq' => 0]);
    check($sync->connect(5.0), 'online');
    $srv->send(0, 'changes', ['seq' => 4, 'changes' => []]);
    until($sync, $srv, fn () => $sync->seq() === 4, 'seq 4');
    $srv->cmd(['cmd' => 'end', 'stream' => 0]);
    until($sync, $srv, fn () => count($srv->of('stream')) === 2, 'reconnect');
    check($srv->of('stream')[1]['kind'] === 'ws' && $srv->of('stream')[1]['query']['since'] === '4', 'socket again, from seq 4');
    $sync->close();
    $srv->stop();
});

test('options are checked', function (): void {
    foreach ([[], ['url' => 'ftp://x'], ['url' => 'http://x', 'transport' => 'carrier-pigeon']] as $o) {
        try {
            new Sync(new StubEngine(), $o);
            check(false, 'bad options accepted: ' . json_encode($o));
        } catch (InvalidArgumentException | NexPdfException) {
        }
    }
    $s = new Sync(new StubEngine(), ['url' => 'http://127.0.0.1:1/']);
    check(preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $s->clientId) === 1, 'random UUID client id');
});

echo "sync: $passed passed\n";
