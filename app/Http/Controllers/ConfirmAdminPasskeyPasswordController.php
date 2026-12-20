<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class ConfirmAdminPasskeyPasswordController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $user = $request->user('web');

        abort_unless($user instanceof User && $user->canAccessPanel(Filament::getPanel('admin')), 403);

        $request->validate(['password' => ['required', 'string', 'max:4096', 'current_password:web']]);

        $request->session()->passwordConfirmed();

        return response()->noContent();
    }
}
