<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('user.{id}', function (User $user, int $id): bool {
    return (int) $user->id === (int) $id && $user->status === 'active';
});

Broadcast::channel('school.announcements', function (User $user): bool {
    return $user->status === 'active';
});
