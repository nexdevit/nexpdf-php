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
     * Opens a PDF (or a JPEG/PNG/TIFF picture) from bytes; Word, Excel and PowerPoint files are converted.
     * $password opens encrypted files.
     */
    public static function openBytes(string $data, ?string $password = null): self
    {
        if ($password !== null) {
            return NexPdf::openBytesWithPassword($data, $password);
        }
        if (str_starts_with($data, "PK\x03\x04")) {
            return NexPdf::openOffice($data);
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
}
