<?php

declare(strict_types=1);

use App\Livewire\JobProgressModal;
use App\Livewire\PasskeyForm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Exceptions\LivewireReleaseTokenMismatchException;
use Livewire\Features\SupportReleaseTokens\ReleaseToken;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('uses the full Livewire 4 configuration schema with release token and payload guards', function (): void {
    $config = config('livewire');

    expect($config)->toBeArray()
        ->and($config)->not->toHaveKey('layout')
        ->and($config)->not->toHaveKey('lazy_placeholder')
        ->and($config)->toHaveKeys([
            'component_locations',
            'component_namespaces',
            'component_layout',
            'component_placeholder',
            'make_command',
            'class_path',
            'smart_wire_keys',
            'release_token',
            'csp_safe',
            'payload',
        ])
        ->and($config['component_layout'])->toBe('components.layouts.app')
        ->and($config['smart_wire_keys'])->toBeTrue()
        ->and($config['release_token'])->toBeString()->not->toBeEmpty()
        ->and($config['payload'])->toMatchArray([
            'max_size' => 1024 * 1024,
            'max_nesting_depth' => 10,
            'max_calls' => 50,
            'max_components' => 200,
        ]);
});

it('embeds and verifies the configured Livewire 4 release token on component snapshots', function (): void {
    $expected = ReleaseToken::generate(JobProgressModal::class);

    expect($expected)->toContain((string) config('livewire.release_token'));

    $validSnapshot = [
        'memo' => [
            'name' => app('livewire.factory')->resolveComponentName(JobProgressModal::class),
            'release' => $expected,
        ],
    ];

    ReleaseToken::verify($validSnapshot);

    $staleSnapshot = [
        'memo' => [
            'name' => app('livewire.factory')->resolveComponentName(JobProgressModal::class),
            'release' => 'a-stale-release-token-',
        ],
    ];

    expect(fn () => ReleaseToken::verify($staleSnapshot))
        ->toThrow(LivewireReleaseTokenMismatchException::class);
});

it('modernizes JobProgressModal with Livewire 4 computed properties and conditional wire:poll', function (): void {
    Cache::put('assessment_job_progress:job-123', [
        'percentage' => 60,
        'message' => 'Sending assessment email...',
        'failed' => false,
    ], 300);

    $component = Livewire::test(JobProgressModal::class)
        ->assertOk()
        ->assertDontSeeHtml('wire:poll.3s="refreshProgress"')
        ->dispatch('open-progress-modal', jobId: 'job-123')
        ->assertSet('isOpen', true)
        ->assertSet('progress.percentage', 60)
        ->assertSeeHtml('wire:poll.3s="refreshProgress"')
        ->assertDontSeeHtml('@this.call')
        ->assertDontSeeHtml('setInterval');

    expect($component->instance()->progressColor)->toBe('warning')
        ->and($component->instance()->progressIcon)->toBe('heroicon-o-clock');

    Cache::put('assessment_job_progress:job-123', [
        'percentage' => 100,
        'message' => 'Assessment sent successfully.',
        'failed' => false,
    ], 300);

    $component->call('refreshProgress')
        ->assertDispatched('job-completed')
        ->assertDontSeeHtml('wire:poll.3s="refreshProgress"');

    expect($component->instance()->progressColor)->toBe('success')
        ->and($component->instance()->progressIcon)->toBe('heroicon-o-check-circle');
});

it('renders PasskeyForm with Livewire 4 $wire.entangle instead of legacy @entangle', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user);

    Livewire::test(PasskeyForm::class)
        ->assertOk()
        ->assertSeeHtml("\$wire.entangle('name')")
        ->assertDontSeeHtml('@entangle');

    $nativeProfileView = file_get_contents(resource_path('views/vendor/filament-passkeys/livewire/passkeys.blade.php'));
    expect($nativeProfileView)->toContain("@include('livewire.passkey-form')");

    $fieldView = file_get_contents(resource_path('views/filament/forms/components/passkey-field-form.blade.php'));

    expect($fieldView)->toContain("@include('filament.forms.components.passkey-registration-form')")
        ->and($fieldView)->not->toContain('@entangle');
});

it('keeps standalone layout and Blade templates free of obsolete Livewire v2/v3 patterns', function (): void {
    $layout = file_get_contents(resource_path('views/components/layouts/app.blade.php'));
    $manageScopes = file_get_contents(resource_path('views/filament/plugins/pennant-manager/pages/manage-scopes.blade.php'));

    expect($layout)->not->toContain('resources/js/app.js')
        ->and($manageScopes)->toContain('wire:submit="activateScope"')
        ->and($manageScopes)->not->toContain('wire:submit.prevent');
});
