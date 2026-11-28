<?php
// End-to-end test against the native library. The licensed part runs when NEXPDF_LICENSE holds a key or a
// license.xml path (platform $NEXPDF_PLATFORM, default "server"; app id $NEXPDF_APP_ID, default "sdk-tests").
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

$env = fn (string $n, string $d): string => getenv($n) ?: $d;

check(NexPdf::version() !== '', 'version');
check(Document::isEbookZip(file_get_contents(__DIR__ . '/fixtures/book.epub')), 'epub is an e-book');
check(Document::isEbookZip(file_get_contents(__DIR__ . '/fixtures/comic.cbz')), 'cbz is an e-book');
check(!Document::isEbookZip(file_get_contents(__DIR__ . '/fixtures/office.docx')), 'docx is not an e-book');
check(!Document::isEbookZip(file_get_contents(__DIR__ . '/fixtures/sample.pdf')), 'pdf is not an e-book');
$doc = Document::open(__DIR__ . '/fixtures/sample.pdf');
check($doc->pageCount() === 1, 'page count');
check(str_contains($doc->extractPageText(0), 'Relatório'), 'text');
check(str_starts_with($doc->renderPagePng(0, 72), "\x89PNG"), 'render');
check($doc->pageWidth(0) > 100, 'page width');
check(is_array(json_decode($doc->searchJson('Relatório'), true)), 'search');
check(str_starts_with($doc->saveBytes(), '%PDF'), 'save');
check(str_contains(substr($doc->saveLinearized(), 0, 2048), '/Linearized'), 'linearized');
check(str_contains(errorOf(fn () => NexPdf::registerStandardFont('x')), 'font'), 'font bytes');
check(errorOf(fn () => Document::openBytes('not a pdf')) !== '', 'garbage');

$key = getenv('NEXPDF_LICENSE') ?: '';
if ($key === '') {
    check(str_contains(errorOf(fn () => $doc->addWatermark('DRAFT')), 'license'), 'unlicensed');
    echo "ok (set NEXPDF_LICENSE to run the licensed part)\n";
    exit(0);
}
if (is_file($key)) {
    $key = file_get_contents($key);
}
try {
    NexPdf::activateLicense('garbage', 'server', 'x');
    check(false, 'bad key accepted');
} catch (NexPdfException $e) {
    check($e->getCode() < 0, 'bad key code');
}
check(NexPdf::activateLicense($key, $env('NEXPDF_PLATFORM', 'server'), $env('NEXPDF_APP_ID', 'sdk-tests')) >= 1, 'activate');
check(NexPdf::isLicensed('editor'), 'editor module');
check($doc->addBlankPage() === 1, 'blank page');
$first = $doc->extractPages([0]);
check($first->pageCount() === 1, 'extract');
check($doc->appendDocument($first) === 1, 'append');
check($doc->pageCount() === 3, 'three pages');
$doc->setMetadata('Relatório SDK');
check(json_decode($doc->metadataJson(), true)['title'] === 'Relatório SDK', 'metadata');
check($doc->addWatermark('DRAFT') === 1, 'watermark');
$doc->encryptAes256('user', 'owner');
$locked = $doc->saveBytes();
check(errorOf(fn () => Document::openBytes($locked)) !== '', 'password required');
check(Document::openBytes($locked, 'user')->pageCount() === 3, 'reopen');
check(Document::fromHtml('<h1>Olá</h1>')->pageCount() === 1, 'html');
check(Document::open(__DIR__ . '/fixtures/book.epub')->pageCount() >= 1, 'open epub');
check(Document::open(__DIR__ . '/fixtures/comic.cbz')->pageCount() === 2, 'open cbz');
$doc->close();
try {
    $doc->pageCount();
    check(false, 'closed document used');
} catch (LogicException) {
}
echo "ok (licensed)\n";
