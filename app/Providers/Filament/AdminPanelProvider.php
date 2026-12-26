<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use AchyutN\FilamentLogViewer\FilamentLogViewer;
use AlizHarb\ActivityLog\ActivityLogPlugin;
use App\Enums\UserRole;
use App\Filament\Auth\MultiFactor\SecurityAwareAppAuthentication;
use App\Filament\Auth\MultiFactor\SecurityAwareEmailAuthentication;
use App\Filament\AvatarProviders\LocalAvatarProvider;
use App\Filament\GlobalSearch\ModuleAwareGlobalSearchProvider;
use App\Filament\Pages\Backups;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\GeneralSettings;
use App\Filament\Plugins\DiscoveredModulesPlugin;
use App\Filament\Plugins\PennantManagerPlugin;
use App\Http\Middleware\EnsureModuleEnabled;
use App\Http\Middleware\EnsureUserAccountAccess;
use App\Http\Middleware\ResetFeatureAccessState;
use App\Http\Middleware\SetApiTenantContext;
use App\Http\Middleware\SetTenantContext;
use App\Modules\ModuleAccessService;
use App\Services\AnalyticsSettingsService;
use App\Settings\SiteSettings;
use App\Support\LocalAvatar;
use Awcodes\Gravatar\GravatarPlugin;
use Backstage\Mails\MailsPlugin;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Exception;
use Filament\Actions\Action;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Platform;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\AccountWidget;
use HeliosLive\FilamentFeatureShowcase\FeatureShowcasePlugin;
use HoceineEl\UndoToast\UndoToastPlugin;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Joaopaulolndev\FilamentEditProfile\FilamentEditProfilePlugin;
use Joaopaulolndev\FilamentEditProfile\Pages\EditProfilePage;
use MarcelWeidum\Passkeys\PasskeysPlugin;
use Moataz01\FilamentNotificationSound\FilamentNotificationSoundPlugin;
use Modules\Announcement\Services\AnnouncementDataService;
use pxlrbt\FilamentEnvironmentIndicator\EnvironmentIndicatorPlugin;
use pxlrbt\FilamentSpotlight\SpotlightPlugin;
use Rupadana\ApiService\ApiServicePlugin;
use ShuvroRoy\FilamentSpatieLaravelBackup\FilamentSpatieLaravelBackupPlugin;

final class AdminPanelProvider extends PanelProvider
{
    // private readonly Settings $settings;

    // public function __construct($app)
    // {
    //     parent::__construct($app);

    //     $this->settings = app(SiteSettings::class);

    // }

