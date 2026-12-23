<?php

declare(strict_types=1);

namespace Modules\Addons\CustomModule\Proxmox;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Modules\Addons\CustomModule\BackendUi\Services\CustomModuleAccess;

/** The connection to Proxmox VE, stored as options. The token secret is stored encrypted. */
final class ProxmoxSettings
{
    private const PREFIX = CustomModuleAccess::OPTIONS.'proxmox_';

    /** @return array{proxmox_enabled: bool, proxmox_url: string, proxmox_token_id: string, proxmox_verify_tls: bool, proxmox_ca: string} Everything but the secret. */
    public function values(): array
    {
        $verify = $this->option('verify_tls');

        return [
            'proxmox_enabled' => (bool) $this->option('enabled'),
            'proxmox_url' => (string) $this->option('url'),
            'proxmox_token_id' => (string) $this->option('token_id'),
            // On until somebody turns it off.
            'proxmox_verify_tls' => $verify === null || (bool) $verify,
            'proxmox_ca' => (string) $this->option('ca'),
        ];
    }

    public function hasSecret(): bool
    {
        return (string) $this->option('token_secret') !== '';
    }

    /** The token secret; empty when there is none or when it was encrypted with another APP_KEY. */
    public function secret(): string
    {
        $stored = (string) $this->option('token_secret');
        if ($stored === '') {
            return '';
        }
        try {
            return Crypt::decryptString($stored);
        } catch (DecryptException) {
            return '';
        }
    }

    /** Whether the reboot method is offered and used. */
    public function active(): bool
    {
        $values = $this->values();

        return $values['proxmox_enabled'] && $values['proxmox_url'] !== '' && $values['proxmox_token_id'] !== '' && $this->hasSecret();
    }

    /** @param  array<string, mixed>  $values  Validated values. An empty secret keeps the stored one, an empty address removes it. */
    public function save(array $values): void
    {
        $url = rtrim((string) ($values['proxmox_url'] ?? ''), '/');
        $this->store('enabled', ! empty($values['proxmox_enabled']) ? '1' : '0');
        $this->store('url', $url);
        $this->store('token_id', (string) ($values['proxmox_token_id'] ?? ''));
        $this->store('verify_tls', ! empty($values['proxmox_verify_tls']) ? '1' : '0');
        $this->store('ca', trim((string) ($values['proxmox_ca'] ?? '')));

        $secret = (string) ($values['proxmox_token_secret'] ?? '');
        if ($url === '') {
            $this->store('token_secret', '');
        } elseif ($secret !== '') {
            $this->store('token_secret', Crypt::encryptString($secret));
        }
    }

    private function option(string $name): mixed
    {
        return app('OptionRepository')->get(self::PREFIX.$name);
    }

    private function store(string $name, string $value): void
    {
        app('OptionRepository')->add(self::PREFIX.$name, $value);
    }
}
