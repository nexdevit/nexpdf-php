<?php
declare(strict_types=1);

namespace Nexdevit\NexPdf;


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
}
