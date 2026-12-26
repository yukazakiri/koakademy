<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;

it('marks password as provisioned after mobile password reset and mobile password update', function (): void {
    $user = User::factory()->create([
        'role' => UserRole::Student,
        'password' => Hash::make('TempRandom123!'),
    ]);
    $user->markPasswordProvisioned(false);
    $user->save();
    expect($user->fresh()->hasProvisionedPassword())->toBeFalse();

    $token = Password::broker()->createToken($user);

    $this->postJson('/api/v1/auth/reset-password', [
        'token' => $token,
        'email' => $user->email,
        'password' => 'NewSecurePass123!',
        'password_confirmation' => 'NewSecurePass123!',
    ])->assertOk();

    expect($user->fresh()->hasProvisionedPassword())->toBeTrue();

    // Also verify authenticated mobile updatePassword marks provisioned
    $user2 = User::factory()->create([
        'role' => UserRole::Student,
        'password' => Hash::make('OldSecurePass123!'),
    ]);
    $user2->markPasswordProvisioned(false);
    $user2->save();
    $sanctumToken = $user2->createToken('mobile-test')->plainTextToken;

    $this->withHeader('Authorization', 'Bearer '.$sanctumToken)
        ->putJson('/api/v1/auth/password', [
            'current_password' => 'OldSecurePass123!',
            'password' => 'UpdatedSecurePass123!',
            'password_confirmation' => 'UpdatedSecurePass123!',
        ])->assertOk();

    expect($user2->fresh()->hasProvisionedPassword())->toBeTrue();
});
