<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\Course;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Support\Facades\Config;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\ReadingList;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

beforeEach(function (): void {
    $this->withoutVite();
    Config::set('inertia.testing.ensure_pages_exist', false);

    GeneralSetting::factory()->create([
        'library_module_enabled' => true,
        'is_setup' => true,
    ]);
});

it('manages course reading lists and exposes published reserves with live availability on OPAC', function (): void {
    $school = School::query()->first() ?? School::factory()->create();
    $librarian = User::factory()->create(['role' => UserRole::Librarian, 'school_id' => $school->id]);
    $course = Course::factory()->create(['school_id' => $school->id, 'code' => 'BSCS', 'title' => 'Computer Science']);
    $subject = Subject::factory()->create(['school_id' => $school->id, 'code' => 'CS201', 'title' => 'Data Structures']);
    $book = Book::factory()->create([
        'school_id' => $school->id,
        'title' => 'Introduction to Algorithms',
        'total_copies' => 3,
        'available_copies' => 2,
    ]);

    $created = actingAs($librarian)
        ->postJson(route('administrators.library.reading-lists.store'), [
            'title' => 'CS201 Core Reserves',
            'course_id' => $course->id,
            'subject_id' => $subject->id,
            'academic_term' => '2026-2027 1st Semester',
            'description' => 'Required readings for algorithms and complexity.',
            'is_published' => true,
        ])
        ->assertCreated();

    $listId = (int) $created->json('id');

    actingAs($librarian)
        ->postJson(route('administrators.library.reading-lists.items.store', $listId), [
            'book_id' => $book->id,
            'requirement' => 'required',
            'faculty_notes' => 'Read Chapters 1-3 before Week 2.',
        ])
        ->assertCreated();

    // Unpublished draft list should not appear publicly
    ReadingList::query()->create([
        'title' => 'Internal Draft List',
        'is_published' => false,
    ]);

    get(route('library.reading-lists.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('library/reading-lists/index')
            ->has('lists.data', 1)
            ->where('lists.data.0.id', $listId)
            ->where('lists.data.0.items.0.book_id', $book->id)
            ->where('lists.data.0.items.0.available_copies', 2)
            ->where('lists.data.0.items.0.requirement', 'required'));
});
