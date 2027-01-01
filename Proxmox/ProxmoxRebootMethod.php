<?php

declare(strict_types=1);

namespace Modules\Addons\CustomModule\Proxmox;

use App\Models\Device;
use ArrayObject;
use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Modules\Addons\CustomModule\BackendUi\Services\CustomModuleAccess;
use Modules\Addons\OSInstallation\Model\OsProvisioning;
use Throwable;

/**
 * A reboot method for operating system installations on Proxmox VE virtual machines.
 *
 * It does what IPMI does for a physical server: sets network boot and restarts the machine. EasyDCIM does the rest.
 * To support another system, replace ProxmoxClient and the steps of restart(), and keep the four listeners.
 */
final class ProxmoxRebootMethod
{
    /** The value stored as the Reboot Method of a device. */
    public const METHOD = CustomModuleAccess::KEY.'_proxmox';

    /** Settings of one device. */
    public const NODE = self::METHOD.'_node';

    public const VM = self::METHOD.'_vm';

    /** Seconds to wait for the VM; the request that starts an installation waits as well. */
    private const STOP_SECONDS = 20;

    private const START_SECONDS = 15;

    /** Seconds to wait before each new try after a break in the connection to Proxmox. */
    private const RETRY_PAUSES = [5, 10, 15];

    /** Listener: offer the method as the default of a provisioning server. */
    public function serverFields(ArrayObject $fields): void
    {
        if (! $this->settings()->active() || ! isset($fields['rebootmethod'])) {
            return;
        }
        $method = $fields['rebootmethod'];
        $method['options'][self::METHOD] = $this->text('method');
        $fields['rebootmethod'] = $method;
    }

    /** Listener: offer the method and its settings on a device. */
    public function deviceFields(ArrayObject $fields): void
    {
        if (! $this->settings()->active()) {
            return;
        }
        $this->serverFields($fields);
        $fields[self::NODE] = ['type' => 'Text', 'label' => $this->text('node'), 'helper' => $this->text('node_help')];
        $fields[self::VM] = ['type' => 'Text', 'label' => $this->text('vm'), 'helper' => $this->text('vm_help'),
            'attributes' => ['type' => 'number', 'min' => 100, 'max' => 999999999]];
    }

    /** Listener: the installation is ready and the server has to boot from the network. */
    public function reboot(Device $device, OsProvisioning $provision, string $method): void
    {
        if ($method !== self::METHOD || ! $this->settings()->active()) {
            return;
        }
        try {
            $this->restartWithRetries($device, $provision);
        } catch (ProxmoxException $exception) {
            $this->status($provision, $exception->getMessage());
        } catch (Throwable $exception) {
            Log::error('[CustomModule] The Proxmox restart failed.', ['device' => $device->getKey(), 'exception' => $exception::class]);
            $this->status($provision, $this->text('error_unexpected'));
        }
    }

    /**
     * Listener: the installation ended, failed or was cancelled, so the VM boots from its disk again.
     *
     * Proxmox applies the order at the next full stop and start. Until then a network boot gets no answer from
     * EasyDCIM and the VM goes on to its disk, so a failure here is only logged.
     */
    public function restoreBootOrder(Device $device, mixed $configuration, mixed $serverConfiguration): void
    {
        try {
            $stored = get_os_device_configuration($device->getKey());
            $method = ($stored['rebootmethod'] ?? '') ?: (is_array($serverConfiguration) ? $serverConfiguration['rebootmethod'] ?? '' : '');
            if ($method !== self::METHOD || ! $this->settings()->active()) {
                return;
            }
            [$node, $vm, $config] = $this->machine($device);
            [$cards, $others] = $this->bootOrder($config);
            if ($cards !== [] && $others !== []) {
                $this->client()->setBootOrder($node, $vm, [...$others, ...$cards]);
            }
        } catch (Throwable $exception) {
            Log::warning('[CustomModule] The boot order of the Proxmox VM was not restored.', ['device' => $device->getKey(),
                'reason' => $exception instanceof ProxmoxException ? $exception->getMessage() : $exception::class]);
        }
    }

    /** Repeats the restart after a short break in the connection; when Proxmox stays unreachable, the installation fails. */
    private function restartWithRetries(Device $device, OsProvisioning $provision): void
    {
        $startSent = false;
        foreach ([...self::RETRY_PAUSES, null] as $number => $pause) {
            // Cancelled or ended during the pause: the VM must not boot into the installer.
            if ($number > 0 && ! OsProvisioning::query()->whereKey($provision->getKey())->whereNull('finished_at')->exists()) {
                return;
            }
            try {
                $this->restart($device, fn (string $line) => $this->status($provision, $line), $startSent);

                return;
            } catch (ProxmoxException $exception) {
                if (! $exception->temporary) {
                    throw $exception;
                }
                if ($pause !== null) {
                    $this->status($provision, $this->text('status_retry', ['number' => $number + 1, 'total' => count(self::RETRY_PAUSES)]));
                    Sleep::for($pause)->seconds();
                } elseif ($startSent) {
                    // The VM may be installing already, so the installation goes on.
                    $this->status($provision, $this->text('error_not_confirmed'));
                } else {
                    $this->fail($device, $provision, $exception->getMessage());
                }
            }
        }
    }

