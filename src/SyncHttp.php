<?php
declare(strict_types=1);

namespace Nexdevit\NexPdf;

/**
 * One HTTP/1.1 exchange over a plain socket (`tcp://`, or `tls://` with certificate and host name
 * checks) for {@see Sync}: the request is written at once, the response is read without blocking and
 * parsed as it comes (status line, headers, then a Content-Length, chunked or close-delimited body).
 * Standard library only (streams), no curl.
 * @internal
 */
final class SyncHttp
{
    private const MAX_HEAD = 65536;

    public int $status = 0;
    /** @var array<string, string> lower-case names */
    public array $headers = [];
    /** Whether the status line and headers have been read. */
    public bool $head = false;
    /** Whether the body is complete (or the connection ended). */
    public bool $done = false;

    /** @var resource|null */
    private $stream;
    private string $buf = '';
    private bool $chunked = false;
    /** Body bytes still expected (-1: until the connection closes). */
    private int $remaining = -1;
    /** Size of the chunk being read (-1: a size line comes next). */
    private int $chunk = -1;

    /** @param resource $stream */
    private function __construct($stream)
    {
        $this->stream = $stream;
    }

    /**
     * @return array{tls: bool, host: string, port: int, target: string, authority: string}
     */
    public static function parseUrl(string $url): array
    {
        $u = parse_url($url);
        if ($u === false || !isset($u['scheme'], $u['host'])) {
            throw new NexPdfException("sync: bad URL $url");
        }
        $scheme = strtolower($u['scheme']);
        if (!\in_array($scheme, ['http', 'https', 'ws', 'wss'], true)) {
            throw new NexPdfException("sync: unsupported URL scheme $scheme");
        }
        $tls = $scheme === 'https' || $scheme === 'wss';
        $default = $tls ? 443 : 80;
        $port = $u['port'] ?? $default;
        $host = $u['host'];
        $target = ($u['path'] ?? '') === '' ? '/' : $u['path'];
        if (isset($u['query'])) {
            $target .= '?' . $u['query'];
        }
        return [
            'tls' => $tls,
            'host' => $host,
            'port' => $port,
            'target' => $target,
            'authority' => $port === $default ? $host : "$host:$port",
        ];
    }

    /**
     * Connects (blocking, at most $timeout seconds, TLS handshake included) and returns the stream in
     * non-blocking mode. $ssl adds to / overrides the `ssl` context options (cafile, ...).
     * @param array{tls: bool, host: string, port: int} $u
     * @return resource
     */
    public static function connect(array $u, float $timeout, array $ssl = [])
    {
        $peer = trim($u['host'], '[]');
        $ctx = stream_context_create(['ssl' => $ssl + [
            'peer_name' => $peer,
            'verify_peer' => true,
            'verify_peer_name' => true,
            'SNI_enabled' => true,
        ]]);
        $addr = ($u['tls'] ? 'tls://' : 'tcp://') . $u['host'] . ':' . $u['port'];
        $errno = 0;
        $errstr = '';
        $s = @stream_socket_client($addr, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        if ($s === false) {
            $last = error_get_last()['message'] ?? '';
            throw new NexPdfException(trim("sync: cannot connect to {$u['host']}:{$u['port']}: $errstr " . ($errstr === '' ? $last : '')));
        }
        stream_set_blocking($s, false);
        if (\function_exists('socket_import_stream') && !$u['tls']) {
            $sock = @socket_import_stream($s);
            if ($sock !== false && $sock !== null) {
                @socket_set_option($sock, SOL_TCP, TCP_NODELAY, 1);
            }
        }
        return $s;
    }

    /** Writes all of $data to a non-blocking stream, waiting at most $timeout seconds. */
    public static function writeAll($stream, string $data, float $timeout): void
    {
        $deadline = microtime(true) + $timeout;
        while ($data !== '') {
            $n = @fwrite($stream, $data);
            if ($n === false) {
                throw new NexPdfException('sync: connection lost while sending');
            }
            if ($n > 0) {
                $data = (string) substr($data, $n);
                continue;
            }
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                throw new NexPdfException('sync: timed out while sending');
            }
            $r = null;
            $w = [$stream];
            $e = null;
            if (@stream_select($r, $w, $e, (int) $left, (int) (fmod($left, 1.0) * 1e6)) === false) {
                throw new NexPdfException('sync: select failed');
            }
        }
    }

    /**
     * Opens a request: connects, writes the request line, $headers and $body, and returns the exchange,
     * whose response is then read with {@see read()}.
     * @param array<string, string|null> $headers
     */
    public static function open(string $method, string $url, array $headers, ?string $body, float $timeout, array $ssl = []): self
    {
        $u = self::parseUrl($url);
        $s = self::connect($u, $timeout, $ssl);
        $req = "$method {$u['target']} HTTP/1.1\r\nHost: {$u['authority']}\r\n";
        foreach ($headers as $k => $v) {
            if ($v !== null) {
                if (preg_match('/[\r\n]/', $k . $v)) {
                    fclose($s);
                    throw new NexPdfException("sync: bad header $k");
                }
                $req .= "$k: $v\r\n";
            }
        }
        if ($body !== null) {
            $req .= 'Content-Length: ' . \strlen($body) . "\r\n";
        }
        $req .= "\r\n" . ($body ?? '');
        try {
            self::writeAll($s, $req, $timeout);
        } catch (NexPdfException $e) {
            fclose($s);
            throw $e;
        }
        return new self($s);
    }

