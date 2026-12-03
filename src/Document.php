<?php
declare(strict_types=1);

namespace Nexdevit\NexPdf;

use FFI\CData;

/**
 * A PDF document. Every C function that takes a document is a method ({@see GeneratedDocument}); options
 * are the same JSON strings as in every NexPDF SDK. Byte buffers are PHP binary strings. The native
 * document is freed when the object is destroyed, or at once with close().
 */
final class Document
{
    use GeneratedDocument;

    private ?CData $ptr;

    private function __construct(CData $ptr)
    {
        $this->ptr = $ptr;
    }

    /** @internal Takes ownership of a document returned by the C API. */
    public static function adopt(?CData $ptr): self
    {
        if ($ptr === null) {
            throw Native::failure();
        }
        return new self($ptr);
    }

    /** @internal */
    public function handle(): CData
    {
        if ($this->ptr === null) {
            throw new \LogicException('document is closed');
        }
        return $this->ptr;
    }

    /**
     * Opens a PDF (or a JPEG/PNG/TIFF picture) from bytes; Word, Excel and PowerPoint files, EPUB / FictionBook /
     * XPS books and CBZ comics are converted. $password opens encrypted files.
     */
    public static function openBytes(string $data, ?string $password = null): self
    {
        // Office files, books and comics are converted; they carry no PDF password.
        if (self::isEbookZip($data)) {
            return NexPdf::openEbook($data);
        }
        if (str_starts_with($data, "PK\x03\x04")) {
            return NexPdf::openOffice($data);
        }
        if ($password !== null) {
            return NexPdf::openBytesWithPassword($data, $password);
        }
        Native::clear();
        return self::adopt(Native::ffi()->nexpdf_open_bytes(Native::buffer($data), \strlen($data)));
    }

    /** Reads and opens a file; see openBytes(). */
    public static function open(string $path, ?string $password = null): self
    {
        $data = @file_get_contents($path);
        if ($data === false) {
            throw new NexPdfException("cannot read $path");
        }
        return self::openBytes($data, $password);
    }

    /** HTML to a new PDF (module: conversion). */
    public static function fromHtml(string $html): self
    {
        return NexPdf::fromHtml($html);
    }

    /** Writes the document; $linearized writes a "Fast Web View" file. */
    public function save(string $path, bool $linearized = false): void
    {
        if (file_put_contents($path, $linearized ? $this->saveLinearized() : $this->saveBytes()) === false) {
            throw new NexPdfException("cannot write $path");
        }
    }

    /** An independent copy (for undo snapshots). */
    public function copy(): self
    {
        return self::openBytes($this->saveBytes());
    }

    public function isClosed(): bool
    {
        return $this->ptr === null;
    }

    /** Frees the native document now. */
    public function close(): void
    {
        if ($this->ptr !== null) {
            Native::ffi()->nexpdf_free($this->ptr);
            $this->ptr = null;
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    public function __clone()
    {
        throw new \LogicException('use copy() to duplicate a document');
    }

    /**
     * Whether a ZIP is an EPUB, zipped FictionBook, XPS/OpenXPS or a CBZ holding only pictures (for
     * openEbook) rather than an Office file. Reads entry names only.
     * @internal
     */
    public static function isEbookZip(string $data): bool
    {
        if (\strlen($data) < 30 || !str_starts_with($data, "PK\x03\x04")) {
            return false;
        }
        ['n' => $n, 'x' => $x] = unpack('vn/vx', $data, 26);
        if (substr($data, 30, $n) === 'mimetype' && substr($data, 30 + $n + $x, 20) === 'application/epub+zip') {
            return true;
        }
        $pictures = $others = 0;
        foreach (self::zipNames($data) as $name) {
            $k = strtolower($name);
            if ($k === 'meta-inf/container.xml' || str_ends_with($k, '.fb2') || str_ends_with($k, '.fdseq')
                || str_ends_with($k, '.fpage') || str_contains($k, '.fpage/')) {
                return true;
            }
            if (str_ends_with($k, '/') || str_starts_with($k, '__macosx/') || $k === 'comicinfo.xml'
                || str_ends_with($k, '.ds_store') || str_ends_with($k, 'thumbs.db')) {
                continue;
            }
            preg_match('/\.(jpe?g|png|tiff?)$/', $k) ? $pictures++ : $others++;
        }
        return $pictures > 0 && $others === 0;
    }

    /** @return list<string> entry names from the central directory; empty when it cannot be found. */
    private static function zipNames(string $data): array
    {
        $len = \strlen($data);
        $from = max(0, $len - 22 - 0xFFFF);
        $eocd = strrpos(substr($data, $from), "PK\x05\x06");
        if ($eocd === false || $from + $eocd + 22 > $len) {
            return [];
        }
        ['count' => $count, 'offset' => $p] = unpack('vcount/x4/Voffset', $data, $from + $eocd + 10);
        $names = [];
        for (; $count > 0 && $p + 46 <= $len && substr($data, $p, 4) === "PK\x01\x02"; $count--) {
            ['n' => $n, 'x' => $x, 'c' => $c] = unpack('vn/vx/vc', $data, $p + 28);
            if ($p + 46 + $n > $len) {
                break;
            }
            $names[] = substr($data, $p + 46, $n);
            $p += 46 + $n + $x + $c;
        }
        return $names;
    }
}
