<?php
declare(strict_types=1);

namespace Nexdevit\NexPdf;

/** {@see SyncEngine} over a {@see Document} (its generated sync methods). */
final class DocumentSyncEngine implements SyncEngine
{
    public function __construct(public readonly Document $document)
    {
    }

    public function syncSetClientId(string $clientId): void
    {
        $this->document->syncSetClientId($clientId);
    }

    public function syncExportLocalJson(int $sinceVersion): string
    {
        return $this->document->syncExportLocalJson($sinceVersion);
    }

    public function syncApplyJson(string $changesJson): string
    {
        return $this->document->syncApplyJson($changesJson);
    }
}
