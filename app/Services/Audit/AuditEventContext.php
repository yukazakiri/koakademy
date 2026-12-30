<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Models\Classes;
use App\Models\School;
use App\Models\User;
use App\Services\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

final class AuditEventContext
{
    public static function requestId(Request $request): string
    {
        $id = $request->attributes->get('koakademy_audit_request_id');
        if (! is_string($id)) {
            $id = (string) Str::uuid();
            $request->attributes->set('koakademy_audit_request_id', $id);
        }

        return $id;
    }

    public function capture(Activity $activity): void
    {
        $subject = $activity->subject;
        $actor = $activity->causer;
        $request = request();
        $classId = $subject instanceof Classes
            ? $subject->getKey()
            : ($subject instanceof Model ? $subject->getAttribute('class_id') : null);

        $schoolId = $subject instanceof School
            ? $subject->getKey()
            : ($subject instanceof Model ? $subject->getAttribute('school_id') : null);
        if ($schoolId === null && $classId !== null) {
            $schoolId = DB::table('classes')->where('id', $classId)->value('school_id');
        }

        $schoolId ??= app(TenantContext::class)->getCurrentSchoolId();
        // Do not guess tenant ownership from the actor's current membership.
        $activity->setAttribute('school_id', $schoolId);
        $activity->setAttribute('audit_class_id', $classId);

        $isHttp = $request->route() !== null;
        $impersonator = $isHttp && $request->hasSession()
            ? $request->session()->get('impersonator_id')
            : null;

        $activity->setAttribute('request_id', $isHttp ? self::requestId($request) : null);
        $activity->setAttribute('ip_address', $isHttp ? $request->ip() : null);
        $activity->setAttribute('audit_context', json_encode([
            'actor_id' => $activity->causer_id,
            'actor_name' => $actor instanceof User ? $actor->name : null,
            'actor_role' => $actor instanceof User ? $actor->role?->value : null,
            'impersonator_id' => $impersonator,
            'source' => ! $isHttp ? 'system' : ($request->is('api/*') ? 'api' : ($request->is('mcp', 'mcp/*') ? 'mcp' : 'web')),
            'route' => $isHttp ? $request->route()?->getName() : null,
            'method' => $isHttp ? $request->method() : null,
        ], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    public static function read(Activity $activity): array
    {
        $context = $activity->getAttribute('audit_context');

        return is_string($context) ? (json_decode($context, true) ?: []) : (is_array($context) ? $context : []);
    }
}
