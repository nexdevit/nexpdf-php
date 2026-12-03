<?php
// A scripted sync server for tests/sync.php, run as a child process (PHP has one thread, and the client
// blocks on its POSTs). Prints {"port":n} first, then one JSON line per request it saw; takes one JSON
// command per line on stdin:
//   {"cmd":"send","stream":i,"event":"changes","data":{...}}   event on stream i (the accepted SSE and
//                                                                WebSocket connections, in order)
//   {"cmd":"raw","stream":i,"text":"..."}                        raw SSE text
//   {"cmd":"end","stream":i}                                     close it (a close frame on a socket)
//   {"cmd":"set","streamStatus":401,"wsStatus":400,"failPush":true}
// Stops when stdin closes.
declare(strict_types=1);

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "listen: $errstr\n");
    exit(1);
}
stream_set_blocking($server, false);
$port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
$out = function (array $rec): void {
    fwrite(STDOUT, json_encode($rec, JSON_UNESCAPED_SLASHES) . "\n");
    fflush(STDOUT);
};
$out(['port' => $port]);

$cfg = ['streamStatus' => 200, 'wsStatus' => 101, 'failPush' => false];
$conns = [];   // id => ['s' => stream, 'buf' => string, 'kind' => null|'sse'|'ws']
$streams = []; // index => conn id (SSE and WebSocket connections, in order)
$pushes = 0;
$nextId = 0;
$stdinBuf = '';
stream_set_blocking(STDIN, false);

function frame(int $op, string $payload): string
{
    $n = strlen($payload);
    $h = chr(0x80 | $op);
    if ($n < 126) {
        $h .= chr($n);
    } elseif ($n <= 0xFFFF) {
        $h .= chr(126) . pack('n', $n);
    } else {
        $h .= chr(127) . pack('J', $n);
    }
    return $h . $payload;
}

function writeAll($s, string $data): void
{
    stream_set_blocking($s, true);
    @fwrite($s, $data);
    stream_set_blocking($s, false);
}

function reply($s, int $status, string $body, array $headers = []): void
{
    $h = "HTTP/1.1 $status X\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n";
    foreach ($headers as $k => $v) {
        $h .= "$k: $v\r\n";
    }
    writeAll($s, "$h\r\n$body");
}

$close = function (int $id) use (&$conns): void {
    if (isset($conns[$id])) {
        @fclose($conns[$id]['s']);
        unset($conns[$id]);
    }
};

// SSE events go out as two chunks of the chunked body (the client must join them).
$sse = function ($s, string $text): void {
    $half = intdiv(strlen($text), 2);
    foreach ([substr($text, 0, $half), substr($text, $half)] as $part) {
        if ($part !== '') {
            writeAll($s, dechex(strlen($part)) . "\r\n$part\r\n");
        }
    }
};

