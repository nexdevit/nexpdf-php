<?php
declare(strict_types=1);

namespace Nexdevit\NexPdf;

use FFI;
use FFI\CData;

/**
 * Loads libnexpdf_ffi through PHP FFI and holds the calling conventions shared by every generated method.
 * Needs the FFI extension with ffi.enable=true (or "preload" for the CLI, the default).
 * @internal
 */
final class Native
{
    private static ?FFI $ffi = null;

    /**
     * Loads the library: $path, $NEXPDF_LIB_PATH (a file), $NEXPDF_LIB_DIR (a folder), lib/ next to src/,
     * the NexPDF source tree's target/release, then the system loader.
     * Called automatically on first use; call it first to pick a file.
     */
    public static function load(?string $path = null): FFI
    {
        if (self::$ffi !== null && $path === null) {
            return self::$ffi;
        }
        $file = match (PHP_OS_FAMILY) {
            'Darwin' => 'libnexpdf_ffi.dylib',
            'Windows' => 'nexpdf_ffi.dll',
            default => 'libnexpdf_ffi.so',
        };
        $candidates = array_filter([
            $path,
            getenv('NEXPDF_LIB_PATH') ?: null,
            getenv('NEXPDF_LIB_DIR') ? getenv('NEXPDF_LIB_DIR') . '/' . $file : null,
            dirname(__DIR__) . '/lib/' . $file,
            dirname(__DIR__, 3) . '/target/release/' . $file,
        ]);
        $lib = $file;
        foreach ($candidates as $c) {
            if (is_file($c)) {
                $lib = $c;
                break;
            }
        }
        $cdef = file_get_contents(__DIR__ . '/nexpdf_ffi.h');
        return self::$ffi = FFI::cdef($cdef, $lib);
    }

    public static function ffi(): FFI
    {
        return self::$ffi ?? self::load();
    }

    public static function clear(): void
    {
        self::ffi()->nexpdf_clear_error();
    }

    public static function lastError(): ?string
    {
        $p = self::ffi()->nexpdf_last_error();
        if ($p === null) {
            return null;
        }
        $s = FFI::string($p);
        self::ffi()->nexpdf_free_string($p);
        return $s;
    }

    public static function failure(): NexPdfException
    {
        return new NexPdfException(self::lastError() ?? 'NexPDF call failed');
    }

    public static function takeString(?CData $p): string
    {
        if ($p === null) {
            throw self::failure();
        }
        $s = FFI::string($p);
        self::ffi()->nexpdf_free_string($p);
        return $s;
    }

    /** NexPdfBytes to a PHP binary string. */
    public static function takeBytes(CData $b): string
    {
        if ($b->ptr === null || $b->len === 0) {
            $e = self::lastError();
            if ($e !== null) {
                throw new NexPdfException($e);
            }
            return '';
        }
        $s = FFI::string($b->ptr, $b->len);
        self::ffi()->nexpdf_free_bytes($b);
        return $s;
    }

    public static function checked(int $v): int
    {
        $e = self::lastError();
        if ($e !== null) {
            throw new NexPdfException($e);
        }
        return $v;
    }

    /** A C copy of a binary string, for `const uint8_t *` parameters. */
    public static function buffer(string $data): ?CData
    {
        $n = \strlen($data);
        if ($n === 0) {
            return null;
        }
        $buf = self::ffi()->new("uint8_t[$n]");
        FFI::memcpy($buf, $data, $n);
        return $buf;
    }

    /** @param int[] $values */
    public static function u32s(array $values): ?CData
    {
        $n = \count($values);
        if ($n === 0) {
            return null;
        }
        $buf = self::ffi()->new("uint32_t[$n]");
        foreach (array_values($values) as $i => $v) {
            $buf[$i] = $v;
        }
        return $buf;
    }
}
