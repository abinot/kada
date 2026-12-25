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
            if (! Plugin::query()->where('slug', 'framework')->exists()) {
                $manager->sync();
            }
        } catch (Throwable) {
            return 'افزونه چهارچوب روی این نصب در دسترس نیست.';
        }

        try {
            $role = auth()->user()?->teamRole($team);
            $activation = $manager->activationFor('framework', PluginScope::Team, $team->id);

            if (! $activation && $role && $role->isAtLeast(TeamRole::Admin)) {
                $manager->activate(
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
            if (! $manager->allows('framework', $permission, PluginScope::Team, $team->id)) {
                return 'افزونه چهارچوب برای این تیم فعال نیست یا دسترسی لازم را ندارد.';
            }
        }

        return '';
    }
}
