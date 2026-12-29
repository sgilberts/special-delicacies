<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Public branding signal: the restaurant's name (or brand mark) was saved.
 *
 * It carries only the new name and the branding fingerprint — never customer
 * data — and every open page re-reads `/content` through its normal path, so a
 * renamed restaurant appears in the header, footer, printable documents and
 * browser title of sessions that were already open, with no rebuild or deploy.
 *
 * The channel is public because the branding it announces is public.
 */
class RestaurantBrandingUpdated implements ShouldBroadcast, ShouldDispatchAfterCommit
{
    use Dispatchable;

    public const CHANNEL = 'restaurant.branding';

    public function __construct(public string $name, public string $version = '') {}

    public function broadcastOn(): Channel
    {
        return new Channel(self::CHANNEL);
    }

    public function broadcastAs(): string
    {
        return 'branding.updated';
    }

    /** @return array{name: string, version: string} */
    public function broadcastWith(): array
    {
        return ['name' => $this->name, 'version' => $this->version];
    }
}
