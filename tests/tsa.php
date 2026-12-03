<?php
// NexPdf::setTsaCallback with the real engine against the test TSA (mock_pki_server): a B-T signature and a
// document time-stamp through the callback, a failing callback, an empty answer, and B-T without a callback.
// Run by scripts/tsa-callback-e2e.sh php, which sets NEXPDF_LICENSE (trial key, platform "server", app id
// "nexpdf-webviewer"), NEXPDF_MOCK_PKI and NEXPDF_LIB_PATH; skipped without them.
declare(strict_types=1);

use Nexdevit\NexPdf\Document;
use Nexdevit\NexPdf\NexPdf;
use Nexdevit\NexPdf\NexPdfException;

spl_autoload_register(function (string $class): void {
    $file = __DIR__ . '/../src/' . substr($class, strlen('Nexdevit\\NexPdf\\')) . '.php';
    if (str_starts_with($class, 'Nexdevit\\NexPdf\\') && is_file($file)) {
        require $file;
    }
});

function check(bool $ok, string $what): void
{
    if (!$ok) {
        fwrite(STDERR, "check failed: $what\n");
        exit(1);
    }
}

function errorOf(callable $f): string
{
    try {
        $f();
    } catch (NexPdfException $e) {
        return $e->getMessage();
    }
    return '';
}

/** A one-page PDF with a correct xref table. */
function blankPdf(): string
{
    $objs = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] >>'];
    $pdf = "%PDF-1.7\n";
    $offsets = [];
    foreach ($objs as $i => $o) {
        $offsets[] = strlen($pdf);
        $pdf .= ($i + 1) . " 0 obj\n$o\nendobj\n";
    }
    $xref = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
    foreach ($offsets as $off) {
        $pdf .= sprintf("%010d 00000 n \n", $off);
    }
    return $pdf . "trailer\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
}

/** POSTs a TimeStampReq to the TSA and returns the response body. */
function post(string $url, string $request): string
{
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/timestamp-query\r\n",
        'content' => $request, 'ignore_errors' => false, 'timeout' => 30]]);
    $body = file_get_contents($url, false, $ctx);
    if ($body === false) {
        throw new RuntimeException("TSA $url did not answer");
    }
    return $body;
}

$license = getenv('NEXPDF_LICENSE') ?: '';
$mock = getenv('NEXPDF_MOCK_PKI') ?: '';
if ($license === '' || $mock === '') {
    echo "tsa: skipped (set NEXPDF_LICENSE and NEXPDF_MOCK_PKI; scripts/tsa-callback-e2e.sh php)\n";
    exit(0);
}
$key = is_file($license) ? file_get_contents($license) : $license;
check(NexPdf::activateLicense($key, 'server', getenv('NEXPDF_APP_ID') ?: 'nexpdf-webviewer') >= 1, 'activate');

// The test TSA prints one JSON line and serves until its stdin closes.
$proc = proc_open([$mock], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
check(is_resource($proc), 'start mock_pki_server');
$line = (string) fgets($pipes[1]);
check(preg_match('/"tsa_url":"([^"]+)"/', $line, $m) === 1, "tsa_url in $line");
$tsaUrl = $m[1];

try {
    $calls = 0;
    $requests = [];
    NexPdf::setTsaCallback(function (string $request) use ($tsaUrl, &$calls, &$requests): string {
        $calls++;
        $requests[] = $request;
        return post($tsaUrl, $request);
    });
    $doc = Document::openBytes(blankPdf());
    $bt = '{"name":"Ana","level":"B-T"}';
    $signed = $doc->signPkcs12('', null, $bt);
    check(str_starts_with($signed, '%PDF'), 'B-T signature');
    check($calls === 1, "the callback ran once: $calls");
    check(ord($requests[0][0]) === 0x30, 'the request is DER (a SEQUENCE)');
    $v = NexPdf::verifySignaturesJson($signed);
    check(str_contains($v, '"timestamp":true') && str_contains($v, '"timestamp_ok":true'), "signature time-stamp: $v");

    // A document time-stamp (B-LTA's last step) through the same callback; a later answer frees the earlier one.
    $stamped = NexPdf::addDocumentTimestampBytes($signed);
    check($calls === 2, "the callback ran twice: $calls");
    check(str_contains(NexPdf::verifySignaturesJson($stamped), '"document_timestamp":true'), 'document time-stamp');
    $again = Document::openBytes($signed)->addDocumentTimestamp();
    check($calls === 3 && str_contains(NexPdf::verifySignaturesJson($again), '"document_timestamp":true'), 'document method');

    // A callback that throws fails the call; the exception is kept.
    NexPdf::setTsaCallback(function (string $request): string {
        throw new RuntimeException('TSA down');
    });
    check(str_contains(errorOf(fn () => NexPdf::addDocumentTimestampBytes($signed)), 'TSA callback failed'), 'throwing callback');
    check(NexPdf::tsaCallbackError()?->getMessage() === 'TSA down', 'the exception is kept');

    // An empty answer fails too.
    NexPdf::setTsaCallback(fn (string $request): string => '');
    check(str_contains(errorOf(fn () => NexPdf::addDocumentTimestampBytes($signed)), 'TSA callback failed'), 'empty answer');

    // "tsa_url" wins over the callback.
    $used = false;
    NexPdf::setTsaCallback(function (string $request) use (&$used): string {
        $used = true;
        return '';
    });
    $viaUrl = NexPdf::addDocumentTimestampBytes($signed, json_encode(['tsa_url' => $tsaUrl]));
    check(!$used && str_contains(NexPdf::verifySignaturesJson($viaUrl), '"document_timestamp":true'), 'tsa_url wins');

    // Without a callback, B-T needs tsa_url.
    NexPdf::setTsaCallback(null);
    check(str_contains(errorOf(fn () => $doc->signPkcs12('', null, $bt)), 'tsa_url'), 'B-T without a callback');
} finally {
    NexPdf::setTsaCallback(null);
    fclose($pipes[0]);
    fclose($pipes[1]);
    proc_close($proc);
}
echo "tsa: all passed\n";
