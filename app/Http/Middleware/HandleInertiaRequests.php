<?php

namespace App\Http\Middleware;

use App\Actions\ApplicationSettings\AnalyticsSettings;
use App\Actions\ApplicationSettings\FaviconSettings;
use App\Actions\ApplicationSettings\FrontendAppearanceSettings;
use App\Actions\ApplicationSettings\GeneralSettings;
use App\Actions\Navigation\BuildMaterialNavigation;
use App\Enums\MembershipRole;
use App\Enums\StationCapability;
use App\Models\Activity;
use App\Models\ApplicationSetting;
use App\Models\Media;
use App\Models\Page;
use App\Models\Station;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Middleware;
use Laravel\Head\Facades\Head;
use Laravel\Head\HeadBuilder;
use Laravel\Head\HeadManager;
use Spatie\Permission\Models\Role;

class HandleInertiaRequests extends Middleware
{
    public function __construct(
        private GeneralSettings $generalSettings,
        private AnalyticsSettings $analyticsSettings,
        private FaviconSettings $faviconSettings,
        private FrontendAppearanceSettings $frontendAppearanceSettings,
        private BuildMaterialNavigation $materialNavigation,
    ) {}

    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        Head::flush();

        $user = $request->user();
        $settings = $this->generalSettings->get();
        Head::defaults(fn (HeadBuilder $head) => $head->title($settings['name'], suffix: ' - '.$settings['name'])->og(siteName: $settings['name']));
        Head::inertiaGlobals(fn (HeadBuilder $head) => $head->applicationName($settings['name'])->appleWebAppTitle($settings['name']));
        $this->faviconSettings->apply();
        $resources = [];
        /** @var array<string, array{model: class-string, label: string, enabled: bool}> $definitions */
        $definitions = config('resources', []);
        foreach ($definitions as $name => $resource) {
            if ($resource['enabled'] && $user instanceof User && $user->can('viewAny', $resource['model'])) {
                $resources[] = ['title' => $resource['label'], 'url' => route($name.'.index')];
            }
        }
        $materialAbilities = null;
        $abilities = function () use (&$materialAbilities, $user): array {
            return $materialAbilities ??= $this->materialNavigation->abilities($user instanceof User ? $user : null);
        };
        $materialCan = [];
        foreach (BuildMaterialNavigation::ABILITY_KEYS as $ability) {
            $materialCan[$ability] = fn (): bool => $abilities()[$ability];
        }

        return [
            ...parent::share($request),
            'name' => $settings['name'],
            'application' => $settings,
            'features' => config('starter.features'),
            'notifications' => fn (): array => [
                'unreadCount' => config('starter.features.notifications') && $user instanceof User && $user->hasVerifiedEmail()
                    ? $user->unreadNotifications()->where('type', 'workspace')->count() : 0,
            ],
            HeadManager::INERTIA_PROP => fn (): array => Head::toInertiaElements(),
            'analytics' => fn (): array => $this->analyticsSettings->clientConfiguration($request),
            'frontendAppearance' => $this->frontendAppearanceSettings->get(),
            'branding' => [
                'iconUrl' => ApplicationSetting::iconUrl(),
                'fullLogoUrl' => ApplicationSetting::fullLogoUrl(),
                'darkFullLogoUrl' => ApplicationSetting::darkFullLogoUrl(),
            ],
            'navigation' => [
                'frontend' => config('starter.features.public_site') ? ApplicationSetting::frontendNavigation() : [],
                'resources' => $resources,
                'sidebarFooterLinks' => ApplicationSetting::sidebarFooterLinks(),
                'material' => fn (): array => $this->materialNavigation->handle($user instanceof User ? $user : null, $abilities()),
                'stationCreateUrl' => Route::has('stations.create') ? route('stations.create', absolute: false) : null,
            ],
            'auth' => [
                'user' => $user instanceof User ? $this->sharedUser($user) : null,
                'can' => [
                    'viewActivity' => config('starter.features.activity') && $user instanceof User && $user->can('viewAny', Activity::class),
                    'manageMedia' => config('starter.features.media') && $user instanceof User && $user->can('viewAny', Media::class),
                    'managePages' => config('starter.features.pages') && $user instanceof User
                        && $user->can('viewAny', Page::class),
                    'manageUsers' => $user instanceof User
                        && $user->can('viewAny', User::class),
                    'manageRoles' => $user instanceof User
                        && $user->can('viewAny', Role::class),
                    'manageApplicationSettings' => $user instanceof User
                        && $user->can('viewAny', ApplicationSetting::class),
                    'administerStations' => $user instanceof User && Route::has('stations.admin.index')
                        && $user->can('administer', Station::class),
                    ...$materialCan,
                ],
                'stations' => fn (): array => $user instanceof User ? $this->stations($user) : [],
                'activeStation' => fn (): ?array => $user instanceof User
                    ? $user->rememberingStationMemberships(fn (): ?array => $this->activeStation($user))
                    : null,
                'membership' => fn (): ?array => $user instanceof User
                    ? $user->rememberingStationMemberships(fn (): ?array => $this->membership($user))
                    : null,
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
        ];
    }

