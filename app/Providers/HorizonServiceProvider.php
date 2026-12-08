<?php

namespace App\Providers;

use App\Shared\Enums\UserRole;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    /**
     * Horizon's default authorization lets everyone in when APP_ENV=local.
     * That is unsafe when the local stack is exposed through Docker, so the
     * gate is enforced in every environment.
     */
    protected function authorization(): void
    {
        $this->gate();

        Horizon::auth(fn ($request) => Gate::check('viewHorizon', [$request->user()]));
    }

    /**
     * Only authenticated admin users may view the dashboard.
     *
     * The dashboard is a browser UI, so it cannot use Sanctum bearer tokens
     * (they would have to travel in URLs). Authentication is HTTP Basic against
     * the users table (see the `auth.basic` middleware in config/horizon.php);
     * this gate then enforces the admin role.
     */
    protected function gate(): void
    {
        Gate::define('viewHorizon', function ($user = null) {
            return $user !== null && $user->role === UserRole::ADMIN;
        });
    }
}
