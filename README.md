# NexPDF for PHP (`nexdevit/nexpdf`)

> This repository holds the open-source (MIT) bindings of **NexPDF**, a commercial PDF SDK.
> The NexPDF engine it calls is proprietary and distributed separately as binaries; viewing works
> without a key, and every other feature needs a NexPDF license key. The engine for each release is
> attached to this repository's [Releases](../../releases). Synced from the NexPDF source tree at
> commit `1fafee2`.


The NexPDF engine for PHP 8.1+ through the FFI extension. All 121 functions of the C ABI
(`crates/nexpdf-ffi/include/nexpdf.h`) are available, generated from the header by
`scripts/gen_sdks.py`: those that take a document are methods of `Nexdevit\NexPdf\Document`, the rest are
static methods of `Nexdevit\NexPdf\NexPdf`. Options and results are the same JSON strings as in every NexPDF
SDK; byte buffers are PHP binary strings.

## Requirements

- `ext-ffi` with `ffi.enable=true` in php.ini for web servers (the default, `preload`, only allows
  FFI in the CLI and preloaded scripts).
- The native library: `cargo build --release -p nexpdf-ffi`. It is loaded from
  `Nexdevit\NexPdf\Native::load($path)`, `$NEXPDF_LIB_PATH`, the repository's `target/release`, then the
  system loader.

## Install

```json
{
    "repositories": [{ "type": "path", "url": "path/to/nexpdf/sdks/php" }],
    "require": { "nexdevit/nexpdf": "*" }
}
```

## Quick start

```php
use Nexdevit\NexPdf\Document;
use Nexdevit\NexPdf\NexPdf;

NexPdf::activateLicense(file_get_contents('license.xml'), 'server', 'com.acme.app');

$doc = Document::open('contract.pdf');                  // or Document::openBytes($bytes, $password)
echo $doc->pageCount(), " pages\n";
file_put_contents('page1.png', $doc->renderPagePng(0, 144));
echo $doc->extractPageText(0);
$doc->fillFormField('quantity', '4');   // runs keystroke, validate and calculate scripts
$doc->setMetadata('Q3 report');         // trailing optional strings default to null (NULL)
$doc->save('out.pdf', linearized: true);

$pdf = Document::fromHtml('<h1>Invoice</h1>');
$report = json_decode(NexPdf::verifySignaturesJson(file_get_contents('signed.pdf')), true);
```

## Conventions

- Failures throw `Nexdevit\NexPdf\NexPdfException` with the engine's message; `activateLicense` sets the
  exception code (-1 … -7) for a rejected key.
- A document is freed when the object is destroyed, or at once with `close()`; a closed document
  throws `LogicException`. `copy()` gives an independent copy.
- Without a license the SDK is view-only and renders carry a watermark; `NexPdf::licenseStatus()`
  and `NexPdf::isLicensed('forms')` tell what is unlocked.

## Tests

```bash
cd sdks/php && php tests/run.php
```

The licensed half runs when `NEXPDF_LICENSE` holds a key or license.xml path (platform
`$NEXPDF_PLATFORM`, default `server`; app id `$NEXPDF_APP_ID`, default `sdk-tests`).
