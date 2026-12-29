<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Models\Faculty;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class UserResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $hasFacultyRecord = false;
        $canAccessAdmin = false;
        if ($this->resource instanceof User) {
            $canAccessAdmin = $this->resource->canAccessAdminPortal();
            $hasFacultyRecord = $this->resource->isFaculty() || $this->resolveHasFacultyProfile($this->resource);
        }

        return [
            'id' => (int) $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role?->value,
            'school_id' => $this->school_id,
            'avatar_url' => $this->getFilamentAvatarUrl(),
            'phone' => $this->phone,
            'address' => $this->address,
            'city' => $this->city,
            'state' => $this->state,
            'country' => $this->country,
            'postal_code' => $this->postal_code,
            'bio' => $this->bio,
            'website' => $this->website,
            'can_switch_to_faculty' => $canAccessAdmin && $hasFacultyRecord,
            'can_switch_to_admin' => $canAccessAdmin && $hasFacultyRecord,
        ];
    }

    private function resolveHasFacultyProfile(User $user): bool
    {
        if (filled($user->email) && Faculty::query()->whereRaw('LOWER(email) = ?', [mb_strtolower(mb_trim((string) $user->email))])->exists()) {
            return true;
        }
        if (filled($user->record_id)) {
            $faculty = Faculty::query()->find($user->record_id);
            if ($faculty instanceof Faculty && (empty($faculty->email) || strcasecmp((string) $faculty->email, (string) $user->email) === 0)) {
                return true;
            }
        }
        if (filled($user->faculty_id_number)) {
            $faculty = Faculty::query()->where('faculty_id_number', $user->faculty_id_number)->first();
            if ($faculty instanceof Faculty && (empty($faculty->email) || strcasecmp((string) $faculty->email, (string) $user->email) === 0)) {
                return true;
            }
        }

        return false;
    }
}
