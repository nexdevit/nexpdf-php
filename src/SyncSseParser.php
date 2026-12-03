<?php
declare(strict_types=1);

namespace Nexdevit\NexPdf;

/** Incremental `text/event-stream` parser: feed it chunks, it calls $onEvent(event, data) per event. */
final class SyncSseParser
{
    private string $buf = '';
    private string $event = '';
    /** @var list<string> */
    private array $data = [];
    /** @var callable(string, string): void */
    private $onEvent;

    /** @param callable(string, string): void $onEvent */
    public function __construct(callable $onEvent)
    {
        $this->onEvent = $onEvent;
    }

    public function push(string $chunk): void
    {
        $this->buf .= $chunk;
        $off = 0;
        $len = \strlen($this->buf);
        while ($off < $len) {
            $nl = $off + strcspn($this->buf, "\r\n", $off);
            if ($nl >= $len) {
                break;
            }
            $eol = 1;
            if ($this->buf[$nl] === "\r") {
                // A lone '\r' at the end may be the first half of "\r\n": wait for more.
                if ($nl === $len - 1) {
                    break;
                }
                if ($this->buf[$nl + 1] === "\n") {
                    $eol = 2;
                }
            }
            $line = substr($this->buf, $off, $nl - $off);
            $off = $nl + $eol;
            $this->line($line);
        }
        $this->buf = (string) substr($this->buf, $off);
    }

    private function line(string $line): void
    {
        if ($line === '') {
            if ($this->data) {
                ($this->onEvent)($this->event === '' ? 'message' : $this->event, implode("\n", $this->data));
            }
            $this->event = '';
            $this->data = [];
            return;
        }
        if ($line[0] === ':') {
            return;
        }
        $colon = strpos($line, ':');
        $field = $colon === false ? $line : substr($line, 0, $colon);
        $value = $colon === false ? '' : substr($line, $colon + 1);
        if (str_starts_with($value, ' ')) {
            $value = substr($value, 1);
        }
        if ($field === 'event') {
            $this->event = $value;
        } elseif ($field === 'data') {
            $this->data[] = $value;
        }
    }
}