    /**
     * A complete request (blocking, at most $timeout seconds).
     * @param array<string, string|null> $headers
     * @return array{0: int, 1: array<string, string>, 2: string} status, headers, body
     */
    public static function request(string $method, string $url, array $headers, ?string $body, float $timeout, array $ssl = []): array
    {
        $headers += ['Connection' => 'close'];
        $h = self::open($method, $url, $headers, $body, $timeout, $ssl);
        $deadline = microtime(true) + $timeout;
        $out = '';
        try {
            while (!$h->done) {
                $out .= $h->read();
                if ($h->done) {
                    break;
                }
                $left = $deadline - microtime(true);
                if ($left <= 0) {
                    throw new NexPdfException("sync: $method $url timed out");
                }
                $r = [$h->stream];
                $w = $e = null;
                @stream_select($r, $w, $e, (int) $left, (int) (fmod($left, 1.0) * 1e6));
            }
        } finally {
            $h->close();
        }
        if (!$h->head) {
            throw new NexPdfException("sync: $method $url: no response");
        }
        return [$h->status, $h->headers, $out];
    }

    /** @return resource|null */
    public function stream()
    {
        return $this->stream;
    }

    /**
     * Reads what has arrived and returns the new body bytes ('' when none). Sets {@see $head} once the
     * headers are in and {@see $done} at the end of the body or of the connection.
     */
    public function read(): string
    {
        if ($this->stream === null) {
            $this->done = true;
            return '';
        }
        $eof = false;
        for (;;) {
            $d = @fread($this->stream, 65536);
            if ($d === false || $d === '') {
                $eof = feof($this->stream);
                break;
            }
            $this->buf .= $d;
        }
        $out = $this->parse();
        if ($eof && !$this->done) {
            if ($this->head && !$this->chunked && $this->remaining < 0) {
                $out .= $this->buf;
                $this->buf = '';
            }
            $this->done = true;
        }
        return $out;
    }

    /** Bytes received after the response head that the body parser has not taken (for an upgrade). */
    public function takeBuffered(): string
    {
        $b = $this->buf;
        $this->buf = '';
        return $b;
    }

    /** Hands over the stream (after a 101 Switching Protocols); this exchange is done. */
    public function detach()
    {
        $s = $this->stream;
        $this->stream = null;
        $this->done = true;
        return $s;
    }

    public function close(): void
    {
        if ($this->stream !== null) {
            @fclose($this->stream);
            $this->stream = null;
        }
        $this->done = true;
    }

    private function parse(): string
    {
        if (!$this->head) {
            $end = strpos($this->buf, "\r\n\r\n");
            if ($end === false) {
                if (\strlen($this->buf) > self::MAX_HEAD) {
                    throw new NexPdfException('sync: response head too large');
                }
                return '';
            }
            $lines = explode("\r\n", substr($this->buf, 0, $end));
            $this->buf = (string) substr($this->buf, $end + 4);
            if (!preg_match('#^HTTP/1\.[01] (\d{3})#', $lines[0], $m)) {
                throw new NexPdfException('sync: not an HTTP response');
            }
            $this->status = (int) $m[1];
            foreach (\array_slice($lines, 1) as $line) {
                $c = strpos($line, ':');
                if ($c !== false) {
                    $this->headers[strtolower(trim(substr($line, 0, $c)))] = trim(substr($line, $c + 1));
                }
            }
            $this->head = true;
            if ($this->status === 101) {
                return ''; // the rest belongs to the upgraded protocol
            }
            $this->chunked = stripos($this->headers['transfer-encoding'] ?? '', 'chunked') !== false;
            if (!$this->chunked && isset($this->headers['content-length'])) {
                $this->remaining = max(0, (int) $this->headers['content-length']);
            }
            if ($this->status === 204 || $this->status === 304) {
                $this->remaining = 0;
            }
        }
        if ($this->status === 101 || $this->done) {
            return '';
        }
        if (!$this->chunked) {
            if ($this->remaining < 0) {
                $out = $this->buf;
                $this->buf = '';
                return $out;
            }
            $out = (string) substr($this->buf, 0, $this->remaining);
            $this->buf = (string) substr($this->buf, \strlen($out));
            $this->remaining -= \strlen($out);
            if ($this->remaining === 0) {
                $this->done = true;
            }
            return $out;
        }
        $out = '';
        for (;;) {
            if ($this->chunk < 0) {
                $nl = strpos($this->buf, "\r\n");
                if ($nl === false) {
                    break;
                }
                $size = hexdec(trim(explode(';', substr($this->buf, 0, $nl))[0]));
                $this->buf = (string) substr($this->buf, $nl + 2);
                if ($size === 0) {
                    $this->done = true; // trailers are ignored
                    break;
                }
                $this->chunk = (int) $size;
            }
            if (\strlen($this->buf) < $this->chunk + 2) {
                break;
            }
            $out .= substr($this->buf, 0, $this->chunk);
            $this->buf = (string) substr($this->buf, $this->chunk + 2);
            $this->chunk = -1;
        }
        return $out;
    }
}