    private function fail(Device $device, OsProvisioning $provision, string $reason): void
    {
        $module = $provision->getAttribute('server')?->getModuleInstance();
        if (! is_object($module) || ! method_exists($module, 'failProvisioning')
            || ! $module->failProvisioning($device, $reason, (int) $provision->getKey())) {
            $this->status($provision, $reason);
        }
    }

    /**
     * @param  Closure(string): void  $status
     * @param  bool  $startSent  Whether an earlier try sent the start; set to true right before the start is sent.
     */
    private function restart(Device $device, Closure $status, bool &$startSent): void
    {
        // Nothing is changed before the VM is known to be the machine of this device.
        [$node, $vm, $config, $card] = $this->machine($device);
        $client = $this->client();

        if ($client->running($node, $vm)) {
            if ($startSent) {
                // Only the answer was lost.
                $status($this->text('status_started', ['vm' => $vm]));

                return;
            }
            $client->stop($node, $vm);
            $this->waitFor(false, $node, $vm, self::STOP_SECONDS, 'error_not_stopped');
        }
        $client->setBootOrder($node, $vm, [$card, ...$this->bootOrder($config)[1]]);
        $status($this->text('status_network_boot', ['vm' => $vm, 'card' => $card]));

        $startSent = true;
        $client->start($node, $vm);
        $this->waitFor(true, $node, $vm, self::START_SECONDS, 'error_not_started');
        $status($this->text('status_started', ['vm' => $vm]));
    }

    /**
     * The VM of the device, checked by its MAC address: an installation erases the disks, so a mistyped ID must not reach another VM.
     *
     * @return array{0: string, 1: int, 2: array<string, mixed>, 3: string} Node, VM ID, configuration and network card.
     */
    private function machine(Device $device): array
    {
        $settings = get_os_device_configuration($device->getKey());
        $node = trim((string) ($settings[self::NODE] ?? ''));
        $vm = trim((string) ($settings[self::VM] ?? ''));
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/iD', $node) !== 1 || preg_match('/^[1-9]\d{2,8}$/D', $vm) !== 1) {
            throw new ProxmoxException($this->text('error_not_configured'));
        }
        $config = $this->client()->config($node, (int) $vm);
        $mac = $this->mac((string) $device->getMetaAttribute('MAC Address'));
        foreach ($config as $key => $value) {
            // For example net0: virtio=BC:24:11:00:00:01,bridge=vmbr0
            if ($mac !== '' && preg_match('/^net\d+$/D', (string) $key) === 1 && is_string($value)
                && preg_match('/(?:^|,)[a-z0-9-]+=((?:[0-9a-f]{2}:){5}[0-9a-f]{2})(?:,|$)/i', $value, $match) === 1 && $this->mac($match[1]) === $mac) {
                return [$node, (int) $vm, $config, (string) $key];
            }
        }

        throw new ProxmoxException($this->text('error_mac', ['vm' => $vm]));
    }

    /**
     * The boot devices of the VM in their order: network cards and everything else.
     *
     * @param  array<string, mixed>  $config
     * @return array{0: list<string>, 1: list<string>}
     */
    private function bootOrder(array $config): array
    {
        $devices = [];
        if (preg_match('/(?:^|,)order=([^,]*)/', (string) ($config['boot'] ?? ''), $match) === 1) {
            $devices = array_values(array_filter(explode(';', $match[1])));
        }
        $isCard = static fn (string $device): bool => preg_match('/^net\d+$/D', $device) === 1;
        $others = array_values(array_filter($devices, static fn (string $device): bool => ! $isCard($device)));
        if ($others === []) {
            // No order, or the notation of older Proxmox versions: take the disks of the VM.
            $others = array_values(array_filter(array_map('strval', array_keys($config)), static fn (string $key): bool => preg_match('/^(?:scsi|virtio|sata|ide)\d+$/D', $key) === 1
                && is_string($config[$key]) && ! str_contains($config[$key], 'media=cdrom')));
            natsort($others);
        }

        return [array_values(array_filter($devices, $isCard)), array_values($others)];
    }

    private function waitFor(bool $running, string $node, int $vm, int $seconds, string $error): void
    {
        for ($second = 0; $second < $seconds; $second++) {
            Sleep::for(1)->second();
            if ($this->client()->running($node, $vm) === $running) {
                return;
            }
        }

        throw new ProxmoxException($this->text($error, ['vm' => $vm]));
    }

    /** The log of an installation keeps one line per second, hence the pause. */
    private function status(OsProvisioning $provision, string $line): void
    {
        Sleep::for(1)->second();
        os_update_status_for_provision($provision->getKey(), $line);
    }

    private function mac(string $address): string
    {
        $mac = strtolower((string) preg_replace('/[^0-9a-f]/i', '', $address));

        return strlen($mac) === 12 ? $mac : '';
    }

    private function settings(): ProxmoxSettings
    {
        return app(ProxmoxSettings::class);
    }

    private function client(): ProxmoxClient
    {
        return app(ProxmoxClient::class);
    }

    /** @param  array<string, int|string>  $replace */
    private function text(string $key, array $replace = []): string
    {
        return trans(CustomModuleAccess::LANG.'proxmox_'.$key, $replace);
    }
}
