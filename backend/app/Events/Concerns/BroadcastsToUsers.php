<?php

namespace App\Events\Concerns;

use Illuminate\Broadcasting\PrivateChannel;

/** Events go to the personal channel of each recipient (`private:user.{id}` on Ably). */
trait BroadcastsToUsers
{
    /** @return list<int> */
    abstract protected function recipients(): array;

    public function broadcastOn(): array
    {
        return array_map(
            fn (int $id) => new PrivateChannel("user.{$id}"),
            array_values(array_unique($this->recipients()))
        );
    }
}
