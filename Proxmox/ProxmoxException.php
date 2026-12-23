<?php

declare(strict_types=1);

namespace Modules\Addons\CustomModule\Proxmox;

use RuntimeException;

/** A failure with a text for the administrator; it never holds the token or an answer of Proxmox. */
final class ProxmoxException extends RuntimeException {}
