<?php

declare(strict_types=1);

namespace Modules\Addons\CustomModule\BackendUi\Http\Controllers;

use App\BackendUi\Http\Controllers\V1\BackendUiController;
use App\BackendUi\Http\Responses\BackendUiResponse;
use App\BackendUi\Services\Extensions\ExtensionContent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Addons\CustomModule\BackendUi\Services\CustomModuleAccess;
use Modules\Addons\CustomModule\BackendUi\Services\CustomModuleSettings;
use Modules\Addons\CustomModule\Proxmox\ProxmoxSettings;

/** The Settings page: one form on the `addons-declarative-form` template. */
final class SettingsController extends BackendUiController
{
    public function __construct(private readonly CustomModuleSettings $settings, private readonly ProxmoxSettings $proxmox) {}

    /**
     * Read the Custom Module settings form
     *
     * Returns the sections, fields and current values of the form. Requires the active web-admin session, the Custom Module permission and an active addon.
     *
     * @group Backend UI Endpoints
     *
     * @subgroup Custom Module
     *
     * @authenticated
     *
     * @return JsonResponse Backend UI response envelope.
     *
     * @response 200 scenario="Synthetic success excerpt" {"success":true,"status":"success","message":"Success","data":{"description":"","submit_label":"Save Changes","sections":[],"values":{"log_level":"info"}}}
     */
    public function show(): JsonResponse
    {
        $lang = CustomModuleAccess::LANG;

        // ExtensionContent keeps plain text only, so always answer through it.
        return BackendUiResponse::success(ExtensionContent::form([
            'description' => trans($lang.'settings_description'),
            'submit_label' => trans('backend/global.save_changes'),
            'sections' => [[
                'key' => 'general',
                'title' => trans($lang.'settings_general_title'),
                'description' => trans($lang.'settings_general_desc'),
                'fields' => [
                    ['key' => 'notifications_enabled', 'type' => 'boolean', 'label' => trans($lang.'field_notifications_enabled'),
                        'helper' => trans($lang.'field_notifications_enabled_help')],
                    ['key' => 'notification_email', 'type' => 'email', 'label' => trans($lang.'field_notification_email'),
                        'placeholder' => 'admin@example.com', 'helper' => trans($lang.'field_notification_email_help')],
                    ['key' => 'log_level', 'type' => 'select', 'label' => trans($lang.'field_log_level'), 'required' => true,
                        'helper' => trans($lang.'field_log_level_help'),
                        'options' => array_map(static fn (string $level): array => ['value' => $level, 'label' => trans($lang.'log_level_'.$level)], CustomModuleSettings::LOG_LEVELS)],
                ],
            ], [
                'key' => 'proxmox',
                'title' => trans($lang.'proxmox_title'),
                'description' => trans($lang.'proxmox_desc'),
                'fields' => [
                    ['key' => 'proxmox_enabled', 'type' => 'boolean', 'label' => trans($lang.'proxmox_enabled'), 'helper' => trans($lang.'proxmox_enabled_help')],
                    ['key' => 'proxmox_url', 'type' => 'text', 'label' => trans($lang.'proxmox_url'), 'placeholder' => 'https://pve.example.com:8006', 'helper' => trans($lang.'proxmox_url_help')],
                    ['key' => 'proxmox_token_id', 'type' => 'text', 'label' => trans($lang.'proxmox_token_id'), 'placeholder' => 'easydcim@pve!reboot'],
                    // The value of a password field is never sent; `stored` tells the page that there is one.
                    ['key' => 'proxmox_token_secret', 'type' => 'password', 'label' => trans($lang.'proxmox_token_secret'), 'stored' => $this->proxmox->hasSecret()],
                    ['key' => 'proxmox_verify_tls', 'type' => 'boolean', 'label' => trans($lang.'proxmox_verify_tls'), 'helper' => trans($lang.'proxmox_verify_tls_help')],
                    ['key' => 'proxmox_ca', 'type' => 'textarea', 'label' => trans($lang.'proxmox_ca'), 'helper' => trans($lang.'proxmox_ca_help')],
                ],
            ]],
            'values' => $this->values(),
        ]));
    }

