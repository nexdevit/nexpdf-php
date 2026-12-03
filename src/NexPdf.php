<?php
declare(strict_types=1);

namespace Nexdevit\NexPdf;

use FFI;

/**
 * Library-wide functions: licensing, version, and every C function that does not take a document
 * (signature verification, LTV, external signing, fonts, converters; see {@see GeneratedFunctions}).
 */
final class NexPdf
{
    use GeneratedFunctions;

    /** Platforms a license can be bound to. */
    public const PLATFORMS = ['android', 'ios', 'web', 'windows', 'macos', 'linux', 'server'];

    private const LICENSE_ERRORS = [
        -1 => 'malformed license', -2 => 'bad signature', -3 => 'unsupported license version', -4 => 'license expired',
        -5 => 'license not yet valid', -6 => 'license is for another platform', -7 => 'license is for another app id',
    ];

    public static function version(): string
    {
        return (string) Native::ffi()->nexpdf_version(); // PHP FFI converts `const char *` results
    }

    /**
     * Activates a license key or license.xml once per process: 2 (licensed) or 1 (trial); throws
     * NexPdfException with the negative code otherwise. Without a license the SDK is view-only and rendered
     * pages carry a watermark.
     */
    public static function activateLicense(string $keyOrXml, string $platform = 'server', string $appId = ''): int
    {
        Native::clear();
        $code = Native::ffi()->nexpdf_license_activate($keyOrXml, $platform, $appId);
        if ($code < 0) {
            throw new NexPdfException(Native::lastError() ?? (self::LICENSE_ERRORS[$code] ?? "license error $code"), $code);
        }
        return $code;
    }

    /** The license status as an array: state, modules, licensee, expires, watermark... */
    public static function licenseStatus(): array
    {
        return json_decode(self::licenseStatusJson(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Whether the active license unlocks $module (annotations, forms, editor, security, redaction, signatures,
     * conversion, ocr, standards).
     */
    public static function isLicensed(string $module): bool
    {
        return \in_array($module, self::licenseStatus()['modules'] ?? [], true);
    }

    /** The last error, or null. */
    public static function lastError(): ?string
    {
        return Native::lastError();
    }

    /** The registered PHP callback and its C trampoline, kept alive while registered. */
    private static ?\Closure $tsaCallback = null;
    private static ?\Closure $tsaTrampoline = null;
    /** The last answer, kept until the next callback (NexPDF copies it as soon as the callback returns). */
    private static ?FFI\CData $tsaAnswer = null;
    /** Why the last callback failed (its exception), or null. */
    private static ?\Throwable $tsaError = null;

    /**
     * A time-stamp authority given by the application (`nexpdf_set_tsa_callback`), registered
     * process-wide: used by every call that needs a time-stamp and has no "tsa_url" option —
     * Document::addDocumentTimestamp(), NexPdf::addDocumentTimestampBytes(), and signPkcs12() /
     * completeExternalSignature() with "level" B-T, B-LT or B-LTA. A "tsa_url" always wins.
     *
     * $callback receives the DER RFC 3161 TimeStampReq (binary string) and returns the DER
     * TimeStampResp or TimeStampToken, for example the body a TSA answers to a POST with
     * Content-Type application/timestamp-query. Throwing, or returning '', fails the NexPDF call
     * with "TSA callback failed" ({@see tsaCallbackError()} holds the exception). It runs on the
     * calling thread, inside the NexPDF call, and must not call setTsaCallback(). null unregisters.
     *
     * @param null|callable(string): string $callback
     */
    public static function setTsaCallback(?callable $callback): void
    {
        $ffi = Native::ffi();
        if ($callback === null) {
            $ffi->nexpdf_set_tsa_callback(null, null);
            if (self::$tsaAnswer !== null) {
                FFI::free(self::$tsaAnswer);
            }
            self::$tsaCallback = self::$tsaAnswer = null;
            return;
        }
        self::$tsaCallback = \Closure::fromCallable($callback);
        // One trampoline for the process: PHP FFI keeps a C thunk per closure until the request ends.
        self::$tsaTrampoline ??= static function ($request, $len, $userData, $outToken, $outLen): int {
            $cb = self::$tsaCallback;
            if ($cb === null) {
                return 3;
            }
            try {
                $answer = $cb($len > 0 ? FFI::string($request, $len) : '');
            } catch (\Throwable $e) {
                self::$tsaError = $e;
                return 1;
            }
            if (!\is_string($answer) || $answer === '') {
                self::$tsaError = new NexPdfException('the TSA callback returned no time-stamp response');
                return 2;
            }
            self::$tsaError = null;
            $n = \strlen($answer);
            $buf = Native::ffi()->new("uint8_t[$n]", false);
            FFI::memcpy($buf, $answer, $n);
            if (self::$tsaAnswer !== null) {
                FFI::free(self::$tsaAnswer);
            }
            self::$tsaAnswer = $buf;
            $outToken[0] = Native::ffi()->cast('const uint8_t *', FFI::addr($buf[0]));
            $outLen[0] = $n;
            return 0;
        };
        self::$tsaError = null;
        $ffi->nexpdf_set_tsa_callback(self::$tsaTrampoline, null);
    }

    /** The exception (or reason) of the last failed TSA callback, or null. */
    public static function tsaCallbackError(): ?\Throwable
    {
        return self::$tsaError;
    }
}
