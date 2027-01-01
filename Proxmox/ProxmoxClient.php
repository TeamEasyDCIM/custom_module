<?php

declare(strict_types=1);

namespace Modules\Addons\CustomModule\Proxmox;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Modules\Addons\CustomModule\BackendUi\Services\CustomModuleAccess;

/** The few calls of the Proxmox VE API that the reboot method needs. */
final class ProxmoxClient
{
    /** HTTP codes of a short break: a gateway, or a cluster node that the Proxmox API could not reach (595, 596, 599). */
    private const TEMPORARY = [502, 503, 504, 595, 596, 599];

    public function __construct(private readonly ProxmoxSettings $settings) {}

    public function version(): string
    {
        $version = $this->call('get', 'version')['version'] ?? null;

        return is_string($version) ? $version : '';
    }

    /** @return array<string, mixed> The configuration of the VM, as it will be after its next start. */
    public function config(string $node, int $vm): array
    {
        return $this->call('get', $this->path($node, $vm, 'config'));
    }

    public function running(string $node, int $vm): bool
    {
        return ($this->call('get', $this->path($node, $vm, 'status/current'))['status'] ?? null) === 'running';
    }

    /** Proxmox answers before the VM is off; ask running() for the result. */
    public function stop(string $node, int $vm): void
    {
        $this->call('post', $this->path($node, $vm, 'status/stop'));
    }

    /** Proxmox answers before the VM is on; ask running() for the result. */
    public function start(string $node, int $vm): void
    {
        $this->call('post', $this->path($node, $vm, 'status/start'));
    }

    /** @param  list<string>  $devices  For example `net0`, `scsi0`. */
    public function setBootOrder(string $node, int $vm, array $devices): void
    {
        $this->call('put', $this->path($node, $vm, 'config'), ['boot' => 'order='.implode(';', $devices)]);
    }

    private function path(string $node, int $vm, string $action): string
    {
        return 'nodes/'.rawurlencode($node).'/qemu/'.$vm.'/'.$action;
    }

    /** @return array<string, mixed> */
    private function call(string $method, string $path, array $data = []): array
    {
        try {
            $response = $this->request()->{$method}($path, $data);
        } catch (ConnectionException $exception) {
            // The original text may name addresses, so only its kind is passed on.
            $certificate = preg_match('/SSL|certificate/i', $exception->getMessage()) === 1;
            throw new ProxmoxException($this->text($certificate ? 'certificate' : 'connection'), ! $certificate);
        }
        if (! $response->successful()) {
            throw new ProxmoxException($this->text(match ($response->status()) {
                401 => 'unauthorized',
                403 => 'forbidden',
                default => 'refused',
            }, ['code' => $response->status()]), in_array($response->status(), self::TEMPORARY, true));
        }
        $answer = $response->json('data');

        return is_array($answer) ? $answer : [];
    }

    private function request(): PendingRequest
    {
        $values = $this->settings->values();
        $secret = $this->settings->secret();
        if ($secret === '') {
            throw new ProxmoxException($this->text('no_secret'));
        }
        $options = ['verify' => $values['proxmox_verify_tls'], 'allow_redirects' => false];
        if ($values['proxmox_verify_tls'] && $values['proxmox_ca'] !== '') {
            // Given as text: a file would have to exist on every node of a High Availability cluster.
            $options['curl'] = [CURLOPT_CAINFO_BLOB => $values['proxmox_ca']];
        }

        return Http::baseUrl($values['proxmox_url'].'/api2/json')
            ->withHeaders(['Authorization' => 'PVEAPIToken='.$values['proxmox_token_id'].'='.$secret])
            ->withOptions($options)
            ->connectTimeout(5)
            ->timeout(10)
            ->acceptJson()
            ->asForm();
    }

    /** @param  array<string, int|string>  $replace */
    private function text(string $key, array $replace = []): string
    {
        return trans(CustomModuleAccess::LANG.'proxmox_error_'.$key, $replace);
    }
}
