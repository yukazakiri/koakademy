<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\CredentialRequestStatus;
use App\Enums\CredentialType;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\StudentCredentialRequest;
use App\Models\User;
use App\Services\StudentCredentialRequestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class AdminCredentialRequestApiController extends Controller
{
    public function __construct(
        private readonly StudentCredentialRequestService $service,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $status = mb_trim($request->string('status')->toString());
        $credentialType = mb_trim($request->string('credential_type')->toString());
        $q = mb_trim($request->string('q')->toString());
        $perPage = max(10, min(100, (int) $request->query('per_page', 30)));
        $page = max(1, (int) $request->query('page', 1));

        $query = StudentCredentialRequest::query()
            ->with([
                'student' => static fn ($s) => $s->withoutSchoolScope()->with([
                    'Course' => static fn ($c) => $c->withoutSchoolScope(),
                    'shsStrand',
                ]),
                'reviewer:id,name',
            ])
            ->when($status !== '' && $status !== 'all', static function ($builder) use ($status): void {
                if ($status === 'open') {
                    $builder->whereIn('status', CredentialRequestStatus::openValues());
                } else {
                    $builder->where('status', $status);
                }
            })
            ->when($credentialType !== '' && $credentialType !== 'all', static function ($builder) use ($credentialType): void {
                $builder->where('credential_type', $credentialType);
            })
            ->when($q !== '', static function ($builder) use ($q): void {
                $like = "%{$q}%";
                $builder->where(static function ($nested) use ($like): void {
                    $nested->where('reference_number', 'like', $like)
                        ->orWhere('purpose', 'like', $like)
                        ->orWhere('or_number', 'like', $like)
                        ->orWhereHas('student', static function ($s) use ($like): void {
                            $s->withoutSchoolScope()
                                ->where('first_name', 'like', $like)
                                ->orWhere('last_name', 'like', $like)
                                ->orWhere('student_id', 'like', $like)
                                ->orWhere('email', 'like', $like);
                        });
                });
            })
            ->latest('created_at')
            ->latest('id');

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);
        $currency = $this->service->currencySymbol();
        $serialized = $paginator->getCollection()
            ->map(fn (StudentCredentialRequest $row): array => $this->service->serializeForAdmin($row, $currency))
            ->values()
            ->all();

        return response()->json([
            'data' => [
                'currency' => $currency,
                'summary' => [
                    'total' => StudentCredentialRequest::query()->count(),
                    'open' => StudentCredentialRequest::query()->whereIn('status', CredentialRequestStatus::openValues())->count(),
                    'pending' => StudentCredentialRequest::query()->where('status', CredentialRequestStatus::Pending->value)->count(),
                    'in_review' => StudentCredentialRequest::query()->where('status', CredentialRequestStatus::InReview->value)->count(),
                    'processing' => StudentCredentialRequest::query()->where('status', CredentialRequestStatus::Processing->value)->count(),
                    'ready_for_pickup' => StudentCredentialRequest::query()->where('status', CredentialRequestStatus::ReadyForPickup->value)->count(),
                    'released' => StudentCredentialRequest::query()->where('status', CredentialRequestStatus::Released->value)->count(),
                    'rejected' => StudentCredentialRequest::query()->where('status', CredentialRequestStatus::Rejected->value)->count(),
                ],
                'catalog' => array_map(
                    static fn (CredentialType $type): array => $type->toCatalogArray(),
                    CredentialType::cases(),
                ),
                'requests' => $serialized,
            ],
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'has_more' => $paginator->hasMorePages(),
            ],
        ]);
    }

    public function update(Request $request, StudentCredentialRequest $credentialRequest): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        if (! $admin instanceof User) {
            return $this->forbidden();
        }

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(CredentialRequestStatus::staffTransitionValues())],
            'fee_amount' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'or_number' => ['nullable', 'string', 'max:100'],
            'expected_release_at' => ['nullable', 'date'],
            'registrar_notes' => ['nullable', 'string', 'max:1500'],
            'pickup_instructions' => ['nullable', 'string', 'max:1500'],
        ]);

        $updated = $this->service->updateByStaff($credentialRequest, $admin, $validated);
        $updated->loadMissing([
            'student' => static fn ($s) => $s->withoutSchoolScope()->with([
                'Course' => static fn ($c) => $c->withoutSchoolScope(),
                'shsStrand',
            ]),
            'reviewer:id,name',
        ]);

        return response()->json([
            'message' => sprintf(
                'Credential request %s updated to %s.',
                $updated->reference_number,
                $updated->status->label(),
            ),
            'data' => [
                'request' => $this->service->serializeForAdmin($updated),
            ],
        ]);
    }

    private function requireAdmin(Request $request): ?User
    {
        /** @var User|null $user */
        $user = $request->user();
        if (! $user instanceof User) {
            return null;
        }

        if (in_array($user->role, [
            UserRole::Developer,
            UserRole::Admin,
            UserRole::SuperAdmin,
            UserRole::Registrar,
            UserRole::AssistantRegistrar,
            UserRole::President,
            UserRole::VicePresident,
            UserRole::Dean,
            UserRole::AssociateDean,
            UserRole::DepartmentHead,
            UserRole::ProgramChair,
        ], true)) {
            return $user;
        }

        return null;
    }

    private function forbidden(): JsonResponse
    {
        return response()->json([
            'error' => true,
            'message' => 'Administrator or Registrar access is required.',
            'code' => 'FORBIDDEN',
        ], 403);
    }
}
