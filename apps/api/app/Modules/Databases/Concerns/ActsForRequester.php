<?php

declare(strict_types=1);

namespace App\Modules\Databases\Concerns;

use App\Models\User;
use Illuminate\Support\Facades\Auth;

trait ActsForRequester
{
    /**
     * Audit entries name whoever is signed in. A worker keeps that between jobs, so it is
     * set for every job, and cleared when nobody asked for the work (a schedule).
     */
    private function actFor(?string $userId): void
    {
        $user = $userId !== null ? User::query()->find($userId) : null;

        $user !== null ? Auth::setUser($user) : Auth::forgetUser();
    }
}