    /**
     * The authenticated user as an explicit array: never the model, so loaded relations
     * (current station, roles, permissions) and internal columns stay on the server.
     *
     * @return array{id: int, name: string, email: string, avatar: string|null, email_verified_at: string|null, appearance: string, admin_theme: string, created_at: string|null, updated_at: string|null}
     */
    private function sharedUser(User $user): array
    {
        $avatar = $user->getAttribute('avatar');

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'avatar' => is_string($avatar) && $avatar !== '' ? $avatar : null,
            'email_verified_at' => $user->email_verified_at?->toJSON(),
            'appearance' => $user->appearance,
            'admin_theme' => $user->admin_theme,
            'created_at' => $user->created_at?->toJSON(),
            'updated_at' => $user->updated_at?->toJSON(),
        ];
    }

    /**
     * The user's non-archived stations, ordered by name, with their membership role.
     *
     * @return list<array{id: int, name: string, slug: string, role: string}>
     */
    private function stations(User $user): array
    {
        return array_values($user->stations()
            ->whereNull('stations.archived_at')
            ->orderBy('name')
            ->get()
            ->map(fn (Station $station): array => [
                'id' => $station->id,
                'name' => $station->name,
                'slug' => $station->slug,
                'role' => (string) $station->getRelation('pivot')->getAttribute('role'),
            ])
            ->all());
    }

    /**
     * @return array{id: int, name: string, slug: string, timezone: string, self_return_requires_inspection: bool, currency: string}|null
     */
    private function activeStation(User $user): ?array
    {
        $station = $user->resolveCurrentStation();

        return $station === null ? null : [
            'id' => $station->id,
            'name' => $station->name,
            'slug' => $station->slug,
            'timezone' => $station->timezone,
            'self_return_requires_inspection' => $station->self_return_requires_inspection,
            'currency' => $station->currency,
        ];
    }

    /**
     * @return array{role: string, can_auto_approve: bool, can_self_service: bool, can_manage: bool, can_operate: bool}|null
     */
    private function membership(User $user): ?array
    {
        $station = $user->resolveCurrentStation();
        $membership = $station === null ? null : $user->membershipFor($station);

        if ($membership === null) {
            return null;
        }

        $role = MembershipRole::from((string) $membership->getAttribute('role'));

        return [
            'role' => $role->value,
            'can_auto_approve' => (bool) $membership->getAttribute('can_auto_approve'),
            'can_self_service' => (bool) $membership->getAttribute('can_self_service'),
            'can_manage' => $role->canManageStation(),
            'can_operate' => $station->allows($role, StationCapability::OperateDesk),
        ];
    }
}
