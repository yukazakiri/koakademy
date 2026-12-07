<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\CredentialRequestStatus;
use App\Enums\CredentialType;
use App\Enums\UserRole;
use App\Models\StudentCredentialRequest;
use App\Models\User;
use App\Services\StudentCredentialRequestService;
use App\Support\Database\SqlDialect;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class AdministratorCredentialRequestController extends Controller
{
    public function __construct(
        private readonly StudentCredentialRequestService $service,
    ) {}

    public function index(Request $request): Response
    {
        $user = $this->authorizeAccess(['ViewAny:Student', 'View:Student']);

        $search = mb_strtolower(mb_trim($request->string('search')->toString()));
        $status = mb_trim($request->string('status')->toString());
        $credentialType = mb_trim($request->string('credential_type')->toString());
        $clearance = mb_trim($request->string('clearance')->toString());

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
            ->when($clearance !== '' && $clearance !== 'all', static function ($builder) use ($clearance): void {
                $builder->where('clearance_status_snapshot', $clearance);
            })
            ->when($search !== '', static function ($builder) use ($search): void {
                $like = '%'.$search.'%';
                $builder->where(static function ($nested) use ($like): void {
                    $nested->whereRaw('lower(reference_number) like ?', [$like])
                        ->orWhereRaw('lower(purpose) like ?', [$like])
                        ->orWhereRaw('lower(coalesce(or_number, \'\')) like ?', [$like])
                        ->orWhereHas('student', static function ($students) use ($like): void {
                            $students->withoutSchoolScope()
                                ->whereRaw(sprintf('%s like ?', SqlDialect::textCast($students, 'student_id')), [$like])
                                ->orWhereRaw('lower(first_name) like ?', [$like])
                                ->orWhereRaw('lower(last_name) like ?', [$like])
                                ->orWhereRaw('lower(coalesce(email, \'\')) like ?', [$like]);
                        });
                });
            })
            ->latest('created_at')
            ->latest('id');

        $currency = $this->service->currencySymbol();
        $requests = $query->paginate(20)->withQueryString();
        $requests->getCollection()->transform(
            fn (StudentCredentialRequest $row): array => $this->service->serializeForAdmin($row, $currency),
        );

        $summary = [
            'total' => StudentCredentialRequest::query()->count(),
            'open' => StudentCredentialRequest::query()->open()->count(),
            'pending' => StudentCredentialRequest::query()->where('status', CredentialRequestStatus::Pending->value)->count(),
            'in_review' => StudentCredentialRequest::query()->where('status', CredentialRequestStatus::InReview->value)->count(),
            'processing' => StudentCredentialRequest::query()->where('status', CredentialRequestStatus::Processing->value)->count(),
            'ready_for_pickup' => StudentCredentialRequest::query()->where('status', CredentialRequestStatus::ReadyForPickup->value)->count(),
            'released' => StudentCredentialRequest::query()->where('status', CredentialRequestStatus::Released->value)->count(),
            'rejected' => StudentCredentialRequest::query()->where('status', CredentialRequestStatus::Rejected->value)->count(),
        ];

        return Inertia::render('administrators/registrar/credential-requests/index', [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'avatar' => $user->avatar,
                'role' => $user->role?->value,
            ],
            'currency' => $currency,
            'requests' => $requests,
            'summary' => $summary,
            'filters' => $request->only(['search', 'status', 'credential_type', 'clearance']),
            'catalog' => array_map(
                static fn (CredentialType $type): array => $type->toCatalogArray(),
                CredentialType::cases(),
            ),
            'statuses' => array_map(
                static fn (CredentialRequestStatus $s): array => [
                    'value' => $s->value,
                    'label' => $s->label(),
                ],
                CredentialRequestStatus::cases(),
            ),
            'staff_statuses' => array_map(
                static fn (string $v): array => [
                    'value' => $v,
                    'label' => CredentialRequestStatus::from($v)->label(),
                ],
                CredentialRequestStatus::staffTransitionValues(),
            ),
        ]);
    }

    public function update(Request $request, StudentCredentialRequest $credentialRequest): RedirectResponse
    {
        $reviewer = $this->authorizeAccess(['Update:Student', 'ViewAny:Student']);

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(CredentialRequestStatus::staffTransitionValues())],
            'fee_amount' => ['nullable', 'numeric', 'min:0', 'max:999999.99'],
            'or_number' => ['nullable', 'string', 'max:100'],
            'expected_release_at' => ['nullable', 'date'],
            'registrar_notes' => ['nullable', 'string', 'max:1500'],
            'pickup_instructions' => ['nullable', 'string', 'max:1500'],
        ]);

        $updated = $this->service->updateByStaff($credentialRequest, $reviewer, $validated);

        return redirect()
            ->back()
            ->with('status', sprintf(
                'Credential request %s updated to %s.',
                $updated->reference_number,
                $updated->status->label(),
            ));
    }

    /**
     * @param  list<string>  $permissions
     */
    private function authorizeAccess(array $permissions): User
    {
        /** @var User|null $user */
        $user = Auth::user();

        $this->abortUnlessUserHasAnyPermission(
            $user,
            $permissions,
            [UserRole::Admin, UserRole::SuperAdmin, UserRole::Registrar, UserRole::AssistantRegistrar],
        );

        /** @var User $user */
        return $user;
    }
}
