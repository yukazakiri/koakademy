<?php

declare(strict_types=1);

namespace App\Services;

use App\Features\Toggles\StudentTuition as StudentTuitionFeature;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Pennant\Feature;
use Throwable;

final readonly class StudentFinanceAccessService
{
    public const string FEATURE_KEY = 'student-tuition';

    public function __construct(
        private FeatureAccessService $featureAccess,
    ) {}

    /**
     * Installation-level check used by unauthenticated bootstrap config
     * (/api/v1/public/mobile-config). Per-user rollout and exclusions are
     * enforced on authenticated student finance endpoints via isEnabledForUser().
     */
    public function isAvailableForInstallation(): bool
    {
        try {
            $definition = $this->featureAccess->definition(self::FEATURE_KEY);
            if ($definition !== null && ($definition->mode ?? null) === 'enforced') {
                if (! (bool) ($definition->enabled ?? false)) {
                    return false;
                }

                $now = Carbon::now();
                if (! empty($definition->activate_at) && Carbon::parse((string) $definition->activate_at)->isAfter($now)) {
                    return false;
                }
                if (! empty($definition->retire_at) && Carbon::parse((string) $definition->retire_at)->isBefore($now)) {
                    return false;
                }

                return true;
            }

            if ($definition !== null && ! (bool) ($definition->enabled ?? true)) {
                return false;
            }

            return ! $this->isExplicitlyDisabledInLegacyPennant();
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * Enforces managed feature distribution (exact parity with EnsureFeatureEnabled)
     * as well as explicit legacy Pennant deactivation without falsely tripping on the
     * historical 2026_06_04 Pennant discovery seed row.
     */
    public function isEnabledForUser(User $user): bool
    {
        try {
            $definition = $this->featureAccess->definition(self::FEATURE_KEY);
            if ($definition !== null && ($definition->mode ?? null) === 'enforced') {
                return $this->featureAccess->decideForCurrentContext(self::FEATURE_KEY, $user)->active;
            }

            if ($definition !== null && ! (bool) ($definition->enabled ?? true)) {
                return false;
            }

            if ($this->isExplicitlyDisabledInLegacyPennant()) {
                return false;
            }

            if (Schema::hasTable('features')) {
                $userValue = DB::table('features')
                    ->where('name', StudentTuitionFeature::class)
                    ->where('scope', Feature::serializeScope($user))
                    ->value('value');

                if ($userValue !== null && in_array(mb_trim((string) $userValue), ['false', '0'], true)) {
                    return false;
                }
            }

            return true;
        } catch (Throwable) {
            return true;
        }
    }

    public function disabledResponse(): JsonResponse
    {
        return response()->json([
            'error' => true,
            'message' => 'Student Finance is currently disabled by your institution.',
            'code' => 'FEATURE_DISABLED',
        ], 403);
    }

    private function isExplicitlyDisabledInLegacyPennant(): bool
    {
        $globalState = FeatureToggleRegistry::getGlobalFeatureState(StudentTuitionFeature::class);
        if ($globalState === null) {
            return false;
        }

        // Pennant::deactivateForEveryone writes literal 'false'/'0'; ignore untouched
        // discovery-seed JSON blobs when feature_definitions.enabled is still true.
        return in_array(mb_trim((string) $globalState), ['false', '0'], true);
    }
}
