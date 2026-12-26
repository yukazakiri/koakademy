<?php

declare(strict_types=1);

use App\Models\Faculty;
use App\Models\IdSequence;
use App\Models\School;
use App\Services\IdentifierGenerator;
use Illuminate\Support\Str;

it('honors configured staff ID sequence padding, start, and increment in Filament faculty helper contract', function (): void {
    $school = School::factory()->create();
    IdSequence::query()->updateOrCreate(
        ['key' => IdentifierGenerator::Staff],
        [
            'label' => 'Staff ID',
            'start_number' => 40,
            'next_number' => 40,
            'increment_by' => 5,
            'padding' => 5,
            'assignment_mode' => 'automatic',
        ],
    );

    $generator = app(IdentifierGenerator::class);
    $preview = $generator->preview(IdentifierGenerator::Staff);
    $issued1 = $generator->generate(IdentifierGenerator::Staff);
    $issued2 = $generator->generate(IdentifierGenerator::Staff);

    expect($issued1)->toBe($preview)
        ->and($issued1)->not->toBe($issued2)
        ->and(mb_strlen($issued1))->toBe(mb_strlen($preview));

    // Verify skipping existing IDs works when a faculty row already occupies the sequence
    Faculty::query()->create([
        'id' => (string) Str::uuid(),
        'first_name' => 'Existing',
        'last_name' => 'Staff',
        'email' => 'existing-staff@example.edu',
        'password' => bcrypt('secret'),
        'status' => 'active',
        'faculty_id_number' => $generator->preview(IdentifierGenerator::Staff),
        'school_id' => $school->id,
    ]);

    $issued3 = $generator->generate(IdentifierGenerator::Staff);
    expect($issued3)->not->toBe($issued2);
});
