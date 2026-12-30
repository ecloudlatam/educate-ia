<?php

use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, int $id): bool {
    return (int) $user->id === $id && ! $user->pending_activation;
});

Broadcast::channel('questions.{institutionId}.{userId}', function ($user, int $institutionId, int $userId): bool {
    return (int) $user->institution_id === $institutionId
        && (int) $user->id === $userId
        && ! $user->pending_activation;
});
