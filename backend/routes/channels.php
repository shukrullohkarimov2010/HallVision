<?php

use App\Models\User;
use App\Support\ChannelAccess;
use Illuminate\Support\Facades\Broadcast;

// Names follow docs/03-api.md section 11 ("private-" is added by Echo). Authorization: POST /broadcasting/auth
// with the Sanctum token; the rules are the same as for the REST API.

// Hall map of a venue: everyone who may see the hall (all roles).
Broadcast::channel('org.{organizationId}.venue.{venueId}.tables', fn (User $user, int $organizationId, int $venueId) => ChannelAccess::venue($user, $organizationId, $venueId, 'hall.view'));

// Alerts for the dashboard: owner and manager (the people who manage rules and escalations).
Broadcast::channel('org.{organizationId}.venue.{venueId}.alerts', fn (User $user, int $organizationId, int $venueId) => ChannelAccess::venue($user, $organizationId, $venueId, 'rules.manage'));

// Personal notifications of a waiter / any user.
Broadcast::channel('user.{userId}', fn (User $user, int $userId) => $user->id === $userId);