    /**
     * Save the Custom Module settings
     *
     * Stores the settings of the form. The Proxmox fields may be left out; then they stay as they are. Requires the active web-admin session, the Custom Module permission and an active addon; unsafe methods require web CSRF.
     *
     * @group Backend UI Endpoints
     *
     * @subgroup Custom Module
     *
     * @authenticated
     *
     * @bodyParam values object required The values of the form. No-example.
     * @bodyParam values.notifications_enabled boolean required Device deletion notifications. No-example.
     * @bodyParam values.notification_email string Recipient address. No-example.
     * @bodyParam values.log_level string required One of debug, info, warning, error. No-example.
     * @bodyParam values.proxmox_enabled boolean Offer the Proxmox reboot method. No-example.
     * @bodyParam values.proxmox_url string HTTPS address of the Proxmox API. An empty one removes the token secret. No-example.
     * @bodyParam values.proxmox_token_id string API token ID. No-example.
     * @bodyParam values.proxmox_token_secret string API token secret, never answered; an empty one keeps the stored one. Required again when the address changes. No-example.
     * @bodyParam values.proxmox_verify_tls boolean Verify the certificate of Proxmox. No-example.
     * @bodyParam values.proxmox_ca string Certificate of the certificate authority, in PEM format. No-example.
     *
     * @param  Request  $request  Current request.
     * @return JsonResponse Backend UI response envelope.
     *
     * @response 200 scenario="Synthetic success" {"success":true,"status":"success","message":"Settings have been saved.","data":{"values":{"notifications_enabled":true,"notification_email":"","log_level":"info"}}}
     */
    public function update(Request $request): JsonResponse
    {
        // Only these keys are stored, whatever else the request holds.
        $values = $request->validate([
            'values' => ['required', 'array'],
            'values.notifications_enabled' => ['required', 'boolean'],
            'values.notification_email' => ['nullable', 'string', 'email', 'max:255'],
            'values.log_level' => ['required', 'string', Rule::in(CustomModuleSettings::LOG_LEVELS)],
            'values.proxmox_enabled' => ['sometimes', 'boolean'],
            // HTTPS only, and no user name, path or query: the token goes to this address.
            'values.proxmox_url' => ['nullable', 'string', 'max:255', 'regex:~^https://(?:[a-z0-9.-]+|\[[0-9a-f:]+\])(?::\d{1,5})?/?$~iD'],
            'values.proxmox_token_id' => ['nullable', 'string', 'max:255', 'regex:/^[^\s@!=:]+@[a-z0-9._-]+![a-z][a-z0-9._-]*$/iD'],
            'values.proxmox_token_secret' => ['nullable', 'string', 'max:255', 'regex:/^[a-z0-9-]+$/iD'],
            'values.proxmox_verify_tls' => ['sometimes', 'boolean'],
            'values.proxmox_ca' => ['nullable', 'string', 'max:20000', static function (string $attribute, mixed $value, \Closure $fail): void {
                // The prefix matters: openssl_x509_read() would also open a file:// path.
                if (! str_starts_with(trim((string) $value), '-----BEGIN CERTIFICATE-----') || @openssl_x509_read(trim((string) $value)) === false) {
                    $fail(trans(CustomModuleAccess::LANG.'proxmox_ca_invalid'));
                }
            }],
        ])['values'];
        $sent = array_filter($values, static fn (string $key): bool => str_starts_with($key, 'proxmox_'), ARRAY_FILTER_USE_KEY);
        $proxmox = $sent === [] ? null : $this->checkProxmox($sent + $this->proxmox->values());

        $this->settings->save($values);
        if ($proxmox !== null) {
            $this->proxmox->save($proxmox);
        }

        return BackendUiResponse::success(['values' => $this->values(), 'stored' => ['proxmox_token_secret' => $this->proxmox->hasSecret()]],
            trans(CustomModuleAccess::LANG.'settings_saved'));
    }

    /** @return array<string, bool|string> Every value but the secret. */
    private function values(): array
    {
        return $this->settings->values() + $this->proxmox->values();
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function checkProxmox(array $values): array
    {
        $errors = [];
        $url = rtrim((string) ($values['proxmox_url'] ?? ''), '/');
        $secret = (string) ($values['proxmox_token_secret'] ?? '');
        $stored = $this->proxmox->hasSecret();
        if ($stored && $secret === '' && $url !== '' && $url !== $this->proxmox->values()['proxmox_url']) {
            // Otherwise anyone who may edit this page could send the stored token to an address of their own.
            $errors['values.proxmox_token_secret'] = trans(CustomModuleAccess::LANG.'proxmox_secret_again');
        }
        if (! empty($values['proxmox_enabled'])) {
            $missing = ['proxmox_url' => $url === '', 'proxmox_token_id' => (string) ($values['proxmox_token_id'] ?? '') === '', 'proxmox_token_secret' => $secret === '' && ! $stored];
            foreach (array_keys(array_filter($missing)) as $key) {
                $errors['values.'.$key] = trans(CustomModuleAccess::LANG.'proxmox_required', ['field' => trans(CustomModuleAccess::LANG.$key)]);
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $values;
    }
}
