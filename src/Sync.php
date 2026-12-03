<?php
declare(strict_types=1);

namespace Nexdevit\NexPdf;

/**
 * Real-time collaboration with a NexPDF WebViewer server (`/api/sync/*`, protocol in
 * crates/nexpdf-annot/SYNC.md): this document's changes (annotations, comments, form values,
 * bookmarks, pages) are pushed to the server and other people's changes are merged in. Same
 * behaviour as the web, Node.js, Swift and Android clients.
 *
 * PHP runs one thread, so the client has an explicit event loop: {@see connect()} opens the
 * connection and waits until the server said hello, then {@see poll()} or {@see run()} read events,
 * apply remote changes, push local ones every `flushInterval` and reconnect after a drop. Callbacks
 * run inside those calls. Every engine call happens on the calling thread, so engine calls never
 * interleave; edit the document between polls.
 *
 *   $base = 'https://host/s/<session>';
 *   $sync = new Sync(new class implements SyncEngine { ... } or a Document, ['url' => $base, 'token' => $t]);
 *   $doc = Document::openBytes($sync->downloadDocument());   // start from the server's copy
 *   $sync->attach($doc);
 *   $sync->on('remote', fn (array $report) => print("merged\n"));
 *   $sync->connect();
 *   $doc->addAnnotation(...);
 *   $sync->flush();                                           // or let run() push it
 *   $sync->run(fn () => false, 10.0);                         // serve events for 10 s
 *
 * Transports: `auto` (default) opens a WebSocket (`/api/sync/ws`, subprotocol `nexpdf-sync`, the
 * token also as `bearer.<token>`) and switches to Server-Sent Events + POST for the rest of the
 * session if the socket never reaches `hello`; `websocket` or `sse` forces one. Reconnects with
 * backoff (reconnectDelay, doubling up to 30 s), never after 401, 402, 403 or 404. Standard library
 * only (stream sockets, `tls://` with certificate and host name checks).
 *
 * Events ({@see on()}): `remote` (array $applyReport, object $changeSet), `pushed` (array $result),
 * `conflict` (array $conflicts), `presence` (list<array> $peers), `status` (string), `reload`
 * (int $seq: download the document again and attach() it), `error` (\Throwable).
 */
final class Sync
{
    public const STATUS_CONNECTING = 'connecting';
    public const STATUS_ONLINE = 'online';
    public const STATUS_OFFLINE = 'offline';
    public const STATUS_CLOSED = 'closed';

    private const EVENTS = ['remote', 'pushed', 'conflict', 'presence', 'status', 'reload', 'error'];
    private const FATAL = [401, 402, 403, 404];
    private const MAX_DELAY = 30.0;
    /** The server sends something every 15 s; a connection silent this long is dropped. */
    private const IDLE_TIMEOUT = 90.0;
    private const PUSH_TIMEOUT = 120.0;
    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    public readonly string $clientId;

    private SyncEngine $engine;
    private string $base;
    private string $name;
    private string $color;
    private ?string $token;
    private float $flushInterval;
    private float $reconnectDelay;
    private float $connectTimeout;
    private string $mode;
    /** @var array<string, mixed> */
    private array $ssl;

    private int $seq;
    private int $pushedClock = 0;
    /** @var list<array<string, mixed>> */
    private array $peers = [];
    private string $status = self::STATUS_CLOSED;
    private ?string $transport = null;
    /** @var array<string, list<callable>> */
    private array $handlers = [];

    private bool $closed = true;
    private ?\Throwable $fatal = null;
    private float $delay;
    private ?float $retryAt = null;
    private ?float $nextFlush = null;
    /** The socket never got to hello in this session (`auto` then stays on SSE). */
    private bool $socketFailed = false;
    private ?SyncSocket $socket = null;
    private bool $socketHello = false;
    private ?SyncHttp $stream = null;
    private ?SyncSseParser $parser = null;
    /** Transport being opened (set as {@see $transport} on hello). */
    private ?string $opening = null;
    private float $openedAt = 0.0;
    private float $lastRead = 0.0;
    /** @var list<array{0: string, 1: mixed}> events read but not handled yet, in order */
    private array $inbox = [];
    /** @var array<int, array<string, mixed>|false|null> WebSocket push replies (false: socket closed) */
    private array $replies = [];
    private int $nextRequest = 1;
    private bool $flushing = false;
    private int $presencePage = 0;
    /** @var array{x: float|int, y: float|int}|null */
    private ?array $presenceCursor = null;

