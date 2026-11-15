<?php

namespace Tests\Support;

use App\Models\Notification;
use App\Models\User;
use App\Services\Notifications\Channels\ChannelResult;
use App\Services\Notifications\Channels\NotificationChannel;
use Illuminate\Support\Collection;

/** Records what would have been pushed; optionally reports some tokens as dead. */
final class FakeChannel implements NotificationChannel
{
    /** @var list<array{notification: string, user: int, title: string, body: string, tokens: list<string>}> */
    public array $sent = [];

    /** @var list<string> tokens to report as unregistered */
    public array $dead = [];

    public ?ChannelResult $answer = null;

    public function send(Notification $notification, User $user, Collection $tokens): ChannelResult
    {
        $this->sent[] = [
            'notification' => $notification->id,
            'user' => $user->id,
            'title' => $notification->title,
            'body' => $notification->body,
            'tokens' => $tokens->pluck('token')->all(),
        ];

        if ($this->answer !== null) {
            return $this->answer;
        }

        return ChannelResult::sent($tokens->filter(fn ($t) => in_array($t->token, $this->dead, true))->pluck('id')->all());
    }

    /** @return list<string> */
    public function titles(): array
    {
        return array_column($this->sent, 'title');
    }
}
