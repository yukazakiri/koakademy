<?php

declare(strict_types=1);

namespace App\Http\Requests\Administrators;

use App\Models\GeneralSetting;
use App\Services\ObservabilityEndpointGuard;
use App\Services\ObservabilityToolsSettingsService;
use App\Support\ObservabilityRuntimeOverrides;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class UpdateObservabilityToolsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('updateObservability', GeneralSetting::class) === true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = [
            'tools' => ['required', 'array'],

            'tools.laralyze' => ['required', 'array'],
            'tools.laralyze.enabled' => ['required', 'boolean'],
            'tools.laralyze.retention' => ['required', 'integer', 'min:1', 'max:365'],
            'tools.laralyze.requests_sample_rate' => ['required', 'numeric', 'min:0', 'max:1'],
            'tools.laralyze.slow_request_threshold' => ['required', 'integer', 'min:100', 'max:60000'],
            'tools.laralyze.traces_enabled' => ['required', 'boolean'],
            'tools.laralyze.traces_sample_rate' => ['required', 'numeric', 'min:0', 'max:1'],
            'tools.laralyze.ai_recorder_enabled' => ['required', 'boolean'],
            'tools.laralyze.assistant_enabled' => ['required', 'boolean'],
            'tools.laralyze.recorders' => ['sometimes', 'array'],
            'tools.laralyze.alerts' => ['sometimes', 'array'],
            'tools.laralyze.alerts.mail' => ['nullable', 'string', 'max:512'],
            'tools.laralyze.alerts.slack_webhook' => ['nullable', 'string', 'max:1024'],
            'tools.laralyze.alerts.clear_slack_webhook' => ['sometimes', 'boolean'],
            'tools.laralyze.alerts.discord_webhook' => ['nullable', 'string', 'max:1024'],
            'tools.laralyze.alerts.clear_discord_webhook' => ['sometimes', 'boolean'],
            'tools.laralyze.alerts.every' => ['sometimes', 'integer', 'min:1', 'max:1440'],
            'tools.laralyze.alerts.rules_exceptions' => ['sometimes', 'boolean'],
            'tools.laralyze.alerts.rules_error_rate' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'tools.laralyze.alerts.rules_failed_jobs' => ['sometimes', 'integer', 'min:1', 'max:10000'],

            'tools.pulse' => ['required', 'array'],
            'tools.pulse.enabled' => ['required', 'boolean'],
            'tools.pulse.user_requests_sample_rate' => ['required', 'numeric', 'min:0', 'max:1'],
            'tools.pulse.slow_requests_sample_rate' => ['required', 'numeric', 'min:0', 'max:1'],
            'tools.pulse.slow_queries_sample_rate' => ['required', 'numeric', 'min:0', 'max:1'],
            'tools.pulse.cache_interactions_sample_rate' => ['required', 'numeric', 'min:0', 'max:1'],

            'tools.trail' => ['required', 'array'],
            'tools.trail.enabled' => ['required', 'boolean'],
            'tools.trail.dashboard_enabled' => ['required', 'boolean'],
            'tools.trail.sampling' => ['required', 'numeric', 'min:0', 'max:1'],
            'tools.trail.retention' => ['required', 'integer', 'min:1', 'max:365'],
            'tools.trail.capture_enabled' => ['required', 'boolean'],
            'tools.trail.capture_system_prompt' => ['required', 'boolean'],

            'tools.telescope' => ['required', 'array'],
            'tools.telescope.enabled' => ['required', 'boolean'],

            'tools.nightwatch' => ['required', 'array'],
            'tools.nightwatch.enabled' => ['required', 'boolean'],
            'tools.nightwatch.token' => ['nullable', 'string', 'max:2048'],
            'tools.nightwatch.clear_token' => ['sometimes', 'boolean'],
            'tools.nightwatch.requests_sample_rate' => ['required', 'numeric', 'min:0', 'max:1'],
            'tools.nightwatch.commands_sample_rate' => ['required', 'numeric', 'min:0', 'max:1'],
            'tools.nightwatch.exceptions_sample_rate' => ['required', 'numeric', 'min:0', 'max:1'],
            'tools.nightwatch.scheduled_tasks_sample_rate' => ['required', 'numeric', 'min:0', 'max:1'],
            'tools.nightwatch.capture_request_payload' => ['required', 'boolean'],
            'tools.nightwatch.capture_exception_source_code' => ['required', 'boolean'],
            'tools.nightwatch.ingest_uri' => ['nullable', 'string', 'max:255'],

            'tools.laraowl' => ['required', 'array'],
            'tools.laraowl.enabled' => ['required', 'boolean'],
            'tools.laraowl.server_url' => ['nullable', 'string', 'max:512'],
            'tools.laraowl.token' => ['nullable', 'string', 'max:2048'],
            'tools.laraowl.clear_token' => ['sometimes', 'boolean'],
            'tools.laraowl.requests_sample_rate' => ['required', 'numeric', 'min:0', 'max:1'],
            'tools.laraowl.commands_sample_rate' => ['required', 'numeric', 'min:0', 'max:1'],
            'tools.laraowl.exceptions_sample_rate' => ['required', 'numeric', 'min:0', 'max:1'],
            'tools.laraowl.tasks_sample_rate' => ['required', 'numeric', 'min:0', 'max:1'],
            'tools.laraowl.capture_payload' => ['required', 'boolean'],

            'tools.simplestats' => ['required', 'array'],
            'tools.simplestats.enabled' => ['required', 'boolean'],
            'tools.simplestats.api_url' => ['nullable', 'string', 'max:512'],
            'tools.simplestats.api_token' => ['nullable', 'string', 'max:2048'],
            'tools.simplestats.clear_token' => ['sometimes', 'boolean'],
            'tools.simplestats.beacon_enabled' => ['required', 'boolean'],
            'tools.simplestats.log_errors' => ['required', 'boolean'],
        ];

        foreach (array_keys(ObservabilityRuntimeOverrides::LARALYZE_RECORDER_MAP) as $recorderKey) {
            $rules["tools.laralyze.recorders.{$recorderKey}"] = ['sometimes', 'boolean'];
        }

        return $rules;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $tools = $this->input('tools', []);

            if (! is_array($tools)) {
                return;
            }

            $service = app(ObservabilityToolsSettingsService::class);
            $guard = app(ObservabilityEndpointGuard::class);

            $tokenRequirements = [
                'nightwatch' => ['field' => 'token', 'label' => 'Laravel Nightwatch'],
                'laraowl' => ['field' => 'token', 'label' => 'LaraOwl'],
                'simplestats' => ['field' => 'api_token', 'label' => 'SimpleStats'],
            ];

            foreach ($tokenRequirements as $key => $spec) {
                $row = $tools[$key] ?? [];
                if (! is_array($row) || ! ($row['enabled'] ?? false)) {
                    continue;
                }

                $incomingToken = mb_trim((string) ($row[$spec['field']] ?? ''));
                $clearToken = (bool) ($row['clear_token'] ?? false);
                $hasExisting = ! $clearToken && $service->hasStoredOrEnvToken($key);

                if ($incomingToken === '' && ! $hasExisting) {
                    $validator->errors()->add(
                        "tools.{$key}.{$spec['field']}",
                        "A valid token is required when {$spec['label']} is enabled."
                    );
                }
            }

            $ingestUri = mb_trim((string) ($tools['nightwatch']['ingest_uri'] ?? ''));
            if ($ingestUri !== '') {
                $uriError = $guard->validateHostPort($ingestUri);
                if ($uriError !== null) {
                    $validator->errors()->add('tools.nightwatch.ingest_uri', $uriError);
                }
            }

            $laraowlUrl = mb_trim((string) ($tools['laraowl']['server_url'] ?? ''));
            if ($laraowlUrl !== '') {
                $error = $guard->validateExternalUrl($laraowlUrl, requireHttps: app()->isProduction(), resolveDns: false);
                if ($error !== null) {
                    $validator->errors()->add('tools.laraowl.server_url', $error);
                }
            }

            $simpleStatsUrl = mb_trim((string) ($tools['simplestats']['api_url'] ?? ''));
            if ($simpleStatsUrl !== '') {
                $error = $guard->validateExternalUrl($simpleStatsUrl, requireHttps: app()->isProduction(), resolveDns: false);
                if ($error !== null) {
                    $validator->errors()->add('tools.simplestats.api_url', $error);
                }
            }

            $alerts = is_array($tools['laralyze']['alerts'] ?? null) ? $tools['laralyze']['alerts'] : [];
            $alertMail = mb_trim((string) ($alerts['mail'] ?? ''));
            if ($alertMail !== '') {
                $mailError = $guard->validateEmailList($alertMail);
                if ($mailError !== null) {
                    $validator->errors()->add('tools.laralyze.alerts.mail', $mailError);
                }
            }

            foreach (['slack_webhook', 'discord_webhook'] as $webhookField) {
                $webhookUrl = mb_trim((string) ($alerts[$webhookField] ?? ''));
                if ($webhookUrl !== '') {
                    $webhookError = $guard->validateExternalUrl($webhookUrl, requireHttps: true, resolveDns: false);
                    if ($webhookError !== null) {
                        $validator->errors()->add("tools.laralyze.alerts.{$webhookField}", $webhookError);
                    }
                }
            }
        });
    }
}
