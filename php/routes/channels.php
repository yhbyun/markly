<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

// Each user's dashboard tabs listen here for changes made in their other tabs.
Broadcast::channel('users.{id}', fn (User $user, string $id) => (string) $user->id === $id);
