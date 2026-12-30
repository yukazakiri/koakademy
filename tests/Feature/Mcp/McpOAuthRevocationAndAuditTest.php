<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Http\Middleware\AuditMcpRequests;
use App\Models\GeneralSetting;
use App\Models\McpAuditLog;
use App\Models\School;
use App\Models\User;
use App\Services\GeneralSettingsService;
use App\Services\UserSystemRoleService;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Models\Permission;

beforeEach(function (): void {
    config(['activitylog.enabled' => false, 'api.mcp.enabled' => true, 'api.mcp.write_enabled' => true]);
    $this->withoutVite();

    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $privateKey);
    config([
        'passport.private_key' => $privateKey,
        'passport.public_key' => openssl_pkey_get_details($key)['key'],
    ]);

    GeneralSetting::create([
        'school_starting_date' => now()->startOfYear(),
        'school_ending_date' => now()->startOfYear()->addYear(),
        'semester' => 1,
        'site_name' => 'OAuth Audit School',
    ]);
});

function issueOAuthTokenForAuditTest($test, User $user, bool $allowWrite = false): array
{
    $reg = $test->postJson('/oauth/register', [
        'client_name' => 'Audit Client',
        'redirect_uris' => ['http://127.0.0.1:52999/callback'],
    ])->assertCreated();

    $clientId = $reg->json('client_id');
    $verifier = str_repeat('c', 64);
    $query = http_build_query([
        'client_id' => $clientId,
        'redirect_uri' => 'http://127.0.0.1:52999/callback',
        'response_type' => 'code',
        'scope' => 'mcp:use',
        'code_challenge' => mb_rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
    ]);

    $test->actingAs($user)->get('/oauth/authorize?'.$query)->assertOk();
    $payload = ['client_id' => $clientId, 'auth_token' => session('authToken')];
    if ($allowWrite) {
        $payload['allow_write'] = '1';
    }

    $auth = $test->post('/oauth/authorize', $payload)->assertRedirect();
    parse_str((string) parse_url((string) $auth->headers->get('Location'), PHP_URL_QUERY), $cb);

    $tokens = $test->post('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $clientId,
        'redirect_uri' => 'http://127.0.0.1:52999/callback',
        'code_verifier' => $verifier,
        'code' => $cb['code'],
    ])->assertOk()->json();

    Auth::forgetGuards();
    Auth::shouldUse('web');

    return ['client_id' => $clientId, ...$tokens];
}

it('records redacted MCP audit logs for every /mcp/koakademy call', function (): void {
    $school = School::factory()->create();
    $admin = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    Permission::firstOrCreate(['name' => 'ViewAny:Student', 'guard_name' => 'web']);
    $admin->givePermissionTo('ViewAny:Student');
    $token = $admin->createToken('Audit Key', ['mcp:read'])->plainTextToken;

    $this->withToken($token)->postJson('/mcp/koakademy', [
        'jsonrpc' => '2.0',
        'id' => 10,
        'method' => 'tools/call',
        'params' => [
            'name' => 'get-my-context-tool',
            'arguments' => [
                'email' => 'sensitive@example.com',
                'password' => 'super-secret-pass',
                'safe_flag' => true,
            ],
        ],
    ])->assertOk();

    $log = McpAuditLog::query()->latest('id')->first();
    expect($log)->not->toBeNull()
        ->and($log->user_id)->toBe($admin->id)
        ->and($log->rpc_method)->toBe('tools/call')
        ->and($log->request_id)->not->toBeNull()
        ->and($log->tool_name)->toBe('get-my-context-tool')
        ->and($log->status)->toBe('ok')
        ->and($log->http_status)->toBe(200)
        ->and($log->auth_guard)->toBe('sanctum')
        ->and($log->arguments_redacted['email'] ?? null)->toBe('[REDACTED]')
        ->and($log->arguments_redacted['password'] ?? null)->toBe('[REDACTED]')
        ->and($log->arguments_redacted['safe_flag'] ?? null)->toBeTrue();

    // Direct unit check on recursive redaction
    $redacted = AuditMcpRequests::redactArguments([
        'nested' => ['birth_date' => '2001-01-01', 'lrn' => '123456789012', 'token' => 'abc'],
        'count' => 5,
    ]);
    expect($redacted['nested']['birth_date'])->toBe('[REDACTED]')
        ->and($redacted['nested']['lrn'])->toBe('[REDACTED]')
        ->and($redacted['nested']['token'])->toBe('[REDACTED]')
        ->and($redacted['count'])->toBe(5);
});

it('revokes OAuth tokens immediately on role change and refuses OAuth registration when MCP is disabled', function (): void {
    $school = School::factory()->create();
    $user = User::factory()->create(['role' => UserRole::Admin, 'school_id' => $school->id]);
    $tokens = issueOAuthTokenForAuditTest($this, $user, allowWrite: true);

    $this->withToken($tokens['access_token'])->postJson('/mcp/koakademy', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'get-my-context-tool', 'arguments' => []],
    ])->assertOk();

    // Role downgrade immediately invalidates OAuth access AND refresh tokens
    app(UserSystemRoleService::class)->assign($user, UserRole::Student);
    Auth::forgetGuards();
    Auth::shouldUse('web');

    $this->withToken($tokens['access_token'])->postJson('/mcp/koakademy', [
        'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
        'params' => ['name' => 'get-my-context-tool', 'arguments' => []],
    ])->assertUnauthorized();

    $this->post('/oauth/token', [
        'grant_type' => 'refresh_token',
        'client_id' => $tokens['client_id'],
        'refresh_token' => $tokens['refresh_token'],
    ])->assertBadRequest();

    // Disabling MCP blocks OAuth client registration
    app(GeneralSettingsService::class)->updateApiManagementConfig(['mcp_enabled' => false]);
    $this->postJson('/oauth/register', [
        'client_name' => 'Blocked Client',
        'redirect_uris' => ['http://127.0.0.1:52999/callback'],
    ])->assertNotFound();
});
