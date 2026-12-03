<?php
declare(strict_types=1);

namespace Nexdevit\NexPdf;

/**
 * A minimal non-blocking RFC 6455 WebSocket client for {@see Sync}: `ws://` and `wss://` (TLS with
 * certificate and host name checks), text messages, fragments joined, pings answered. The opening
 * handshake is written by {@see open()} and its answer is read by {@see read()} like the frames that
 * follow, so a {@see Sync} event loop never blocks on the server. Standard library only.
 * @internal
 */
final class SyncSocket
{
    public const GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';
    private const MAX_MESSAGE = 64 * 1024 * 1024;

    /** The subprotocol the server chose (after the handshake). */
    public ?string $protocol = null;
    /** Whether the handshake is done. */
    public bool $open = false;
    /** Whether the connection is over (close frame or end of stream). */
    public bool $closed = false;

    private SyncHttp $http;
    /** @var resource|null */
    private $stream;
    private string $buf = '';
    private ?string $message = null;
    private string $key;
    private float $timeout;

    private function __construct(SyncHttp $http, string $key, float $timeout)
    {
        $this->http = $http;
        $this->stream = $http->stream();
        $this->key = $key;
        $this->timeout = $timeout;
    }

    /**
     * Connects to $url (`ws(s)://host[:port]/path?query`, or http(s)) and sends the opening handshake,
     * offering $protocols. A server that does not switch makes {@see read()} throw a NexPdfException
     * whose code is the HTTP status.
     * @param array<string, string|null> $headers
     * @param list<string> $protocols
     */
    public static function open(string $url, array $headers, array $protocols, float $timeout, array $ssl = []): self
    {
        $key = base64_encode(random_bytes(16));
        $headers = [
            'Upgrade' => 'websocket',
            'Connection' => 'Upgrade',
            'Sec-WebSocket-Key' => $key,
            'Sec-WebSocket-Version' => '13',
            'Sec-WebSocket-Protocol' => $protocols ? implode(', ', $protocols) : null,
        ] + $headers;
        return new self(SyncHttp::open('GET', $url, $headers, null, $timeout, $ssl), $key, $timeout);
    }

    /** `Sec-WebSocket-Accept` for a `Sec-WebSocket-Key`. */
    public static function acceptKey(string $key): string
    {
        return base64_encode(sha1($key . self::GUID, true));
    }

    /** One frame (FIN set); $mask: what a client must send. */
    public static function frame(int $opcode, string $payload, bool $mask = true): string
    {
        $n = \strlen($payload);
        $m = $mask ? 0x80 : 0;
        $f = \chr(0x80 | $opcode);
        if ($n < 126) {
            $f .= \chr($m | $n);
        } elseif ($n <= 0xFFFF) {
            $f .= \chr($m | 126) . pack('n', $n);
        } else {
            $f .= \chr($m | 127) . pack('J', $n);
        }
        if (!$mask) {
            return $f . $payload;
        }
        $k = random_bytes(4);
        return $f . $k . self::xor($payload, $k);
    }

    /**
     * Parses the frames at the start of $buf, removing them. Returns [opcode, fin, payload] per frame
     * (unmasked); an incomplete frame stays in $buf.
     * @return list<array{0: int, 1: bool, 2: string}>
     */
    public static function parseFrames(string &$buf): array
    {
        $out = [];
        $off = 0;
        $len = \strlen($buf);
        while ($len - $off >= 2) {
            $b0 = \ord($buf[$off]);
            $b1 = \ord($buf[$off + 1]);
            if (($b0 & 0x70) !== 0) {
                throw new NexPdfException('sync socket: reserved bits set');
            }
            $n = $b1 & 0x7F;
            $p = $off + 2;
            if ($n === 126) {
                if ($len - $p < 2) {
                    break;
                }
                $n = unpack('n', $buf, $p)[1];
                $p += 2;
            } elseif ($n === 127) {
                if ($len - $p < 8) {
                    break;
                }
                $n = unpack('J', $buf, $p)[1];
                $p += 8;
            }
            if ($n < 0 || $n > self::MAX_MESSAGE) {
                throw new NexPdfException('sync socket: message too large');
            }
            $mask = null;
            if ($b1 & 0x80) {
                if ($len - $p < 4) {
                    break;
                }
                $mask = substr($buf, $p, 4);
                $p += 4;
            }
            if ($len - $p < $n) {
                break;
            }
            $payload = (string) substr($buf, $p, $n);
            if ($mask !== null) {
                $payload = self::xor($payload, $mask);
            }
            $out[] = [$b0 & 0x0F, ($b0 & 0x80) !== 0, $payload];
            $off = $p + $n;
        }
        $buf = (string) substr($buf, $off);
        return $out;
    }