    /**
     * @param SyncEngine|Document $doc
     * @param array{url: string, clientId?: string, name?: string, color?: string, token?: string,
     *   since?: int, flushInterval?: float, reconnectDelay?: float, connectTimeout?: float,
     *   transport?: 'auto'|'websocket'|'sse', ssl?: array<string, mixed>} $options
     *   url: `https://host` (local mode) or a session URL `https://host/s/<id>`; clientId: stable id of
     *   this device ([A-Za-z0-9-_.:@], at most 64; random UUID by default); token: session token;
     *   since: server sequence to resume from; flushInterval: seconds between pushes in run()/poll()
     *   (default 1, 0 = only flush()); reconnectDelay: first retry delay in seconds (default 1);
     *   connectTimeout: seconds for a connection and its hello (default 15); ssl: extra `ssl` stream
     *   context options (cafile, ...).
     */
    public function __construct(SyncEngine|Document $doc, array $options)
    {
        if (!isset($options['url']) || !\is_string($options['url']) || $options['url'] === '') {
            throw new \InvalidArgumentException('Sync needs options["url"]');
        }
        $this->base = rtrim($options['url'], '/');
        SyncHttp::parseUrl($this->base);
        $this->clientId = ($options['clientId'] ?? '') !== '' ? (string) $options['clientId'] : self::uuid();
        $this->name = (string) ($options['name'] ?? '');
        $this->color = (string) ($options['color'] ?? '');
        $this->token = ($options['token'] ?? '') !== '' ? (string) $options['token'] : null;
        $this->seq = (int) ($options['since'] ?? 0);
        $this->flushInterval = (float) ($options['flushInterval'] ?? 1.0);
        $this->reconnectDelay = max(0.0, (float) ($options['reconnectDelay'] ?? 1.0));
        $this->connectTimeout = (float) ($options['connectTimeout'] ?? 15.0);
        $this->mode = (string) ($options['transport'] ?? 'auto');
        if (!\in_array($this->mode, ['auto', 'websocket', 'sse'], true)) {
            throw new \InvalidArgumentException("Sync: unknown transport {$this->mode}");
        }
        $this->ssl = $options['ssl'] ?? [];
        $this->delay = $this->reconnectDelay;
        $this->engine = self::engineOf($doc);
        $this->engine->syncSetClientId($this->clientId);
    }

    /** Last server sequence seen (pass it as `since` to resume). */
    public function seq(): int
    {
        return $this->seq;
    }

    /** Lamport clock of the last successful push (local changes after it are pending). */
    public function pushedClock(): int
    {
        return $this->pushedClock;
    }

    /** connecting, online, offline or closed. */
    public function status(): string
    {
        return $this->status;
    }

    /** `websocket` or `sse` while connected, else null. */
    public function transport(): ?string
    {
        return $this->transport;
    }

    /**
     * The others connected to the document: client, name, color, page, cursor (['x','y'] in PDF points,
     * or null), user.
     * @return list<array<string, mixed>>
     */
    public function peers(): array
    {
        return $this->peers;
    }

    /** Adds a callback for an event (see the class comment); returns a function that removes it. */
    public function on(string $event, callable $handler): \Closure
    {
        if (!\in_array($event, self::EVENTS, true)) {
            throw new \InvalidArgumentException("Sync: unknown event $event");
        }
        $this->handlers[$event][] = $handler;
        return function () use ($event, $handler): void {
            $this->handlers[$event] = array_values(array_filter($this->handlers[$event] ?? [], fn ($h) => $h !== $handler));
        };
    }

    /**
     * Opens the connection and serves events until the server said hello: true once online, false
     * after $timeout seconds (the client keeps trying in later poll() / run() calls). Throws the
     * error when the server refused for good (401, 402, 403, 404); the client is then closed.
     */
    public function connect(float $timeout = 15.0): bool
    {
        if ($this->closed) {
            $this->closed = false;
            $this->fatal = null;
            $this->delay = $this->reconnectDelay;
            $this->nextFlush = $this->flushInterval > 0 ? microtime(true) + $this->flushInterval : null;
            $this->open();
        }
        $online = $this->run(fn () => $this->status === self::STATUS_ONLINE, $timeout);
        if (!$online && $this->fatal !== null) {
            throw $this->fatal;
        }
        return $online;
    }

