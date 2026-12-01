<?php

use Illuminate\Support\Facades\Broadcast;

/*
| Each person has one private channel. With Ably the app doesn't call /broadcasting/auth:
| it gets a subscribe-only token for this channel from POST /api/realtime/token instead.
| This definition keeps the rule in one readable place and covers any socket-auth driver.
*/
Broadcast::channel('user.{id}', fn ($user, $id) => (int) $user->id === (int) $id);
