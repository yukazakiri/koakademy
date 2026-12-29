<?php

declare(strict_types=1);

namespace App\Learning;

use App\Models\ClassComment;
use App\Models\ClassEnrollment;
use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\Student;
use App\Models\User;
use App\Policies\ClassPostPolicy;
use Illuminate\Validation\ValidationException;

final class ClassCommentService
{
    /**
     * @return list<array<string, mixed>>
     */
    public function listForPost(
        Classes $class,
        ClassPost $post,
        User $user,
        ClassPostPolicy $policy,
        ?int $studentId = null,
    ): array {
        if ((int) $post->class_id !== (int) $class->id) {
            abort(404);
        }

        $query = ClassComment::query()
            ->where('class_id', $class->id)
            ->where('class_post_id', $post->id)
            ->with(['user', 'student'])
            ->orderBy('created_at')
            ->orderBy('id');

        if ($user->isStudentRole()) {
            $student = $policy->resolveAuthenticatedStudent($user);
            abort_if(! $student instanceof Student || ! $policy->isPostVisibleToStudent($user, $post), 403);

            $query->where(function ($scope) use ($student): void {
                $scope->where('visibility', 'class')
                    ->orWhere(function ($priv) use ($student): void {
                        $priv->where('visibility', 'private')
                            ->where('student_id', $student->id);
                    });
            });
        } else {
            $canManage = $policy->ownsClass($user, $class) || $policy->hasSchoolScopedAdminAccess($user, $class);
            abort_unless($canManage, 403);

            if ($studentId !== null) {
                $query->where(function ($scope) use ($studentId): void {
                    $scope->where('visibility', 'class')
                        ->orWhere(function ($priv) use ($studentId): void {
                            $priv->where('visibility', 'private')
                                ->where('student_id', $studentId);
                        });
                });
            }
        }

        $isFacultyOrAdmin = ! $user->isStudentRole();

        return $query->get()
            ->map(fn (ClassComment $comment): array => $this->serialize($comment, $user, $isFacultyOrAdmin))
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function create(
        Classes $class,
        ClassPost $post,
        User $user,
        ClassPostPolicy $policy,
        array $data,
    ): array {
        if ((int) $post->class_id !== (int) $class->id) {
            abort(404);
        }

        $body = mb_trim((string) ($data['body'] ?? ''));
        if ($body === '') {
            throw ValidationException::withMessages([
                'body' => 'Comment body cannot be empty.',
            ]);
        }

        $visibility = in_array($data['visibility'] ?? 'class', ['class', 'private'], true)
            ? (string) ($data['visibility'] ?? 'class')
            : 'class';

        $targetStudentId = null;

        if ($user->isStudentRole()) {
            $student = $policy->resolveAuthenticatedStudent($user);
            abort_if(! $student instanceof Student || ! $policy->isPostVisibleToStudent($user, $post), 403);

            if ($visibility === 'private') {
                $targetStudentId = (int) $student->id;
            }
        } else {
            $canManage = $policy->ownsClass($user, $class) || $policy->hasSchoolScopedAdminAccess($user, $class);
            abort_unless($canManage, 403);

            if ($visibility === 'private') {
                $requestedStudentId = is_numeric($data['student_id'] ?? null) ? (int) $data['student_id'] : 0;
                $isEnrolled = $requestedStudentId > 0 && ClassEnrollment::query()
                    ->where('class_id', $class->id)
                    ->where('student_id', $requestedStudentId)
                    ->exists();

                if (! $isEnrolled) {
                    throw ValidationException::withMessages([
                        'student_id' => 'A valid enrolled student is required for private comments.',
                    ]);
                }

                $targetStudentId = $requestedStudentId;
            }
        }

        $comment = ClassComment::query()->create([
            'class_id' => $class->id,
            'class_post_id' => $post->id,
            'user_id' => $user->id,
            'student_id' => $targetStudentId,
            'visibility' => $visibility,
            'body' => $body,
        ]);

        $comment->loadMissing(['user', 'student']);

        app(LmsNotificationService::class)->notifyCommentPosted($class, $post, $comment, $user);

        return $this->serialize($comment, $user, ! $user->isStudentRole());
    }

    public function delete(
        Classes $class,
        ClassPost $post,
        ClassComment $comment,
        User $user,
        ClassPostPolicy $policy,
    ): void {
        if ((int) $post->class_id !== (int) $class->id || (int) $comment->class_post_id !== (int) $post->id) {
            abort(404);
        }

        $canDelete = (int) $comment->user_id === (int) $user->id
            || $policy->ownsClass($user, $class)
            || $policy->hasSchoolScopedAdminAccess($user, $class);

        abort_unless($canDelete, 403);

        $comment->delete();
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(ClassComment $comment, User $viewer, bool $isFacultyOrAdmin): array
    {
        $timezone = (string) config('app.timezone', 'UTC');
        $author = $comment->user;

        return [
            'id' => (int) $comment->id,
            'class_id' => (int) $comment->class_id,
            'class_post_id' => (int) $comment->class_post_id,
            'user_id' => (int) $comment->user_id,
            'author_name' => $author?->name ?? 'User',
            'author_role' => $author?->role?->value ?? ($author?->role ?? 'user'),
            'student_id' => $comment->student_id !== null ? (int) $comment->student_id : null,
            'student_name' => $comment->student?->full_name,
            'visibility' => (string) $comment->visibility,
            'body' => (string) $comment->body,
            'can_delete' => $isFacultyOrAdmin || (int) $comment->user_id === (int) $viewer->id,
            'created_at' => $comment->created_at?->copy()->timezone($timezone)->toIso8601String(),
        ];
    }
}
