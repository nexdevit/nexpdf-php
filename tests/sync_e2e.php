<?php
// Nexdevit\NexPdf\Sync with the real engine (libnexpdf_ffi over PHP FFI) against a running NexPDF WebViewer
// server: WebSocket and SSE clients, annotation and page changes, presence, a late client catching up,
// equal snapshots at the end. Run by `scripts/sync-e2e.sh php`, which starts the server and sets
// NEXPDF_SYNC_E2E_URL (and NEXPDF_SYNC_E2E_LICENSE, the trial key; NEXPDF_LIB_DIR for the library).
declare(strict_types=1);

use Nexdevit\NexPdf\Document;
use Nexdevit\NexPdf\NexPdf;
use Nexdevit\NexPdf\Sync;
use Nexdevit\NexPdf\SyncEngine;

spl_autoload_register(function (string $class): void {
    $file = __DIR__ . '/../src/' . substr($class, strlen('Nexdevit\\NexPdf\\')) . '.php';
    if (str_starts_with($class, 'Nexdevit\\NexPdf\\') && is_file($file)) {
        require $file;
    }
});

function check(bool $ok, string $what): void
{
    if (!$ok) {
        fwrite(STDERR, "FAILED: $what\n");
        exit(1);
    }
}

$url = getenv('NEXPDF_SYNC_E2E_URL') ?: '';
if ($url === '') {
    echo "sync e2e: skipped (set NEXPDF_SYNC_E2E_URL; scripts/sync-e2e.sh php)\n";
    exit(0);
}
$license = getenv('NEXPDF_SYNC_E2E_LICENSE') ?: '';
if ($license !== '') {
    check(NexPdf::activateLicense(trim((string) file_get_contents($license)), 'server', 'nexpdf-webviewer') >= 1, 'license');
}

final class Client
{
    public Document $doc;
    public Sync $sync;

    public function __construct(string $url, public string $id, string $transport)
    {
        // A throw-away client downloads the starting copy (and its seq).
        $dl = new Sync(new class implements SyncEngine {
            public function syncSetClientId(string $clientId): void
            {
            }

            public function syncExportLocalJson(int $sinceVersion): string
            {
                return '{"changes":[]}';
            }

            public function syncApplyJson(string $changesJson): string
            {
                return '{}';
            }
        }, ['url' => $url, 'clientId' => "$id-dl"]);
        $this->doc = Document::openBytes($dl->downloadDocument());
        $this->sync = new Sync($this->doc, ['url' => $url, 'clientId' => $id, 'name' => $id, 'since' => $dl->seq(),
            'flushInterval' => 0, 'reconnectDelay' => 0.2, 'transport' => $transport]);
        $this->sync->on('error', fn (Throwable $e) => fwrite(STDERR, "sync $id: {$e->getMessage()}\n"));
        check($this->sync->connect(20.0), "$id online");
    }

    public function rotation(int $page): int
    {
        return (int) (json_decode($this->doc->pageViewJson($page), true)['rotation'] ?? -1);
    }

    public function hasAnnotation(int $page, string $contents): bool
    {
        foreach (json_decode($this->doc->annotationsJson($page), true) as $a) {
            if (($a['contents'] ?? null) === $contents) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> every record: id, version, deleted, hash */
    public function state(): array
    {
        $out = [];
        foreach (json_decode($this->doc->syncSnapshotJson(), true)['changes'] as $c) {
            $out[] = "{$c['id']} {$c['version']['lamport']}@{$c['version']['client']} " . json_encode($c['deleted']) . ' ' . ($c['hash'] ?? '');
        }
        sort($out);
        return $out;
    }
}

/** Runs every client's event loop until $cond holds. */
function until(array $clients, string $what, callable $cond): void
{
    $deadline = microtime(true) + 20;
    while (microtime(true) < $deadline) {
        if ($cond()) {
            return;
        }
        foreach ($clients as $c) {
            $c->sync->poll(0.01);
        }
    }
    check(false, "timed out waiting for $what");
}

$alice = new Client($url, 'alice-php', 'auto');
$bob = new Client($url, 'bob-php', 'websocket');
check($alice->sync->transport() === 'websocket', 'auto picks the socket');
check($bob->sync->transport() === 'websocket', 'socket');
$all = [$alice, $bob];
$pages0 = $alice->doc->pageCount();

// Alice annotates, rotates page 0 and adds a page; Bob gets all three over his socket.
$alice->doc->addAnnotation(0, 'Square', '#FF0000', 1.0, 'from php', 50, 50, 150, 120);
$alice->doc->rotatePage(0, 90);
$alice->doc->addBlankPage();
$pushed = $alice->sync->flush();
check($pushed !== null && $pushed['ok'] === true && ($pushed['errors'] ?? []) === [], 'push: ' . json_encode($pushed));
until($all, "Bob has Alice's edits", fn () => $bob->doc->pageCount() === $pages0 + 1 && $bob->rotation(0) === 90 && $bob->hasAnnotation(0, 'from php'));

// Bob deletes the new page; Alice follows.
$bob->doc->deletePage($pages0);
check($bob->sync->flush() !== null, 'delete pushed');
until($all, 'Alice lost the page', fn () => $alice->doc->pageCount() === $pages0);

// Presence over the socket.
$bob->sync->setPresence(0, ['x' => 10, 'y' => 20]);
until($all, 'Alice sees Bob', function () use ($alice): bool {
    foreach ($alice->sync->peers() as $p) {
        if ($p['client'] === 'bob-php' && ($p['cursor']['y'] ?? null) == 20) {
            return true;
        }
    }
    return false;
});

// A late SSE client catches up and pushes over POST.
$carol = new Client($url, 'carol-php', 'sse');
check($carol->sync->transport() === 'sse', 'SSE');
$all[] = $carol;
until($all, 'Carol caught up', fn () => $carol->doc->pageCount() === $pages0 && $carol->rotation(0) === 90 && $carol->hasAnnotation(0, 'from php'));
$carol->doc->rotatePage(0, 180);
check($carol->sync->flush() !== null, 'Carol pushed');
until($all, 'the rotation reached the socket clients', fn () => $alice->rotation(0) === 270 && $bob->rotation(0) === 270);
$carol->sync->setPresence(1, null);
until($all, 'Bob sees Carol', fn () => in_array('carol-php', array_column($bob->sync->peers(), 'client'), true));

until($all, 'equal snapshots', fn () => $alice->state() === $bob->state() && $alice->state() === $carol->state());
$records = count($alice->state());
check($records > 0, 'records synced');
foreach ($all as $c) {
    check($c->sync->flush() === null, "{$c->id} has nothing left to push");
    $c->sync->close();
    $c->doc->close();
}
echo "sync e2e: all passed ($records records, WebSocket and SSE clients)\n";