    /**
     * One turn of the event loop: waits at most $timeout seconds for the server, handles what
     * arrived, pushes local changes when the flush interval is due and reconnects when it is time.
     */
    public function poll(float $timeout = 0.0): void
    {
        $this->step(max(0.0, $timeout));
    }

    /**
     * Runs the event loop until $until($this) returns true (true) or $timeout seconds passed or the
     * client closed (false). Without $until it serves events for $timeout seconds.
     */
    public function run(?callable $until = null, float $timeout = INF): bool
    {
        $deadline = microtime(true) + $timeout;
        for (;;) {
            if ($until !== null && $until($this)) {
                return true;
            }
            $left = $deadline - microtime(true);
            if ($this->closed || $left <= 0) {
                return false;
            }
            $this->step(min($left, 0.25));
        }
    }

    /**
     * Pushes the local changes made since the last push (over the socket when it is open, else POST
     * /api/sync/push) and returns the server's result, or null when there was nothing to push (or a
     * push is already waiting for its answer). Throws when the server did not take them; they are
     * pushed again next time.
     * @return array<string, mixed>|null
     */
    public function flush(): ?array
    {
        if ($this->flushing) {
            return null;
        }
        $this->flushing = true;
        try {
            $json = $this->engine->syncExportLocalJson($this->pushedClock);
            $set = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
            $clock = (int) ($set->clock ?? 0);
            if (empty($set->changes)) {
                $this->pushedClock = max($this->pushedClock, $clock);
                return null;
            }
            if ($this->socket !== null && $this->transport === 'websocket') {
                $id = $this->nextRequest++;
                $this->replies[$id] = null;
                try {
                    $this->socket->sendText('{"type":"push","id":' . $id . ',"changes":' . $json . '}');
                    $deadline = microtime(true) + self::PUSH_TIMEOUT;
                    while ($this->replies[$id] === null) {
                        $left = $deadline - microtime(true);
                        if ($left <= 0) {
                            throw new NexPdfException('sync push: no reply');
                        }
                        $this->step(min($left, 0.25));
                    }
                    $result = $this->replies[$id];
                } finally {
                    unset($this->replies[$id]);
                }
                if ($result === false) {
                    throw new NexPdfException('sync push: the socket closed before the reply');
                }
                $status = (int) ($result['status'] ?? 200);
            } else {
                [$status, , $body] = SyncHttp::request('POST', $this->base . '/api/sync/push', $this->headers(true), $json, 60.0, $this->ssl);
                $result = json_decode($body, true) ?: [];
            }
            if ($status !== 200 || ($result['ok'] ?? false) !== true) {
                throw new NexPdfException(trim("sync push: HTTP $status " . (\is_string($result['error'] ?? null) ? $result['error'] : '')), $status);
            }
            // Only now are these changes safe on the server.
            $this->pushedClock = max($this->pushedClock, $clock);
            if (!empty($result['conflicts'])) {
                $this->emit('conflict', $result['conflicts']);
            }
            $this->emit('pushed', $result);
            return $result;
        } finally {
            $this->flushing = false;
        }
    }

    /**
     * Shares where this person is: a page index and a cursor in PDF points (['x' => .., 'y' => ..] or
     * [x, y]; null = no cursor).
     */
    public function setPresence(int $page, ?array $cursor = null): void
    {
        $this->presencePage = $page;
        $this->presenceCursor = $cursor === null ? null
            : ['x' => $cursor['x'] ?? $cursor[0] ?? 0, 'y' => $cursor['y'] ?? $cursor[1] ?? 0];
        $p = ['client' => $this->clientId, 'name' => $this->name, 'color' => $this->color,
            'page' => $this->presencePage, 'cursor' => $this->presenceCursor];
        if ($this->socket !== null && $this->transport === 'websocket') {
            $this->socket->sendText(json_encode(['type' => 'presence'] + $p, self::JSON));
            return;
        }
        [$status] = SyncHttp::request('POST', $this->base . '/api/sync/presence', $this->headers(true), json_encode($p, self::JSON), 30.0, $this->ssl);
        if ($status !== 200) {
            throw new NexPdfException("sync presence: HTTP $status", $status);
        }
    }

