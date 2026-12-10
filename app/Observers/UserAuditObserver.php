<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\AuditLog;
use App\Models\User;

class UserAuditObserver
{
    private const TRACKED = [
        'user.role_changed' => ['is_admin'],
        'user.plan_changed' => ['plan', 'subscription_status'],
    ];

    public function updated(User $user): void
    {
        foreach (self::TRACKED as $action => $attributes) {
            $details = [];

            foreach ($attributes as $attribute) {
                if ($user->wasChanged($attribute)) {
                    $details[$attribute] = ['from' => $user->getOriginal($attribute), 'to' => $user->getAttribute($attribute)];
                }
            }

            if ($details !== []) {
                AuditLog::record($action, $user, $details);
            }
        }
    }
}
