<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\SystemManagementPermissions;

final class GeneralSettingPolicy
{
    public function viewAny(User $user): bool
    {
        return array_any(SystemManagementPermissions::sectionKeys(), fn (string $section): bool => $this->canViewSection($user, $section));
    }

    public function view(User $user): bool
    {
        return $this->viewSchool($user);
    }

    public function update(User $user): bool
    {
        return $this->updateSchool($user);
    }

    public function viewSchool(User $user): bool
    {
        return $this->canViewSection($user, 'school');
    }

    public function updateSchool(User $user): bool
    {
        return $this->canUpdateSection($user, 'school');
    }

    public function viewEnrollmentPipeline(User $user): bool
    {
        return $this->canViewSection($user, 'pipeline');
    }

    public function updateEnrollmentPipeline(User $user): bool
    {
        return $this->canUpdateSection($user, 'pipeline');
    }

    public function viewSeo(User $user): bool
    {
        return $this->canViewSection($user, 'seo');
    }

    public function updateSeo(User $user): bool
    {
        return $this->canUpdateSection($user, 'seo');
    }

    public function viewAnalytics(User $user): bool
    {
        return $this->canViewSection($user, 'analytics');
    }

    public function updateAnalytics(User $user): bool
    {
        return $this->canUpdateSection($user, 'analytics');
    }

    public function viewBrand(User $user): bool
    {
        return $this->canViewSection($user, 'brand');
    }

    public function updateBrand(User $user): bool
    {
        return $this->canUpdateSection($user, 'brand');
    }

    public function viewSocialite(User $user): bool
    {
        return $this->canViewSection($user, 'socialite');
    }

    public function updateSocialite(User $user): bool
    {
        return $this->canUpdateSection($user, 'socialite');
    }

    public function viewMail(User $user): bool
    {
        return $this->canViewSection($user, 'mail');
    }

    public function viewNewsletter(User $user): bool
    {
        return $this->canViewSection($user, 'newsletter');
    }

    public function updateNewsletter(User $user): bool
    {
        return $this->canUpdateSection($user, 'newsletter');
    }

    public function viewApi(User $user): bool
    {
        return $this->canViewSection($user, 'api');
    }

    public function updateApi(User $user): bool
    {
        return $this->canUpdateSection($user, 'api');
    }

    public function viewNotifications(User $user): bool
    {
        return $this->canViewSection($user, 'notifications');
    }

    public function updateNotifications(User $user): bool
    {
        return $this->canUpdateSection($user, 'notifications');
    }

    public function viewFinanceDocuments(User $user): bool
    {
        return $this->canViewSection($user, 'finance_documents');
    }

    public function updateFinanceDocuments(User $user): bool
    {
        return $this->canUpdateSection($user, 'finance_documents');
    }

    public function viewDocumentTemplates(User $user): bool
    {
        return $this->canViewSection($user, 'document_templates');
    }

    public function updateDocumentTemplates(User $user): bool
    {
        return $this->canUpdateSection($user, 'document_templates');
    }

    public function viewTuitionPaymentSchedule(User $user): bool
    {
        return $this->canViewSection($user, 'tuition_payment_schedule');
    }

    public function updateTuitionPaymentSchedule(User $user): bool
    {
        return $this->canUpdateSection($user, 'tuition_payment_schedule');
    }

    public function viewPulse(User $user): bool
    {
        return $this->canViewSection($user, 'pulse');
    }

    public function viewObservability(User $user): bool
    {
        return $this->canViewSection($user, 'observability');
    }

    public function updateObservability(User $user): bool
    {
        return $this->canUpdateSection($user, 'observability');
    }

    public function viewLogRetention(User $user): bool
    {
        return $this->canViewSection($user, 'log_retention');
    }

    public function updateLogRetention(User $user): bool
    {
        return $this->canUpdateSection($user, 'log_retention');
    }

    public function viewEmailTemplates(User $user): bool
    {
        return $this->canViewSection($user, 'email_templates');
    }