    /** @return resource|null */
    public function stream()
    {
        return $this->stream;
    }

    /**
     * Reads what has arrived: finishes the handshake, answers pings and close frames, and returns the
     * complete text messages. Sets {@see $closed} when the connection is over.
     * @return list<string>
     */
    public function read(): array
    {
        if ($this->closed || $this->stream === null) {
            $this->closed = true;
            return [];
        }
        if (!$this->open) {
            $this->http->read();
            if (!$this->http->head) {
                if ($this->http->done) {
                    $this->closed = true;
                    throw new NexPdfException('sync socket: connection closed during the handshake');
                }
                return [];
            }
            if ($this->http->status !== 101) {
                $status = $this->http->status;
                $this->shut();
                throw new NexPdfException("sync socket: HTTP $status", $status);
            }
            if (($this->http->headers['sec-websocket-accept'] ?? '') !== self::acceptKey($this->key)) {
                $this->shut();
                throw new NexPdfException('sync socket: bad Sec-WebSocket-Accept');
            }
            $this->protocol = $this->http->headers['sec-websocket-protocol'] ?? null;
            $this->buf = $this->http->takeBuffered();
            $this->http->detach();
            $this->open = true;
        } else {
            for (;;) {
                $d = @fread($this->stream, 65536);
                if ($d === false || $d === '') {
                    if (feof($this->stream)) {
                        $this->closed = true;
                    }
                    break;
                }
                $this->buf .= $d;
            }
        }
        $messages = [];
        foreach (self::parseFrames($this->buf) as [$op, $fin, $payload]) {
            switch ($op) {
                case 0x9: // ping
                    $this->send(0xA, $payload);
                    break;
                case 0xA: // pong
                    break;
                case 0x8: // close: answer it, then we are done
                    if (!$this->closed) {
                        try {
                            $this->send(0x8, (string) substr($payload, 0, 2));
                        } catch (NexPdfException) {
                            // the peer may already be gone
                        }
                    }
                    $this->shut();
                    return $messages;
                case 0x1:
                case 0x2:
                    if ($this->message !== null) {
                        throw new NexPdfException('sync socket: new message inside a fragmented one');
                    }
                    if ($fin) {
                        $messages[] = $payload;
                    } else {
                        $this->message = $payload;
                    }
                    break;
                case 0x0:
                    if ($this->message === null) {
                        throw new NexPdfException('sync socket: continuation without a message');
                    }
                    if (\strlen($this->message) + \strlen($payload) > self::MAX_MESSAGE) {
                        throw new NexPdfException('sync socket: message too large');
                    }
                    $this->message .= $payload;
                    if ($fin) {
                        $messages[] = $this->message;
                        $this->message = null;
                    }
                    break;
                default:
                    throw new NexPdfException("sync socket: unknown opcode $op");
            }
        }
        if ($this->closed) {
            $this->shut();
        }
        return $messages;
    }

    /** Sends one text message (masked, as clients must). */
    public function sendText(string $text): void
    {
        $this->send(0x1, $text);
    }

    /** Sends a close frame (best effort) and closes the connection. */
    public function close(): void
    {
        if ($this->stream !== null && $this->open && !$this->closed) {
            try {
                $this->send(0x8, pack('n', 1000));
            } catch (NexPdfException) {
                // already gone
            }
        }
        $this->shut();
    }

    private function send(int $opcode, string $payload): void
    {
        if ($this->stream === null || !$this->open) {
            throw new NexPdfException('sync socket is not open');
        }
        SyncHttp::writeAll($this->stream, self::frame($opcode, $payload), $this->timeout);
    }

    private function shut(): void
    {
        $this->closed = true;
        if (!$this->open) {
            $this->http->close(); // still owns the stream
        } elseif ($this->stream !== null && \is_resource($this->stream)) {
            fclose($this->stream);
        }
        $this->stream = null;
    }

    private static function xor(string $data, string $mask): string
    {
        $n = \strlen($data);
        return $n === 0 ? '' : $data ^ substr(str_repeat($mask, intdiv($n, 4) + 1), 0, $n);
    }
}