    /** The server's current PDF (start point for a new copy, or after `reload`); sets seq from X-Sync-Seq. */
    public function downloadDocument(): string
    {
        [$status, $headers, $body] = SyncHttp::request('GET', $this->base . '/api/sync/document', $this->headers(), null, 120.0, $this->ssl);
        if ($status !== 200) {
            throw new NexPdfException("sync document: HTTP $status", $status);
        }
        $seq = $headers['x-sync-seq'] ?? '';
        if (preg_match('/^\d+$/', $seq)) {
            $this->seq = (int) $seq;
        }
        return $body;
    }

    /** Switches to another document (e.g. reopened after `reload`). */
    public function attach(SyncEngine|Document $doc): void
    {
        $this->engine = self::engineOf($doc);
        $this->engine->syncSetClientId($this->clientId);
        $this->pushedClock = 0;
    }

    /** Stops syncing (pending local edits stay in the document; flush() first to send them). */
    public function close(): void
    {
        $this->closed = true;
        $this->retryAt = $this->nextFlush = null;
        $this->dropConnection();
        $this->inbox = [];
        $this->setStatus(self::STATUS_CLOSED);
    }

    /**
     * Handles one server event, its data as JSON text or decoded (exposed for custom transports and
     * tests).
     */
    public function handleEvent(string $event, mixed $data): void
    {
        $v = $data;
        if (\is_string($data)) {
            try {
                $v = json_decode($data, false, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                $this->emit('error', $e);
                return;
            }
        }
        if (\is_array($v)) {
            $v = json_decode(json_encode($v, self::JSON), false);
        }
        if (!\is_object($v)) {
            $v = new \stdClass();
        }
        switch ($event) {
            case 'error':
                $this->emit('error', new NexPdfException('sync server: ' . (\is_string($v->error ?? null) ? $v->error : 'error')));
                break;
            case 'changes':
                $this->applyRemote($v);
                break;
            case 'presence':
                $peers = [];
                foreach ((array) ($v->peers ?? []) as $p) {
                    $p = json_decode(json_encode($p, self::JSON), true);
                    if (\is_array($p) && ($p['client'] ?? null) !== $this->clientId) {
                        $peers[] = $p;
                    }
                }
                $this->peers = $peers;
                $this->emit('presence', $peers);
                break;
            case 'reload':
                $this->seq = max($this->seq, (int) ($v->seq ?? 0));
                $this->emit('reload', $this->seq);
                break;
            case 'hello':
                // The server lost changes we saw (restored without its log): take everything again.
                if (\is_int($v->seq ?? null) && $v->seq < $this->seq) {
                    $this->seq = 0;
                }
                break;
        }
    }

    // ── internals ──

    private static function engineOf(SyncEngine|Document $doc): SyncEngine
    {
        return $doc instanceof Document ? new DocumentSyncEngine($doc) : $doc;
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = \chr((\ord($b[6]) & 0x0F) | 0x40);
        $b[8] = \chr((\ord($b[8]) & 0x3F) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /** Merges a batch from the server (skipping our own echoes); seq advances once it is applied. */
    private function applyRemote(object $set): void
    {
        $changes = array_values(array_filter((array) ($set->changes ?? []),
            fn ($c) => \is_object($c) && (($c->version->client ?? null) !== $this->clientId)));
        if ($changes) {
            $filtered = clone $set;
            $filtered->changes = $changes;
            try {
                $report = json_decode($this->engine->syncApplyJson(json_encode($filtered, self::JSON)), true, 512, JSON_THROW_ON_ERROR);
            } catch (\Throwable $e) {
                // Not applied: seq stays, so the next connection replays this batch.
                $this->emit('error', $e);
                return;
            }
            if (!empty($report['conflicts'])) {
                $this->emit('conflict', $report['conflicts']);
            }
            $this->emit('remote', $report, $filtered);
        }
        if (\is_int($set->seq ?? null)) {
            $this->seq = max($this->seq, $set->seq);
        }
    }

    /** @return array<string, string|null> */
    private function headers(bool $json = false): array
    {
        return [
            'X-Client' => $this->clientId,
            'Authorization' => $this->token !== null ? "Bearer {$this->token}" : null,
            'Content-Type' => $json ? 'application/json' : null,
        ];
    }

    private function query(): string
    {
        $q = ['since' => $this->seq, 'client' => $this->clientId];
        if ($this->name !== '') {
            $q['name'] = $this->name;
        }
        if ($this->color !== '') {
            $q['color'] = $this->color;
        }
        return http_build_query($q, '', '&', PHP_QUERY_RFC3986);
    }

    private function open(): void
    {
        if ($this->closed) {
            return;
        }
        $this->retryAt = null;
        $this->setStatus(self::STATUS_CONNECTING);
        if ($this->mode === 'websocket' || ($this->mode === 'auto' && !$this->socketFailed)) {
            $this->openSocket();
        } else {
            $this->openStream();
        }
    }

    private function openSocket(): void
    {
        $protocols = ['nexpdf-sync'];
        if ($this->token !== null) {
            $protocols[] = "bearer.{$this->token}";
        }
        $url = preg_replace('/^http/i', 'ws', $this->base) . '/api/sync/ws?' . $this->query();
        $this->socketHello = false;
        $this->opening = 'websocket';
        $this->openedAt = $this->lastRead = microtime(true);
        try {
            $this->socket = SyncSocket::open($url, $this->headers(), $protocols, $this->connectTimeout, $this->ssl);
        } catch (\Throwable $e) {
            $this->socketEnded($e);
        }
    }

    private function openStream(): void
    {
        $this->opening = 'sse';
        $this->openedAt = $this->lastRead = microtime(true);
        try {
            $this->stream = SyncHttp::open('GET', $this->base . '/api/sync/stream?' . $this->query(),
                $this->headers() + ['Accept' => 'text/event-stream', 'Cache-Control' => 'no-cache'], null, $this->connectTimeout, $this->ssl);
        } catch (\Throwable $e) {
            $this->emit('error', $e);
            $this->reconnect();
            return;
        }
        $this->parser = new SyncSseParser(function (string $event, string $data): void {
            $this->inbox[] = [$event, $data];
        });
    }

    /** The socket closed or failed ($e: why, its code the HTTP status of a refused handshake). */
    private function socketEnded(?\Throwable $e): void
    {
        $hello = $this->socketHello;
        $this->dropConnection();
        if ($this->closed) {
            return;
        }
        if (!$hello && $this->mode === 'auto') {
            // Upgrades blocked, or the server refused (the SSE request will say why): SSE from now on.
            $this->socketFailed = true;
            $this->openStream();
            return;
        }
        if (!$hello && $e !== null && \in_array($e->getCode(), self::FATAL, true)) {
            $this->fail($e);
            return;
        }
        if ($e !== null && $hello) {
            $this->emit('error', $e);
        }
        $this->reconnect();
    }

    private function streamEnded(?\Throwable $e): void
    {
        $this->dropConnection();
        if ($this->closed) {
            return;
        }
        if ($e !== null) {
            if (\in_array($e->getCode(), self::FATAL, true)) {
                $this->fail($e);
                return;
            }
            $this->emit('error', $e);
        }
        $this->reconnect();
    }

    /** A refusal retrying cannot fix (bad token, read-only, unlicensed, no such session). */
    private function fail(\Throwable $e): void
    {
        $this->fatal = $e;
        $this->emit('error', $e);
        $this->close();
    }

    private function dropConnection(): void
    {
        if ($this->socket !== null) {
            $this->socket->close();
            $this->socket = null;
        }
        if ($this->stream !== null) {
            $this->stream->close();
            $this->stream = null;
        }
        $this->parser = null;
        $this->transport = $this->opening = null;
        foreach ($this->replies as $id => $r) {
            if ($r === null) {
                $this->replies[$id] = false;
            }
        }
    }

    private function reconnect(): void
    {
        if ($this->closed) {
            return;
        }
        $this->setStatus(self::STATUS_OFFLINE);
        $this->retryAt = microtime(true) + $this->delay;
        $this->delay = min($this->delay * 2, self::MAX_DELAY);
    }

    private function step(float $wait): void
    {
        if ($this->closed) {
            if ($wait > 0) {
                usleep((int) ($wait * 1e6));
            }
            return;
        }
        $this->timers();
        if ($this->closed) {
            return;
        }
        $now = microtime(true);
        foreach ([$this->retryAt, $this->flushing ? null : $this->nextFlush] as $t) {
            if ($t !== null) {
                $wait = min($wait, max(0.0, $t - $now));
            }
        }
        $s = $this->socket?->stream() ?? $this->stream?->stream();
        if ($s !== null && $this->inbox === []) {
            $r = [$s];
            $w = $e = null;
            $n = @stream_select($r, $w, $e, (int) $wait, (int) (fmod($wait, 1.0) * 1e6));
            if ($n !== false && $n > 0) {
                $this->readConnection();
            }
        } elseif ($s === null && $wait > 0) {
            usleep((int) ($wait * 1e6));
        }
        $this->drainInbox();
        // A connection that ended is handled after the events it delivered.
        if ($this->socket !== null && $this->socket->closed) {
            $this->socketEnded(null);
        } elseif ($this->stream !== null && $this->stream->done) {
            $this->streamEnded(null);
        }
    }

    private function timers(): void
    {
        $now = microtime(true);
        if ($this->retryAt !== null && $now >= $this->retryAt) {
            $this->open();
        }
        $connecting = $this->socket !== null || $this->stream !== null;
        if ($connecting && $this->transport === null && $now - $this->openedAt > $this->connectTimeout) {
            $e = new NexPdfException('sync: no hello from the server within ' . $this->connectTimeout . ' s');
            $this->socket !== null ? $this->socketEnded($e) : $this->streamEnded($e);
        } elseif ($connecting && $this->transport !== null && $now - $this->lastRead > self::IDLE_TIMEOUT) {
            $e = new NexPdfException('sync: the server went silent');
            $this->socket !== null ? $this->socketEnded($e) : $this->streamEnded($e);
        }
        if ($this->nextFlush !== null && !$this->flushing && $now >= $this->nextFlush) {
            $this->nextFlush = $now + $this->flushInterval;
            if ($this->status === self::STATUS_ONLINE) {
                try {
                    $this->flush();
                } catch (\Throwable $e) {
                    $this->emit('error', $e);
                }
            }
        }
    }

    private function readConnection(): void
    {
        $this->lastRead = microtime(true);
        if ($this->socket !== null) {
            try {
                $messages = $this->socket->read();
            } catch (\Throwable $e) {
                $this->socketEnded($e);
                return;
            }
            foreach ($messages as $text) {
                $m = json_decode($text, false);
                if (!\is_object($m) || !\is_string($m->event ?? null)) {
                    $this->emit('error', new NexPdfException('sync socket: bad message'));
                    continue;
                }
                if ($m->event === 'pushed') {
                    $data = json_decode(json_encode($m->data ?? new \stdClass(), self::JSON), true);
                    $id = $data['id'] ?? null;
                    if (\is_int($id) && \array_key_exists($id, $this->replies)) {
                        $this->replies[$id] = $data;
                    }
                    continue;
                }
                $this->inbox[] = [$m->event, $m->data ?? new \stdClass()];
            }
            return;
        }
        if ($this->stream !== null) {
            try {
                $body = $this->stream->read();
            } catch (\Throwable $e) {
                $this->streamEnded($e);
                return;
            }
            if ($this->stream->head && $this->stream->status !== 200) {
                $status = $this->stream->status;
                $this->streamEnded(new NexPdfException("sync stream: HTTP $status", $status));
                return;
            }
            if ($body !== '') {
                $this->parser?->push($body);
            }
        }
    }

    /** Handles the events read so far, oldest first (a callback may poll again: they stay in order). */
    private function drainInbox(): void
    {
        while ($this->inbox !== []) {
            [$event, $data] = array_shift($this->inbox);
            if ($event === 'hello' && $this->opening !== null) {
                $this->transport = $this->opening;
                if ($this->opening === 'websocket') {
                    $this->socketHello = true;
                }
                $this->delay = $this->reconnectDelay;
            }
            $this->handleEvent($event, $data);
            if ($event === 'hello' && $this->transport !== null) {
                $this->setStatus(self::STATUS_ONLINE);
            }
        }
    }

    private function setStatus(string $s): void
    {
        if ($s !== $this->status) {
            $this->status = $s;
            $this->emit('status', $s);
        }
    }

    private function emit(string $event, mixed ...$args): void
    {
        foreach ($this->handlers[$event] ?? [] as $h) {
            try {
                $h(...$args);
            } catch (\Throwable $e) {
                if ($event !== 'error') {
                    $this->emit('error', $e);
                }
            }
        }
    }
}
