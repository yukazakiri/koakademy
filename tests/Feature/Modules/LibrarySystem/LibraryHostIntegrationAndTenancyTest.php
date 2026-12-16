<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\User;
use App\Modules\ModuleAccessService;
use App\Modules\ModuleStateRepository;
use App\Services\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Modules\LibrarySystem\Models\Author;
use Modules\LibrarySystem\Models\Book;
use Modules\LibrarySystem\Models\BorrowRecord;
use Modules\LibrarySystem\Models\Category;

it('disables library feature flags and mobile capability when LibrarySystem module is disabled in module state', function (): void {
    $tempStatuses = storage_path('framework/testing/lib-toggle-'.bin2hex(random_bytes(6)).'.json');
    File::put($tempStatuses, json_encode(['LibrarySystem' => false], JSON_THROW_ON_ERROR));

    try {
        config(['modules.statuses-file' => $tempStatuses]);
        $this->app->forgetInstance(ModuleStateRepository::class);
        $this->app->forgetInstance(ModuleAccessService::class);

        $stateRepo = app(ModuleStateRepository::class);
        $stateRepo->setEnabled('LibrarySystem', false);

        GeneralSetting::firstOrCreateGlobal(['site_name' => 'Test School'])->update([
            'library_module_enabled' => true,
            'is_setup' => true,
        ]);

        $user = User::factory()->create(['role' => UserRole::Admin]);
        $request = Request::create('/administrators/dashboard');
        $request->setUserResolver(static fn (): User => $user);

        $shared = app(HandleInertiaRequests::class)->share($request);

        expect($shared['featureFlags']['libraryModuleAvailable'])->toBeFalse()
            ->and($shared['featureFlags']['library'])->toBeFalse()
            ->and($shared['featureFlags']['enabledRoutes']['library'])->toBeFalse();

        $mobileResponse = $this->getJson('/api/v1/public/mobile-config')->assertSuccessful();
        expect($mobileResponse->json('capabilities'))->not->toContain('module.library');
    } finally {
        File::delete($tempStatuses);
    }
});

it('scopes books, authors, categories, and borrow records to the active school tenant', function (): void {
    $schoolA = School::factory()->create(['name' => 'Campus Alpha']);
    $schoolB = School::factory()->create(['name' => 'Campus Beta']);
    $student = User::factory()->create(['role' => UserRole::Student]);

    $tenant = app(TenantContext::class);
    $tenant->setCurrentSchool($schoolA);

    $authorA = Author::query()->create(['name' => 'Alpha Author']);
    $categoryA = Category::query()->create(['name' => 'Alpha Category']);
    $bookA = Book::query()->create([
        'title' => 'Alpha Handbook',
        'author_id' => $authorA->id,
        'category_id' => $categoryA->id,
        'total_copies' => 2,
        'available_copies' => 2,
        'status' => 'available',
    ]);
    $borrowA = BorrowRecord::query()->create([
        'book_id' => $bookA->id,
        'user_id' => $student->id,
        'borrowed_at' => now(),
        'due_date' => now()->addDays(7),
        'status' => 'borrowed',
    ]);

    expect($authorA->school_id)->toBe($schoolA->id)
        ->and($categoryA->school_id)->toBe($schoolA->id)
        ->and($bookA->school_id)->toBe($schoolA->id)
        ->and($borrowA->school_id)->toBe($schoolA->id)
        ->and(Book::query()->count())->toBe(1)
        ->and(Author::query()->count())->toBe(1)
        ->and(Category::query()->count())->toBe(1)
        ->and(BorrowRecord::query()->count())->toBe(1);

    $tenant->setCurrentSchool($schoolB);

    expect(Book::query()->count())->toBe(0)
        ->and(Author::query()->count())->toBe(0)
        ->and(Category::query()->count())->toBe(0)
        ->and(BorrowRecord::query()->count())->toBe(0);

    $tenant->setCurrentSchool($schoolA);
    expect(Book::query()->count())->toBe(1);
});
