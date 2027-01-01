<?php

declare(strict_types=1);

use Jfcherng\Diff\DiffHelper;
use Overtrue\LaravelVersionable\Version;

it('renders and counts version changes with the patched diff engine', function (): void {
    $old = (new Version)->setDateFormat('Y-m-d H:i:s')->setRawAttributes([
        'id' => 1,
        'created_at' => '2026-01-01 00:00:00',
        'contents' => json_encode(['note' => 'Alpha'], JSON_THROW_ON_ERROR),
    ])->setRelation('versionable', null);
    $new = (new Version)->setDateFormat('Y-m-d H:i:s')->setRawAttributes([
        'id' => 2,
        'created_at' => '2026-01-02 00:00:00',
        'contents' => json_encode(['note' => 'Beta <review>'], JSON_THROW_ON_ERROR),
    ])->setRelation('versionable', null);

    $diff = $new->diff($old);
    $options = ['detailLevel' => 'line'];
    $combined = $diff->toHtml(renderOptions: $options)['note'];
    $sideBySide = $diff->toSideBySideHtml(renderOptions: $options)['note'];

    foreach ([$combined, $sideBySide] as $rendered) {
        expect($rendered)->toContain('Alpha', 'Beta', '&lt;review&gt;')
            ->not->toContain('<review>');
    }

    expect($diff->toArray()['note'])->toBe(['old' => 'Alpha', 'new' => 'Beta <review>'])
        ->and($diff->getStatistics()['inserted'])->toBeGreaterThan(0)
        ->and($diff->getStatistics()['deleted'])->toBeGreaterThan(0);
});

it('preserves surrounding changes when a diff contains malformed UTF-8', function (): void {
    $rendered = DiffHelper::calculate("Before\n\xC3", "After\n\xC3", 'Combined', [], ['detailLevel' => 'line']);

    expect($rendered)->toContain('Before', 'After', "\u{FFFD}");
});
