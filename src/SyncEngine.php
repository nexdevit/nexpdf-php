<?php
declare(strict_types=1);

namespace Nexdevit\NexPdf;

/**
 * The document operations {@see Sync} uses: a {@see Document} (through {@see DocumentSyncEngine}), or
 * anything with the same three calls (a stub in tests).
 */
interface SyncEngine
{
    public function syncSetClientId(string $clientId): void;

    /** `nexpdf_sync_export_local_json`: this copy's own changes after $sinceVersion. */
    public function syncExportLocalJson(int $sinceVersion): string;

    /** `nexpdf_sync_apply_json`: merges a change set and returns the apply report (JSON). */
    public function syncApplyJson(string $changesJson): string;
}
