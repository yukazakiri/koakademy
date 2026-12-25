<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Filament\AvatarProviders\LocalAvatarProvider;
use App\Filament\Resources\Students\Schemas\StudentInfolist;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Resources\Users\Schemas\UserInfolist;
use App\Filament\Resources\Users\Tables\UsersTable;
use App\Models\Account;
use App\Models\Faculty;
use App\Models\GeneralSetting;
use App\Models\Student;
use App\Models\User;
use App\Providers\Filament\AdminPanelProvider;
use App\Services\DigitalIdCardService;
use App\Support\LocalAvatar;
use Awcodes\Gravatar\GravatarPlugin;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

function grantUserAdminAccess(User $user): void
{
    GeneralSetting::factory()->create([
        'semester' => 2,
        'school_starting_date' => '2024-08-01',
        'school_ending_date' => '2025-05-31',
        'enable_clearance_check' => true,
    ]);

    foreach (['ViewAny:User', 'View:User'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        $user->givePermissionTo($permission);
    }
}

function decodeSvgDataUri(string $dataUri): string
{
    expect($dataUri)->toStartWith('data:image/svg+xml;base64,');

    $encoded = mb_substr($dataUri, mb_strlen('data:image/svg+xml;base64,'));
    $decoded = base64_decode($encoded, true);

    expect($decoded)->toBeString()->not->toBe('');

    return (string) $decoded;
}

it('defaults gravatar lookups to disabled in config and environment templates', function (): void {
    $servicesConfig = (string) file_get_contents(base_path('config/services.php'));

    expect($servicesConfig)
        ->toMatch("/env\(\s*'GRAVATAR_ENABLED'\s*,\s*false\s*\)/")
        ->toContain('FILTER_VALIDATE_BOOL')
        ->and(config('services.gravatar.enabled'))->toBeFalse()
        ->and((string) file_get_contents(base_path('.env.example')))->toContain('GRAVATAR_ENABLED=false')
        ->and((string) file_get_contents(base_path('.env.production.example')))->toContain('GRAVATAR_ENABLED=false');
});

it('registers LocalAvatarProvider on both admin and portal panels and gates GravatarPlugin', function (): void {
    $adminPanel = Filament::getPanel('admin');
    $portalPanel = Filament::getPanel('portal');

    expect($adminPanel->getDefaultAvatarProvider())->toBe(LocalAvatarProvider::class)
        ->and($portalPanel->getDefaultAvatarProvider())->toBe(LocalAvatarProvider::class)
        ->and($adminPanel->hasPlugin('awcodes/gravatar'))->toBeFalse();

    config(['services.gravatar.enabled' => true]);
    $enabledPanel = (new AdminPanelProvider(app()))->panel(Panel::make());

    expect($enabledPanel->getDefaultAvatarProvider())->toBe(LocalAvatarProvider::class)
        ->and($enabledPanel->hasPlugin('awcodes/gravatar'))->toBeTrue()
        ->and($enabledPanel->getPlugin('awcodes/gravatar'))->toBeInstanceOf(GravatarPlugin::class);
});

it('emits no external avatar URLs across models, digital IDs, and Filament providers when disabled', function (): void {
    config(['services.gravatar.enabled' => false]);

    $user = User::factory()->create([
        'name' => 'Ada Lovelace',
        'email' => 'Ada@School.Example',
        'avatar_url' => null,
    ]);

    $faculty = Faculty::factory()->create([
        'first_name' => 'Grace',
        'last_name' => 'Hopper',
        'email' => 'Grace@School.Example',
        'photo_url' => null,
    ]);

    $account = Account::factory()->active()->create([
        'name' => 'Student Portal User',
        'email' => 'Student@School.Example',
    ]);

    $student = Student::factory()->create([
        'first_name' => 'Alan',
        'last_name' => 'Turing',
        'email' => 'Alan@School.Example',
    ]);

    $digitalIdService = new DigitalIdCardService();
    $facultyCard = $digitalIdService->generateFacultyIdCard($faculty);
    $studentCard = $digitalIdService->generateStudentIdCard($student);

    $provider = new LocalAvatarProvider();
    $userAvatar = $provider->get($user);
    $accountAvatar = $provider->get($account);

    Filament::setCurrentPanel('admin');
    $adminPanelAvatar = Filament::getUserAvatarUrl($user);

    Filament::setCurrentPanel('portal');
    $portalPanelAvatar = Filament::getUserAvatarUrl($account);

    expect($user->getFilamentAvatarUrl())->toBeNull()
        ->and($faculty->getFilamentAvatarUrl())->toBeNull()
        ->and($facultyCard['photo_url'])->toBeNull()
        ->and((string) ($studentCard['photo_url'] ?? ''))->not->toContain('gravatar.com')
        ->and((string) ($studentCard['photo_url'] ?? ''))->not->toContain('ui-avatars.com')
        ->and((string) ($studentCard['photo_url'] ?? ''))->not->toContain('via.placeholder.com')
        ->and($userAvatar)->toStartWith('data:image/svg+xml;base64,')
        ->and($accountAvatar)->toStartWith('data:image/svg+xml;base64,')
        ->and($adminPanelAvatar)->toStartWith('data:image/svg+xml;base64,')
        ->and($portalPanelAvatar)->toStartWith('data:image/svg+xml;base64,');
});

it('renders UsersTable, UserInfolist, and StudentInfolist picture without external avatar URLs when disabled', function (): void {
    config(['services.gravatar.enabled' => false]);

    $admin = User::factory()->create([
        'role' => UserRole::Admin,
        'name' => 'Admin Viewer',
        'email' => 'admin@school.example',
        'avatar_url' => null,
    ]);
    $targetUser = User::factory()->create([
        'name' => 'Target Member',
        'email' => 'target@school.example',
        'avatar_url' => null,
    ]);
    $student = Student::factory()->create([
        'first_name' => 'Maria',
        'last_name' => 'Santos',
    ]);

    grantUserAdminAccess($admin);
    $this->actingAs($admin);
    Filament::setCurrentPanel('admin');

    $listComponent = Livewire::test(ListUsers::class)->assertSuccessful();
    $listHtml = $listComponent->html();

    expect($listHtml)
        ->not->toContain('gravatar.com')
        ->not->toContain('ui-avatars.com')
        ->not->toContain('via.placeholder.com')
        ->toContain('data:image/svg+xml;base64,');

    $tableColumn = UsersTable::configure(Table::make($listComponent->instance()))->getColumn('avatar_url');
    expect($tableColumn)->not->toBeNull();
    $tableColumn->record($targetUser);
    expect($tableColumn->getDefaultImageUrl())->toStartWith('data:image/svg+xml;base64,');

    $viewComponent = Livewire::test(ViewUser::class, ['record' => $targetUser->getRouteKey()])
        ->assertSuccessful();
    $viewHtml = $viewComponent->html();

    expect($viewHtml)
        ->not->toContain('gravatar.com')
        ->not->toContain('ui-avatars.com')
        ->not->toContain('via.placeholder.com')
        ->toContain('data:image/svg+xml;base64,');

    $userSchema = UserInfolist::configure(Schema::make($viewComponent->instance())->record($targetUser));
    $userAvatarEntry = $userSchema->getFlatComponents()['avatar_url'] ?? null;
    expect($userAvatarEntry)->not->toBeNull();
    expect($userAvatarEntry->getDefaultImageUrl())->toStartWith('data:image/svg+xml;base64,');

    $studentSchema = StudentInfolist::configure(Schema::make($viewComponent->instance())->record($student));
    $studentPictureEntry = $studentSchema->getFlatComponents()['DocumentLocation.picture_1x1'] ?? null;
    expect($studentPictureEntry)->not->toBeNull();
    $studentPlaceholder = $studentPictureEntry->getDefaultImageUrl();
    expect($studentPlaceholder)->toStartWith('data:image/svg+xml;base64,')
        ->and(decodeSvgDataUri((string) $studentPlaceholder))->toContain('>MS</text>');
});

it('serves the admin dashboard without emitting gravatar or ui-avatars URLs when disabled', function (): void {
    config(['services.gravatar.enabled' => false]);

    $admin = User::factory()->create([
        'role' => UserRole::Admin,
        'email' => 'panel-admin@school.example',
        'avatar_url' => null,
    ]);
    grantUserAdminAccess($admin);

    $adminResponse = $this->actingAs($admin)->get('/admin');
    $adminResponse->assertOk();
    expect($adminResponse->getContent())
        ->not->toContain('gravatar.com')
        ->not->toContain('ui-avatars.com')
        ->not->toContain('via.placeholder.com')
        ->toContain('data:image/svg+xml;base64,');
});

it('renders the portal panel user avatar without emitting gravatar or ui-avatars URLs when disabled', function (): void {
    config(['services.gravatar.enabled' => false]);

    $account = Account::factory()->active()->create([
        'name' => 'Portal Account',
        'email' => 'panel-portal@school.example',
    ]);

    Filament::setCurrentPanel('portal');

    $html = Blade::render('<x-filament-panels::avatar.user :user="$account" />', [
        'account' => $account,
    ]);

    expect($html)
        ->not->toContain('gravatar.com')
        ->not->toContain('ui-avatars.com')
        ->not->toContain('via.placeholder.com')
        ->toContain('data:image/svg+xml;base64,');
});

it('never hashes blank or whitespace emails even when gravatar is enabled', function (?string $email): void {
    config(['services.gravatar.enabled' => true]);

    $emptyHash = md5('');
    $user = User::factory()->make(['email' => $email, 'avatar_url' => null]);
    $faculty = Faculty::factory()->make(['email' => $email, 'photo_url' => null]);
    $provider = new LocalAvatarProvider();

    expect(LocalAvatar::gravatarUrl($email))->toBeNull()
        ->and($user->getFilamentAvatarUrl())->toBeNull()
        ->and($faculty->getFilamentAvatarUrl())->toBeNull()
        ->and($provider->get($user))->toStartWith('data:image/svg+xml;base64,')
        ->and($provider->get($user))->not->toContain($emptyHash);
})->with([null, '', '   ']);

it('does not link an unrelated blank-email user avatar onto a blank-email faculty record', function (): void {
    config(['services.gravatar.enabled' => false]);

    User::factory()->create([
        'email' => '',
        'avatar_url' => 'https://cdn.school.example/wrong-avatar.png',
    ]);

    $faculty = Faculty::factory()->make([
        'email' => '   ',
        'photo_url' => null,
    ]);

    expect($faculty->getFilamentAvatarUrl())->toBeNull();
});

it('fails closed for falsy or invalid gravatar toggle values', function (mixed $value): void {
    config(['services.gravatar.enabled' => $value]);

    $user = User::factory()->make([
        'email' => 'user@school.example',
        'avatar_url' => null,
    ]);

    expect(LocalAvatar::gravatarEnabled())->toBeFalse()
        ->and(LocalAvatar::gravatarUrl('user@school.example'))->toBeNull()
        ->and($user->getFilamentAvatarUrl())->toBeNull();

    if ($value === 'false') {
        $panel = (new AdminPanelProvider(app()))->panel(Panel::make());

        expect($panel->hasPlugin('awcodes/gravatar'))->toBeFalse();
    }
})->with([
    'bool false' => [false],
    'null' => [null],
    'int 0' => [0],
    'string 0' => ['0'],
    'empty string' => [''],
    'whitespace string' => ['   '],
    'string false' => ['false'],
    'uppercase FALSE' => ['FALSE'],
    'string off' => ['off'],
    'string no' => ['no'],
    'invalid string' => ['invalid'],
    'array false' => [['false']],
]);

it('enables gravatar lookups for explicit truthy toggle values', function (mixed $value): void {
    config(['services.gravatar.enabled' => $value]);

    expect(LocalAvatar::gravatarEnabled())->toBeTrue()
        ->and(LocalAvatar::gravatarUrl('user@school.example'))->toStartWith('https://www.gravatar.com/avatar/');
})->with([
    'bool true' => [true],
    'int 1' => [1],
    'string 1' => ['1'],
    'string true' => ['true'],
    'string yes' => ['yes'],
    'string on' => ['on'],
]);

it('does not attach an unrelated user avatar onto a blank, whitespace, or null email faculty ID card', function (?string $email): void {
    config(['services.gravatar.enabled' => false]);

    User::factory()->create([
        'email' => $email ?? '',
        'avatar_url' => 'https://cdn.school.example/wrong-avatar.png',
    ]);

    $faculty = Faculty::factory()->make([
        'id' => 999,
        'faculty_id_number' => 'F-BLANK-999',
        'email' => $email,
        'photo_url' => null,
    ]);

    $userLookupQueries = [];
    DB::listen(static function ($query) use (&$userLookupQueries): void {
        if (str_contains($query->sql, '"users"')) {
            $userLookupQueries[] = $query->sql;
        }
    });

    $card = (new DigitalIdCardService())->generateFacultyIdCard($faculty);

    expect($faculty->getFilamentAvatarUrl())->toBeNull()
        ->and($card['photo_url'])->toBeNull()
        ->and($userLookupQueries)->toBeEmpty();
})->with([
    'empty' => [''],
    'whitespace' => ['   '],
    'null' => [null],
]);

it('does not match unrelated blank, whitespace, or null email records in generateIdCardForUser', function (?string $email): void {
    config(['services.gravatar.enabled' => false]);

    Student::factory()->create([
        'email' => $email,
        'user_id' => null,
    ]);

    Faculty::factory()->create([
        'email' => $email ?? '',
    ]);

    $user = User::factory()->create([
        'email' => $email ?? 'null-email-holder@school.example',
        'avatar_url' => null,
    ]);
    if ($email === null) {
        $user->email = null;
    }

    $facultyLookupQueries = [];
    DB::listen(static function ($query) use (&$facultyLookupQueries): void {
        if (str_contains($query->sql, '"faculty"')) {
            $facultyLookupQueries[] = $query->sql;
        }
    });

    $service = new DigitalIdCardService();

    expect($service->generateIdCardForUser($user))->toBeNull()
        ->and($facultyLookupQueries)->toBeEmpty();

    $linkedStudent = Student::factory()->create([
        'email' => 'linked-student@school.example',
        'user_id' => $user->id,
    ]);

    $card = $service->generateIdCardForUser($user);

    expect($card)->not->toBeNull()
        ->and($card['card_data']['record_id'])->toBe($linkedStudent->id);
})->with([
    'empty' => [''],
    'whitespace' => ['   '],
    'null' => [null],
]);

it('extracts Unicode-safe initials and builds well-formed escaped SVG data URIs', function (?string $name, string $expectedInitials): void {
    expect(LocalAvatar::initials($name))->toBe($expectedInitials);

    $svg = decodeSvgDataUri(LocalAvatar::dataUri($name));

    $dom = new DOMDocument();
    expect($dom->loadXML($svg))->toBeTrue()
        ->and($svg)->toContain('>'.$expectedInitials.'</text>')
        ->and($svg)->not->toContain('<script')
        ->and($svg)->not->toContain('alert(1)')
        ->and($svg)->not->toContain('onerror=')
        ->and($svg)->not->toContain('gravatar.com')
        ->and($svg)->not->toContain('ui-avatars.com')
        ->and($svg)->not->toContain('via.placeholder.com');
})->with([
    'null' => [null, '?'],
    'empty' => ['', '?'],
    'whitespace' => ['   ', '?'],
    'na sentinel' => ['N/A', '?'],
    'comma only' => [',', '?'],
    'punctuation only' => ['--- !!!', '?'],
    'single word' => ['Ada', 'A'],
    'two words' => ['Ada Lovelace', 'AL'],
    'comma last first middle' => ['Doe, Jane Marie', 'JD'],
    'comma last only' => ['Doe, ', 'D'],
    'comma first only' => [', Jane', 'J'],
    'bracketed prefix' => ['[SYSTEM] Admin', 'SA'],
    'accented unicode' => ['José Álvarez', 'JÁ'],
    'cjk unicode' => ['山田 太郎', '山太'],
    'script payload' => ['<script>alert(1)</script>', 'S'],
    'event handler payload' => ['<img src=x onerror=alert(1)>', 'IO'],
]);

it('emits normalized Gravatar URLs consistently when explicitly opted in', function (): void {
    config(['services.gravatar.enabled' => true]);

    $email = '  Jane.Doe@School.Example  ';
    $expectedHash = md5('jane.doe@school.example');
    $expectedModelUrl = "https://www.gravatar.com/avatar/{$expectedHash}?d=mp&r=g&s=250";
    $expectedProviderUrl = "https://www.gravatar.com/avatar/{$expectedHash}?d=initials&r=g&s=200";

    $admin = User::factory()->create([
        'role' => UserRole::Admin,
        'email' => 'viewer@school.example',
        'avatar_url' => null,
    ]);
    $user = User::factory()->create([
        'name' => 'Jane Doe',
        'email' => $email,
        'avatar_url' => null,
    ]);
    $faculty = Faculty::factory()->create([
        'first_name' => 'Jane',
        'last_name' => 'Doe',
        'email' => $email,
        'photo_url' => null,
    ]);
    $account = Account::factory()->active()->create([
        'name' => 'Jane Doe',
        'email' => $email,
    ]);

    grantUserAdminAccess($admin);
    $this->actingAs($admin);
    Filament::setCurrentPanel('admin');

    $provider = new LocalAvatarProvider();
    $digitalIdCard = (new DigitalIdCardService())->generateFacultyIdCard($faculty);

    expect($user->getFilamentAvatarUrl())->toBe($expectedModelUrl)
        ->and($faculty->getFilamentAvatarUrl())->toBe($expectedModelUrl)
        ->and($digitalIdCard['photo_url'])->toBe($expectedModelUrl)
        ->and($provider->get($user))->toBe($expectedProviderUrl)
        ->and($provider->get($account))->toBe($expectedProviderUrl)
        ->and(Filament::getUserAvatarUrl($user))->toBe($expectedModelUrl);

    Filament::setCurrentPanel('portal');
    expect(Filament::getUserAvatarUrl($account))->toBe($expectedProviderUrl);

    Filament::setCurrentPanel('admin');
    $listHtml = Livewire::test(ListUsers::class)->assertSuccessful()->html();
    $viewHtml = Livewire::test(ViewUser::class, ['record' => $user->getRouteKey()])
        ->assertSuccessful()
        ->html();

    $escapedModelUrl = htmlspecialchars($expectedModelUrl, ENT_QUOTES | ENT_HTML5, 'UTF-8');

    expect($listHtml)->toContain($escapedModelUrl)
        ->and($viewHtml)->toContain($escapedModelUrl);
});

it('preserves explicit and uploaded photos whether gravatar is disabled or enabled', function (bool $enabled): void {
    config(['services.gravatar.enabled' => $enabled]);
    Storage::fake('public');

    $localUser = User::factory()->create([
        'email' => 'local-user@school.example',
        'avatar_url' => 'avatars/local-user.png',
    ]);
    $externalUser = User::factory()->create([
        'email' => 'external-user@school.example',
        'avatar_url' => 'https://cdn.school.example/avatars/u.jpg',
    ]);
    $facultyWithPhoto = Faculty::factory()->create([
        'email' => 'faculty-photo@school.example',
        'photo_url' => 'https://cdn.school.example/faculty/photo.jpg',
    ]);
    $facultyWithLinkedUserPhoto = Faculty::factory()->create([
        'email' => $localUser->email,
        'photo_url' => null,
    ]);

    $service = new DigitalIdCardService();

    expect($localUser->getFilamentAvatarUrl())->toBe(Storage::url('avatars/local-user.png'))
        ->and($externalUser->getFilamentAvatarUrl())->toBe('https://cdn.school.example/avatars/u.jpg')
        ->and($facultyWithPhoto->getFilamentAvatarUrl())->toBe('https://cdn.school.example/faculty/photo.jpg')
        ->and($facultyWithLinkedUserPhoto->getFilamentAvatarUrl())->toBe(Storage::url('avatars/local-user.png'))
        ->and($service->generateFacultyIdCard($facultyWithPhoto)['photo_url'])->toBe('https://cdn.school.example/faculty/photo.jpg')
        ->and($service->generateFacultyIdCard($facultyWithLinkedUserPhoto)['photo_url'])->toBe(Storage::url('avatars/local-user.png'));
})->with([false, true]);