    /**
     * Configure the administrative Filament panel.
     *
     * @throws Exception
     */
    public function panel(Panel $panel): Panel
    {
        $settings = app(SiteSettings::class);
        $plugins = [
            FilamentEditProfilePlugin::make()
                ->slug('edit-profile')
                ->setIcon('heroicon-o-user')
                ->setTitle('Profile')
                ->setNavigationLabel('Profile')
                ->setNavigationGroup('Profile')
                ->shouldRegisterNavigation(false)
                ->shouldShowAvatarForm(true)
                ->shouldShowDeleteAccountForm(true)
                ->shouldShowThemeColorForm(true)
                ->shouldShowMultiFactorAuthentication()
                ->shouldShowSanctumTokens()
                ->shouldShowEmailForm(false)
                ->customProfileComponents([
                    \App\Livewire\PasskeyForm::class,
                ]),
            ActivityLogPlugin::make()
                ->label('Activity Log')
                ->pluralLabel('Activity Logs')
                ->navigationGroup('System Tools'),
            ApiServicePlugin::make()
                ->middleware([SetApiTenantContext::class]),
            FilamentShieldPlugin::make()
                ->navigationLabel('Roles and Permissions')
                ->navigationGroup('Administration')
                ->globallySearchable(false)
                ->gridColumns([
                    'default' => 1,
                    'sm' => 2,
                    'lg' => 3,
                ])
                ->sectionColumnSpan(1)
                ->checkboxListColumns([
                    'default' => 1,
                    'sm' => 2,
                    'lg' => 4,
                ])
                ->resourceCheckboxListColumns([
                    'default' => 1,
                    'sm' => 2,
                ]),
            FilamentLogViewer::make()
                ->navigationGroup('System Tools')
                ->authorize(fn (): bool => Auth::user()?->hasRole(UserRole::Developer)),
            EnvironmentIndicatorPlugin::make()
                ->visible(fn (): bool => Auth::user()?->hasRole(UserRole::Developer) ?? false)
                ->showDebugModeWarning()
                ->showGitBranch(),
            PennantManagerPlugin::make(),
            FilamentSpatieLaravelBackupPlugin::make()
                ->usingPage(Backups::class),
            FilamentNotificationSoundPlugin::make()
                ->showAnimation(true),
            MailsPlugin::make(),
            SpotlightPlugin::make(),
            PasskeysPlugin::make(),
            FeatureShowcasePlugin::make()
                ->showSidebarVersion(true)     // Show version in sidebar footer (default: true)
                ->showButton(true)             // Show the floating "What's New" button (default: true)
                ->buttonPosition('bottom-left'),
            UndoToastPlugin::make(),
        ];

        $isTestingEnvironment = ($_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? null) === 'testing';

        if (LocalAvatar::gravatarEnabled()) {
            $plugins[] = GravatarPlugin::make()
                ->default('initials')
                ->size(200);
        }

        if (! $isTestingEnvironment || config('filament-modules.enabled_in_testing', false)) {
            $plugins[] = DiscoveredModulesPlugin::make();
        }

        $panel->renderHook(
            'panels::global-search.before',
            fn (): View|Factory => // Return a view instance containing the Livewire component
            view('livewire.semester-school-year-selector')
        );

        $panel->renderHook(
            'panels::head.end',
            fn (): HtmlString => new HtmlString(
                app(AnalyticsSettingsService::class)->renderHeadMarkup()
                    .app(\App\Services\SentrySettingsService::class)->renderHeadMarkup()
            )
        );

        $panel->renderHook(
            'panels::content.start',
            fn (): View|Factory|HtmlString => app(ModuleAccessService::class)->isAvailable('Announcement')
                ? view('filament.components.global-announcement-banner', [
                    'announcements' => app(AnnouncementDataService::class)->getSharedBannerAnnouncements(
                        user: Auth::user(),
                        location: 'admin_layout',
                    ),
                ])
                : new HtmlString('')
        );

        $adminHost = (string) config('app.admin_host');
        $portalHost = (string) config('app.portal_host');
        $isLocalOrSingleDomain = in_array(mb_strtolower($adminHost), ['localhost', '127.0.0.1', ''], true)
            || (mb_strtolower($adminHost) === mb_strtolower($portalHost) && empty(config('app.portal_host_aliases', [])));
        $domain = $isLocalOrSingleDomain ? null : $adminHost;

        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->domain($domain)
            ->brandName(fn (): string => $settings->getAppName())
            ->brandLogo(fn (): ?string => $settings->logo ? '/'.$settings->logo : null)
            ->brandLogoHeight('3rem')
            ->passwordReset()
            ->favicon(fn (): ?string => $settings->favicon ? '/'.$settings->favicon : null)
            ->login()

            ->navigationGroups([
                NavigationGroup::make()
                    ->label('Academics')
                    ->icon('heroicon-o-academic-cap')
                    ->collapsible(),
                NavigationGroup::make()
                    ->label('People')
                    ->icon('heroicon-o-users')
                    ->collapsible(),
                NavigationGroup::make()
                    ->label('Campus')
                    ->icon('heroicon-o-building-office-2')
                    ->collapsible(),
                NavigationGroup::make()
                    ->label('Finance')
                    ->icon('heroicon-o-banknotes')
                    ->collapsible(),
                NavigationGroup::make()
                    ->label('Inventory')
                    ->icon('heroicon-o-archive-box')
                    ->collapsible(),
                NavigationGroup::make()
                    ->label('Library')
                    ->icon('heroicon-o-book-open')
                    ->collapsible(),
                NavigationGroup::make()
                    ->label('Operations')
                    ->icon('heroicon-o-calendar-days')
                    ->collapsible(),
                NavigationGroup::make()
                    ->label('Communications')
                    ->icon('heroicon-o-chat-bubble-left-right')
                    ->collapsible(),
                NavigationGroup::make()
                    ->label('Content')
                    ->icon('heroicon-o-document-text')
                    ->collapsible(),
                NavigationGroup::make()
                    ->label('Administration')
                    ->icon('heroicon-o-cog-6-tooth')
                    ->collapsible(),
                NavigationGroup::make()
                    ->label('System Tools')
                    ->icon('heroicon-o-wrench-screwdriver')
                    ->collapsible(),
                NavigationGroup::make()
                    ->label('Observability')
                    ->icon('heroicon-o-chart-bar')
                    ->collapsible(),
            ])
            ->navigationItems([
                NavigationItem::make('Laralyze')
                    ->url(fn (): string => url((string) config('laralyze.path', 'laralyze')))
                    ->icon(Heroicon::OutlinedChartBar)
                    ->group('Observability')
                    ->sort(1)
                    ->openUrlInNewTab()
                    ->isActiveWhen(fn (): bool => request()->is(mb_trim((string) config('laralyze.path', 'laralyze'), '/').'*'))
                    ->visible(fn (): bool => (bool) config('laralyze.enabled') && Gate::allows('viewLaralyze')),
                NavigationItem::make('Pulse')
                    ->url(fn (): string => url(mb_trim((string) config('pulse.path', 'pulse'), '/')))
                    ->icon(Heroicon::OutlinedPresentationChartLine)
                    ->group('Observability')
                    ->sort(2)
                    ->openUrlInNewTab()
                    ->isActiveWhen(fn (): bool => request()->is(mb_trim((string) config('pulse.path', 'pulse'), '/').'*'))
                    ->visible(fn (): bool => (bool) config('pulse.enabled') && Gate::allows('viewPulse')),
                NavigationItem::make('Telescope')
                    ->url(fn (): string => url(mb_trim((string) config('telescope.path', 'telescope'), '/')))
                    ->icon(Heroicon::OutlinedBeaker)
                    ->group('Observability')
                    ->sort(3)
                    ->openUrlInNewTab()
                    ->isActiveWhen(fn (): bool => request()->is(mb_trim((string) config('telescope.path', 'telescope'), '/').'*'))
                    ->visible(fn (): bool => class_exists(\Laravel\Telescope\TelescopeApplicationServiceProvider::class) && (bool) config('telescope.enabled') && Gate::allows('viewTelescope')),
                NavigationItem::make('Horizon')
                    ->url(fn (): string => url(mb_trim((string) config('horizon.path', 'horizon'), '/')))
                    ->icon(Heroicon::OutlinedQueueList)
                    ->group('Observability')
                    ->sort(4)
                    ->openUrlInNewTab()
                    ->isActiveWhen(fn (): bool => request()->is(mb_trim((string) config('horizon.path', 'horizon'), '/').'*'))
                    ->visible(fn (): bool => class_exists(\Laravel\Horizon\HorizonApplicationServiceProvider::class) && Gate::allows('viewHorizon')),
                NavigationItem::make('Trail')
                    ->url(fn (): string => url(mb_trim((string) config('trail.path', 'trail'), '/')))
                    ->icon(Heroicon::OutlinedSparkles)
                    ->group('Observability')
                    ->sort(5)
                    ->openUrlInNewTab()
                    ->isActiveWhen(fn (): bool => request()->is(mb_trim((string) config('trail.path', 'trail'), '/').'*'))
                    ->visible(fn (): bool => class_exists(\Astro\Trail\Trail::class) && (bool) config('trail.enabled', true) && (bool) config('trail.dashboard.enabled', true) && Gate::allows('viewTrail')),
                NavigationItem::make('Logs & Retention')
                    ->url(fn (): string => route('administrators.system-management.log-retention.index'))
                    ->icon(Heroicon::OutlinedClock)
                    ->group('Observability')
                    ->sort(6)
                    ->visible(fn (): bool => Gate::allows('viewLogRetention', \App\Models\GeneralSetting::class)),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->discoverClusters(in: app_path('Filament/Clusters'), for: 'App\\Filament\\Clusters')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccountWidget::class,
            ])
            ->middleware([
                ResetFeatureAccessState::class,
                EnsureModuleEnabled::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SetTenantContext::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                \App\Http\Middleware\SecurityHeaders::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                EnsureUserAccountAccess::class,
            ])
            ->plugins($plugins)
            ->userMenuItems([
                'profile' => Action::make('profile')
                    ->label('Edit Profile')
                    ->url(fn (): string => EditProfilePage::getUrl())
                    ->icon(Heroicon::OutlinedPencilSquare),
                'System Settings' => Action::make('general-settings')
                    ->label('General Settings')
                    ->url(fn (): string => GeneralSettings::getUrl())
                    ->icon(Heroicon::OutlinedCog)
                    ->visible(fn (): bool => GeneralSettings::canAccess()),
                'AI Settings' => Action::make('ai-settings')
                    ->label('AI Providers & Models')
                    ->url(fn (): string => '/administrators/system-management/ai')
                    ->icon(Heroicon::OutlinedSparkles),
            ])
            ->defaultAvatarProvider(LocalAvatarProvider::class)
            ->maxContentWidth(Width::Full)
            ->globalSearch(ModuleAwareGlobalSearchProvider::class)
            ->globalSearchKeyBindings(['command+l', 'ctrl+l'])
            ->globalSearchFieldSuffix(fn (): ?string => match (Platform::detect()) {
                Platform::Windows, Platform::Linux => 'CTRL+L',
                Platform::Mac => '⌘L',
                default => null,
            })
            ->sidebarCollapsibleOnDesktop()
            ->databaseTransactions()
            ->profile(\App\Filament\Auth\EditProfile::class)
            ->multiFactorAuthentication([
                SecurityAwareAppAuthentication::make()
                    ->recoverable(),
                SecurityAwareEmailAuthentication::make()
                    ->codeExpiryMinutes(30),

            ])
            // ->routes(fn () => FilamentMails::routes())
            ->colors([
                'primary' => Color::Amber,
            ])
            ->databaseNotifications()
            ->unsavedChangesAlerts()
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->spa();
    }
}
