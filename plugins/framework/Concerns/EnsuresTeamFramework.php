<?php

namespace Plugins\Framework\Concerns;

use App\Core\Plugins\PluginManager;
use App\Enums\PluginScope;
use App\Enums\TeamRole;
use App\Models\Plugin;
use App\Models\Team;
use Throwable;

trait EnsuresTeamFramework
{
    /**
     * @param  array<int, string>  $permissions
     */
    protected function ensureTeamFrameworkAccess(Team $team, array $permissions = ['frameworks.read']): string
    {
        $manager = app(PluginManager::class);

        try {
            $plugin = Plugin::query()->where('slug', 'framework')->first();
            if (! $plugin) {
                $manager->setup();
                $plugin = Plugin::query()->where('slug', 'framework')->firstOrFail();
            }
        } catch (Throwable) {
            return 'افزونه چهارچوب روی این نصب در دسترس نیست.';
        }

        try {
            $role = auth()->user()?->teamRole($team);
            $activation = $manager->activationFor('framework', PluginScope::Team, $team->id);

            if (! $activation && $role?->isAtLeast(TeamRole::Admin)
                && ! $plugin->activations()->where('scope_key', PluginScope::Team->scopeKey($team->id))->exists()) {
                $activation = $manager->activate(
                    'framework',
                    PluginScope::Team,
                    $team->id,
                    [],
                    ['frameworks.read', 'frameworks.write', 'frameworks.apply'],
                );
            }
        } catch (Throwable $exception) {
            return 'فعال‌سازی چهارچوب برای این تیم انجام نشد: '.$exception->getMessage();
        }

        foreach ($permissions as $permission) {
            if (! in_array($permission, $activation?->permissions ?? [], true)) {
                return 'افزونه چهارچوب برای این تیم فعال نیست یا دسترسی لازم را ندارد.';
            }
        }

        return '';
    }
}