$handleRequest = function (int $id, string $head, string $body) use (&$conns, &$streams, &$cfg, &$pushes, $out, $close, $sse): void {
    $s = $conns[$id]['s'];
    $lines = explode("\r\n", $head);
    [$method, $target] = explode(' ', $lines[0]);
    $headers = [];
    foreach (array_slice($lines, 1) as $l) {
        $c = strpos($l, ':');
        if ($c !== false) {
            $headers[strtolower(trim(substr($l, 0, $c)))] = trim(substr($l, $c + 1));
        }
    }
    $path = parse_url($target, PHP_URL_PATH);
    parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
    if (str_ends_with($path, '/api/sync/stream')) {
        $out(['rec' => 'stream', 'kind' => 'sse', 'query' => $query, 'headers' => $headers, 'index' => count($streams)]);
        if ($cfg['streamStatus'] !== 200) {
            reply($s, $cfg['streamStatus'], 'no');
            $close($id);
            return;
        }
        writeAll($s, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nTransfer-Encoding: chunked\r\n\r\n");
        $sse($s, ": hi\r\n\r\n");
        $conns[$id]['kind'] = 'sse';
        $streams[] = $id;
        return;
    }
    if (str_ends_with($path, '/api/sync/ws')) {
        $out(['rec' => 'stream', 'kind' => 'ws', 'query' => $query, 'headers' => $headers, 'index' => count($streams)]);
        if ($cfg['wsStatus'] !== 101) {
            reply($s, $cfg['wsStatus'], 'no upgrade');
            $close($id);
            return;
        }
        $accept = base64_encode(sha1(($headers['sec-websocket-key'] ?? '') . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        // The handshake and a ping in one write: the client must keep the bytes after the head.
        writeAll($s, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . "Sec-WebSocket-Accept: $accept\r\nSec-WebSocket-Protocol: nexpdf-sync\r\n\r\n" . frame(0x9, 'hb'));
        $conns[$id]['kind'] = 'ws';
        $streams[] = $id;
        return;
    }
    if (str_ends_with($path, '/api/sync/push')) {
        $set = json_decode($body, true);
        $pushes++;
        $out(['rec' => 'push', 'via' => 'http', 'set' => $set, 'headers' => $headers]);
        $ids = array_map(fn ($c) => $c['id'], $set['changes'] ?? []);
        $r = ['ok' => !$cfg['failPush'], 'seq' => 10 + $pushes, 'applied' => $ids, 'ignored' => [], 'conflicts' => [], 'errors' => []];
        if ($cfg['failPush']) {
            $r['error'] = 'boom';
        }
        reply($s, $cfg['failPush'] ? 500 : 200, json_encode($r), ['Content-Type' => 'application/json']);
        $close($id);
        return;
    }
    if (str_ends_with($path, '/api/sync/presence')) {
        $out(['rec' => 'presence', 'via' => 'http', 'body' => json_decode($body, true), 'headers' => $headers]);
        reply($s, 200, '{"ok":true}');
        $close($id);
        return;
    }
    if (str_ends_with($path, '/api/sync/document')) {
        reply($s, 200, '%PDF-1.7 fake', ['X-Sync-Seq' => '42', 'Content-Type' => 'application/pdf']);
        $close($id);
        return;
    }
    reply($s, 404, 'not found');
    $close($id);
};

$handleWs = function (int $id) use (&$conns, &$cfg, &$pushes, $out, $close): void {
    $buf = &$conns[$id]['buf'];
    while (strlen($buf) >= 2) {
        $b0 = ord($buf[0]);
        $b1 = ord($buf[1]);
        $n = $b1 & 0x7F;
        $p = 2;
        if ($n === 126) {
            if (strlen($buf) < 4) {
                return;
            }
            $n = unpack('n', $buf, 2)[1];
            $p = 4;
        } elseif ($n === 127) {
            if (strlen($buf) < 10) {
                return;
            }
            $n = unpack('J', $buf, 2)[1];
            $p = 10;
        }
        if (!($b1 & 0x80)) {
            $out(['rec' => 'error', 'error' => 'unmasked client frame']);
        }
        if (strlen($buf) < $p + 4 + $n) {
            return;
        }
        $mask = substr($buf, $p, 4);
        $payload = substr($buf, $p + 4, $n);
        $buf = substr($buf, $p + 4 + $n);
        $payload = $n ? $payload ^ substr(str_repeat($mask, intdiv($n, 4) + 1), 0, $n) : '';
        $op = $b0 & 0x0F;
        if ($op === 0xA) {
            $out(['rec' => 'pong', 'payload' => $payload]);
        } elseif ($op === 0x8) {
            $out(['rec' => 'wsclose']);
            $close($id);
            return;
        } elseif ($op === 0x1) {
            $m = json_decode($payload, true);
            if (($m['type'] ?? '') === 'push') {
                $pushes++;
                $out(['rec' => 'push', 'via' => 'ws', 'id' => $m['id'], 'set' => $m['changes']]);
                $ids = array_map(fn ($c) => $c['id'], $m['changes']['changes'] ?? []);
                $data = ['id' => $m['id'], 'status' => $cfg['failPush'] ? 500 : 200, 'ok' => !$cfg['failPush'], 'seq' => 10 + $pushes,
                    'applied' => $ids, 'ignored' => [], 'conflicts' => [], 'errors' => []];
                writeAll($conns[$id]['s'], frame(0x1, json_encode(['event' => 'pushed', 'data' => $data])));
            } elseif (($m['type'] ?? '') === 'presence') {
                $out(['rec' => 'presence', 'via' => 'ws', 'body' => $m]);
            }
        }
    }
};

for (;;) {
    $r = [$server, STDIN];
    foreach ($conns as $c) {
        $r[] = $c['s'];
    }
    $w = $e = null;
    if (@stream_select($r, $w, $e, 1) === false) {
        break;
    }
    foreach ($r as $s) {
        if ($s === $server) {
            $c = @stream_socket_accept($server, 0);
            if ($c !== false) {
                stream_set_blocking($c, false);
                $conns[$nextId++] = ['s' => $c, 'buf' => '', 'kind' => null];
            }
            continue;
        }
        if ($s === STDIN) {
            $d = fread(STDIN, 65536);
            if ($d === '' && feof(STDIN)) {
                exit(0);
            }
            $stdinBuf .= $d;
            while (($nl = strpos($stdinBuf, "\n")) !== false) {
                $cmd = json_decode(substr($stdinBuf, 0, $nl), true);
                $raw = json_decode(substr($stdinBuf, 0, $nl)); // keeps {} apart from []
                $stdinBuf = substr($stdinBuf, $nl + 1);
                $id = $streams[$cmd['stream'] ?? -1] ?? null;
                $conn = $id !== null ? ($conns[$id] ?? null) : null;
                switch ($cmd['cmd']) {
                    case 'set':
                        unset($cmd['cmd']);
                        $cfg = $cmd + $cfg;
                        break;
                    case 'send':
                        if ($conn === null) {
                            break;
                        }
                        $data = json_encode($raw->data, JSON_UNESCAPED_SLASHES);
                        if ($conn['kind'] === 'ws') {
                            writeAll($conn['s'], frame(0x1, json_encode(['event' => $cmd['event'], 'data' => $raw->data], JSON_UNESCAPED_SLASHES)));
                        } else {
                            $sse($conn['s'], "event: {$cmd['event']}\r\ndata: $data\r\n\r\n");
                        }
                        break;
                    case 'raw':
                        if ($conn !== null) {
                            $sse($conn['s'], $cmd['text']);
                        }
                        break;
                    case 'end':
                        if ($conn !== null) {
                            writeAll($conn['s'], $conn['kind'] === 'ws' ? frame(0x8, pack('n', 1000)) : "0\r\n\r\n");
                            $close($id);
                        }
                        break;
                }
                $out(['rec' => 'ack']);
            }
            continue;
        }
        foreach ($conns as $id => $c) {
            if ($c['s'] !== $s) {
                continue;
            }
            $d = @fread($s, 65536);
            if (($d === '' || $d === false) && feof($s)) {
                $close($id);
                break;
            }
            $conns[$id]['buf'] .= $d;
            if ($c['kind'] === 'ws') {
                $handleWs($id);
            } elseif ($c['kind'] === null) {
                $buf = $conns[$id]['buf'];
                $end = strpos($buf, "\r\n\r\n");
                if ($end === false) {
                    break;
                }
                $head = substr($buf, 0, $end);
                $len = preg_match('/\r\ncontent-length:\s*(\d+)/i', $head, $m) ? (int) $m[1] : 0;
                if (strlen($buf) < $end + 4 + $len) {
                    break;
                }
                $conns[$id]['buf'] = substr($buf, $end + 4 + $len);
                $handleRequest($id, $head, substr($buf, $end + 4, $len));
            }
            break;
        }
    }
}
