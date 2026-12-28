<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Models\GeneralSetting;
use App\Models\StudentEnrollment;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

/**
 * Manages institution-configured payment methods for recording settlements.
 * Does not imply payment-gateway integration; stable identifiers are preserved
 * even when methods are renamed or disabled so historical records remain readable.
 */
final readonly class PaymentMethodSettingsService
{
    private const string CONFIG_KEY = 'payment_methods';

    /**
     * @return list<array{value: string, label: string, enabled: bool, is_cash: bool, requires_reference: bool}>
     */
    public function all(): array
    {
        $configured = GeneralSetting::query()->first()?->more_configs[self::CONFIG_KEY] ?? null;
        if (! is_array($configured) || $configured === []) {
            return $this->defaults();
        }

        $methods = [];
        $seen = [];
        foreach ($configured as $item) {
            if (! is_array($item)) {
                continue;
            }
            $value = mb_trim((string) ($item['value'] ?? ''));
            if ($value === '' || isset($seen[$value])) {
                continue;
            }
            $seen[$value] = true;
            $label = mb_trim((string) ($item['label'] ?? ''));
            $isCash = (bool) ($item['is_cash'] ?? ($value === PaymentMethod::Cash->value));

            $methods[] = [
                'value' => mb_substr($value, 0, 64),
                'label' => mb_substr($label !== '' ? $label : $value, 0, 80),
                'enabled' => (bool) ($item['enabled'] ?? true),
                'is_cash' => $isCash,
                'requires_reference' => (bool) ($item['requires_reference'] ?? ! $isCash),
            ];
        }

        return $methods !== [] ? $methods : $this->defaults();
    }

    /**
     * @return list<array{value: string, label: string, enabled: bool, is_cash: bool, requires_reference: bool}>
     */
    public function enabled(): array
    {
        return array_values(array_filter($this->all(), static fn (array $method): bool => $method['enabled']));
    }

    /**
     * @return list<array{value: string, label: string, is_cash: bool, requires_reference: bool}>
     */
    public function options(): array
    {
        return array_map(
            static fn (array $method): array => [
                'value' => $method['value'],
                'label' => $method['label'],
                'is_cash' => $method['is_cash'],
                'requires_reference' => $method['requires_reference'],
            ],
            $this->enabled(),
        );
    }

    /**
     * Options for new enrollment payments. An empty policy allowlist means that
     * any currently enabled institution method may be used.
     *
     * @return list<array{value: string, label: string, is_cash: bool, requires_reference: bool}>
     */
    public function enrollmentOptions(StudentEnrollment $enrollment): array
    {
        $options = $this->options();
        if ($enrollment->workflow_runtime !== StudentEnrollment::WorkflowRuntimePolicyV1) {
            return $options;
        }

        $enrollment->loadMissing('policySnapshot');
        $allowed = data_get($enrollment->policySnapshot?->configuration, 'billing.allowed_payment_methods', []);

        return is_array($allowed) && $allowed !== []
            ? array_values(array_filter($options, static fn (array $method): bool => in_array($method['value'], $allowed, true)))
            : $options;
    }

    /**
     * @return list<string>
     */
    public function enabledValues(): array
    {
        return array_column($this->enabled(), 'value');
    }

    public function isEnabled(string $value): bool
    {
        return in_array(mb_trim($value), $this->enabledValues(), true);
    }

    /**
     * Resolve exact configured values before legacy built-in spellings. Never turn an
     * unsupported method into cash or bypass the disabled state of a configured method.
     */
    public function resolveEnabledValue(string $value): ?string
    {
        $value = mb_trim($value);
        foreach ($this->all() as $method) {
            if ($method['value'] === $value) {
                return $method['enabled'] ? $value : null;
            }
        }

        $alias = mb_strtolower(str_replace(['_', '-'], ' ', $value));
        $canonical = match ($alias) {
            'cash' => PaymentMethod::Cash->value,
            'check', 'cheque' => PaymentMethod::Check->value,
            'gcash' => PaymentMethod::GCash->value,
            'maya', 'paymaya' => PaymentMethod::Maya->value,
            'bank transfer', 'banktransfer' => PaymentMethod::BankTransfer->value,
            'credit card', 'creditcard', 'card' => PaymentMethod::CreditCard->value,
            'debit card', 'debitcard' => PaymentMethod::DebitCard->value,
            'online payment', 'onlinepayment', 'online' => PaymentMethod::OnlinePayment->value,
            default => null,
        };

        return $canonical !== null && $this->isEnabled($canonical) ? $canonical : null;
    }

    public function requiresReference(string $value): bool
    {
        foreach ($this->all() as $method) {
            if ($method['value'] === $value) {
                return $method['requires_reference'];
            }
        }

        return false;
    }

    /**
     * A provider reference or invoice identifier occupies the existing transaction
     * invoice-number field. Do not invent a reference or accept whitespace as one.
     */
    public function referenceError(string $value, mixed $reference): ?string
    {
        if ($reference !== null && ! is_string($reference) && ! is_int($reference)) {
            return 'Payment reference must be text.';
        }

        $reference = mb_trim((string) $reference);
        if (mb_strlen($reference) > 255) {
            return 'Payment reference must not exceed 255 characters.';
        }

        if ($this->requiresReference($value) && $reference === '') {
            return 'A payment reference is required for the selected payment method.';
        }

        return null;
    }

    public function isCash(string $value): bool
    {
        $needle = mb_trim($value);
        foreach ($this->all() as $method) {
            if ($method['value'] === $needle) {
                return $method['is_cash'];
            }
        }

        return $needle === PaymentMethod::Cash->value;
    }

    public function labelFor(string $value): string
    {
        $needle = mb_trim($value);
        foreach ($this->all() as $method) {
            if ($method['value'] === $needle) {
                return $method['label'];
            }
        }

        return PaymentMethod::tryFrom($needle)?->label() ?? $needle;
    }

    public function validationRule(): In
    {
        return Rule::in($this->enabledValues());
    }

    /**
     * @param  list<array{value: string, label?: string, enabled?: bool, is_cash?: bool, requires_reference?: bool}>  $methods
     */
    public function update(array $methods): void
    {
        $normalized = [];
        $seen = [];

        foreach ($methods as $item) {
            $value = mb_trim((string) ($item['value'] ?? ''));
            if ($value === '' || isset($seen[$value])) {
                continue;
            }
            $seen[$value] = true;
            $label = mb_trim((string) ($item['label'] ?? ''));
            $isCash = (bool) ($item['is_cash'] ?? ($value === PaymentMethod::Cash->value));
            $normalized[] = [
                'value' => mb_substr($value, 0, 64),
                'label' => mb_substr($label !== '' ? $label : $value, 0, 80),
                'enabled' => (bool) ($item['enabled'] ?? true),
                'is_cash' => $isCash,
                'requires_reference' => (bool) ($item['requires_reference'] ?? ! $isCash),
            ];
        }

        $settings = GeneralSetting::firstOrCreateGlobal();
        $moreConfigs = is_array($settings->more_configs) ? $settings->more_configs : [];
        $moreConfigs[self::CONFIG_KEY] = $normalized;
        $settings->update(['more_configs' => $moreConfigs]);
    }

    /**
     * @return list<array{value: string, label: string, enabled: bool, is_cash: bool, requires_reference: bool}>
     */
    private function defaults(): array
    {
        return array_map(
            static fn (PaymentMethod $method): array => [
                'value' => $method->value,
                'label' => $method->label(),
                'enabled' => true,
                'is_cash' => $method === PaymentMethod::Cash,
                'requires_reference' => $method !== PaymentMethod::Cash,
            ],
            PaymentMethod::cases(),
        );
    }
}
