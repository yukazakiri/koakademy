<?php

declare(strict_types=1);

namespace App\Services\Audit;

use App\Models\ClassAttendanceRecord;
use App\Models\ClassComment;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\ClassPostSubmission;
use App\Models\ClassPostSubmissionAttempt;
use App\Models\School;
use App\Models\Student;
use App\Models\StudentClearance;
use App\Models\User;
use App\Services\TenantContext;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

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

    /** Attribution for trusted in-process AI tools; never grants authorization. */
    public static function withAiTool(string $tool, Closure $action): mixed
    {
        $attributes = request()->attributes;
        $previous = $attributes->get('koakademy_ai_audit_tool');
        try {
            $attributes->set('koakademy_ai_audit_tool', $tool);

            return $action();
        } finally {
            if ($previous === null) {
                $attributes->remove('koakademy_ai_audit_tool');
            } else {
                $attributes->set('koakademy_ai_audit_tool', $previous);
            }
        }
    }

    /** @return array<string, mixed> */
    public static function read(Activity $activity): array
    {
        $context = $activity->getAttribute('audit_context');

        return is_string($context) ? (json_decode($context, true) ?: []) : (is_array($context) ? $context : []);
    }

    public function capture(Activity $activity): void
    {
        $subject = $activity->subject;
        $actor = $activity->causer;
        $request = request();
        $mcpActor = $request->attributes->get('koakademy_mcp_audit_actor');
        $aiTool = $request->attributes->get('koakademy_ai_audit_tool');
        $job = app(AuditJobContext::class);
        if ($job->jobId() !== null) {
            $actor = $job->actor();
            if ($actor instanceof User) {
                $activity->causer()->associate($actor);
            } else {
                $activity->causer()->dissociate();
            }
        } elseif ($actor === null && $mcpActor instanceof User) {
            $activity->causer()->associate($mcpActor);
            $actor = $mcpActor;
        }
        $classId = $subject instanceof Classes
            ? $subject->getKey()
            : ($subject instanceof Model ? $subject->getAttribute('class_id') : null);

        if ($classId === null && $subject instanceof Model) {
            $postId = $subject->getAttribute('class_post_id');
            if ($postId === null && $subject instanceof ClassPostSubmissionAttempt) {
                $postId = DB::table('class_post_submissions')->where('id', $subject->getAttribute('submission_id'))->value('class_post_id');
            }
            if ($postId !== null) {
                $classId = DB::table('class_posts')->where('id', $postId)->value('class_id');
            }
        }

        $schoolId = $subject instanceof School
            ? $subject->getKey()
            : ($subject instanceof Model ? $subject->getAttribute('school_id') : null);
        if ($schoolId === null && $classId !== null) {
            $schoolId = DB::table('classes')->where('id', $classId)->value('school_id');
        }

        if ($subject instanceof StudentClearance) {
            // A clearance has no school_id of its own. Capture its student's
            // persisted ownership rather than using the investigator's tenant.
            $schoolId = DB::table('students')->where('id', $subject->student_id)->value('school_id');
        } elseif ($activity->log_name === 'security-request') {
            // Only the verified tenant middleware can establish ownership of a
            // rejected request, never an untrusted header or stale tenant state.
            $schoolId = $request->attributes->get('koakademy_security_school_id');
        } elseif ($activity->log_name === 'audit-access') {
            // Investigation events use the independently authorized query scope.
            $schoolId = $activity->properties?->get('scope_school_id');
        } elseif ($subject instanceof Role || $subject instanceof Permission) {
            $schoolId = null; // Role/permission definitions are instance-wide.
        } else {
            $schoolId ??= app(TenantContext::class)->getCurrentSchoolId();
        }
        // The legacy morph ID column is numeric, while faculty IDs are UUIDs.
        // Preserve the typed subject key without truncation or schema-wide casts.
        $subjectKey = $subject instanceof Model ? $subject->getKey() : $activity->getAttribute('subject_id');
        $activity->setAttribute('audit_subject_key', $subjectKey !== null ? (string) $subjectKey : null);
        if ($subjectKey !== null && ! ctype_digit((string) $subjectKey)) {
            $activity->setAttribute('subject_id', null);
        }

        if ($subject instanceof StudentClearance) {
            $changes = AuditChanges::forDisplay($activity);
            foreach (['old', 'attributes'] as $side) {
                if (isset($changes[$side]) && array_key_exists('remarks', $changes[$side])) {
                    $changes[$side]['remarks'] = '[REDACTED]';
                }
            }
            $activity->attribute_changes = collect($changes);
        } elseif ($subject instanceof Student
            || $subject instanceof ClassPost
            || $subject instanceof ClassPostSubmission
            || $subject instanceof ClassPostSubmissionAttempt
            || $subject instanceof ClassComment
            || $subject instanceof ClassAttendanceRecord) {
            $activity->attribute_changes = collect(AuditChanges::forDisplay($activity));
        }
        // Do not guess tenant ownership from the actor's current membership.
        $activity->setAttribute('school_id', $schoolId);
        $activity->setAttribute('audit_class_id', $classId);

        $isHttp = $request->route() !== null || $activity->log_name === 'security-request';
        $impersonator = $isHttp && $request->hasSession()
            ? $request->session()->get('impersonator_id')
            : null;

        $activity->setAttribute('audit_request_id', $isHttp || $mcpActor instanceof User || is_string($aiTool) ? self::requestId($request) : null);
        $activity->setAttribute('audit_ip_address', $isHttp ? $request->ip() : null);
        $activity->setAttribute('audit_context', json_encode([
            'actor_id' => $job->jobId() !== null ? $job->actorId() : $activity->causer_id,
            'student_id' => $subject instanceof StudentClearance ? $subject->student_id : ($subject instanceof Student ? $subject->id : null),
            'job_id' => $job->jobId(),
            'actor_name' => $actor instanceof User ? $actor->name : null,
            'actor_role' => $actor instanceof User ? $actor->role?->value : null,
            'impersonator_id' => $impersonator,
            'source' => match (true) {
                $job->jobId() !== null => 'job',
                is_string($aiTool) => 'ai',
                $mcpActor instanceof User || $request->is('mcp', 'mcp/*') => 'mcp',
                ! $isHttp => 'system',
                $request->is('api/*') => 'api',
                default => 'web',
            },
            'ai_tool' => is_string($aiTool) ? $aiTool : null,
            'route' => $isHttp ? $request->route()?->getName() : null,
            'method' => $isHttp ? $request->method() : null,
        ], JSON_THROW_ON_ERROR));

        AuditIntegrity::seal($activity);
    }
}
