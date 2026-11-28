<?php
declare(strict_types=1);

namespace Nexdevit\NexPdf;

/** A NexPDF call failed; the message is the engine's last error (for example a missing license module). */
class NexPdfException extends \RuntimeException
{
    /** The negative status of {@see NexPdf::activateLicense()} is the exception code; 0 otherwise. */
}
