<?php

declare(strict_types=1);

namespace Modules\Addons\CustomModule\Proxmox;

use RuntimeException;

/** A failure with a text for the administrator; it never holds the token or an answer of Proxmox. */
final class ProxmoxException extends RuntimeException
{
    /** @param  bool  $temporary  Proxmox could not be reached, so the same step may work a moment later. */
    public function __construct(string $message, public readonly bool $temporary = false)
    {
        parent::__construct($message);
    }
}