    public function updateEmailTemplates(User $user): bool
    {
        return $this->canUpdateSection($user, 'email_templates');
    }

    public function viewGrading(User $user): bool
    {
        return $this->canViewSection($user, 'grading');
    }

    public function updateGrading(User $user): bool
    {
        return $this->canUpdateSection($user, 'grading');
    }

    public function viewIdentifiers(User $user): bool
    {
        return $this->canViewSection($user, 'identifiers');
    }

    public function viewStudentConfiguration(User $user): bool
    {
        return $this->canViewSection($user, 'student_configuration');
    }

    public function updateStudentConfiguration(User $user): bool
    {
        return $this->canUpdateSection($user, 'student_configuration');
    }

    public function viewLegalNotices(User $user): bool
    {
        return $this->canViewSection($user, 'legal_notices');
    }

    public function updateLegalNotices(User $user): bool
    {
        return $this->canUpdateSection($user, 'legal_notices');
    }

    public function viewLegalNoticeScope(User $user, string $scopeType, ?int $schoolId): bool
    {
        if (! $this->viewLegalNotices($user)) {
            return false;
        }

        return $this->canAccessLegalNoticeScope($user, $scopeType, $schoolId);
    }

    public function manageLegalNoticeScope(User $user, string $scopeType, ?int $schoolId): bool
    {
        if (! $this->updateLegalNotices($user)) {
            return false;
        }

        return $this->canAccessLegalNoticeScope($user, $scopeType, $schoolId);
    }

    public function updateIdentifiers(User $user): bool
    {
        return $this->canUpdateSection($user, 'identifiers');
    }

    public function viewFacultyFields(User $user): bool
    {
        return $this->canViewSection($user, 'faculty_fields');
    }

    public function updateFacultyFields(User $user): bool
    {
        return $this->canUpdateSection($user, 'faculty_fields');
    }

    public function viewAi(User $user): bool
    {
        return $this->canViewSection($user, 'ai');
    }

    public function updateAi(User $user): bool
    {
        return $this->canUpdateSection($user, 'ai');
    }

    public function viewIntegrations(User $user): bool
    {
        return $this->canViewSection($user, 'integrations');
    }

    public function updateIntegrations(User $user): bool
    {
        return $this->canUpdateSection($user, 'integrations');
    }

    private function canAccessLegalNoticeScope(User $user, string $scopeType, ?int $schoolId): bool
    {
        if ($this->hasFullSystemManagementAccess($user) || app(\App\Services\TenantContext::class)->canAccessAllOrganizations()) {
            return true;
        }

        return $scopeType === 'school'
            && $schoolId !== null
            && $user->school_id !== null
            && $schoolId === (int) $user->school_id;
    }

    private function canViewSection(User $user, string $section): bool
    {
        if ($this->hasFullSystemManagementAccess($user)) {
            return true;
        }

        $permissions = $user->getAllPermissionNames();
        $updatePermission = SystemManagementPermissions::updatePermission($section);
        if (in_array(SystemManagementPermissions::viewPermission($section), $permissions, true)) {
            return true;
        }

        return $updatePermission !== null && in_array($updatePermission, $permissions, true);
    }

    private function canUpdateSection(User $user, string $section): bool
    {
        $updatePermission = SystemManagementPermissions::updatePermission($section);

        if ($updatePermission === null) {
            return false;
        }

        if ($this->hasFullSystemManagementAccess($user)) {
            return true;
        }

        return in_array($updatePermission, $user->getAllPermissionNames(), true);
    }

    private function hasFullSystemManagementAccess(User $user): bool
    {
        if ($user->role === UserRole::SuperAdmin || $user->role === UserRole::Developer) {
            return true;
        }

        $superAdminRoleName = (string) config('filament-shield.super_admin.name', 'super_admin');
        if ($user->hasRole($superAdminRoleName)) {
            return true;
        }

        return $user->hasRole(UserRole::Developer->value);
    }
}
