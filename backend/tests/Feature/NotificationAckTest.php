<?php

use App\Enums\AckAction;
use App\Enums\Role;
use App\Events\Broadcasting\AlertRaised;
use App\Events\Broadcasting\AlertResolved;
use App\Events\Broadcasting\NotificationCreated;
use App\Models\Notification;
use App\Models\Table;
use App\Models\TableEvent;
use App\Models\TableSession;
use App\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Tests\Support\FakeChannel;

/*
 * docs/03 section 7: accepted | on_my_way | false_alarm and their side effects. The helpers nrWorld(), nrUser(),
 * nrHeaders(), nrShift(), nrTable(), nrWait(), nrRows() and nrTick() come from NotificationRulesTest.php.
 */
beforeEach(function () {
    $this->fcm = new FakeChannel;
    $this->app->instance('notifications.channel.fcm', $this->fcm);
    $this->app->instance('notifications.channel.webpush', new FakeChannel);
    Event::fake([AlertRaised::class, AlertResolved::class, NotificationCreated::class]);
});

/** A table waiting since base+300 with one alert to its waiter; returns [org, venue, table, waiter, manager, alert row]. */
function ackWorld(): array
{
    $base = CarbonImmutable::parse(NR_BASE);
    [$org, $venue] = nrWorld();
    $table = nrTable($venue, ['number' => 'T02']);
    $waiter = nrUser($org, Role::Waiter, $venue, 'w');
    $manager = nrUser($org, Role::Manager, $venue, 'm');
    nrShift($waiter, $venue, $table);
    nrWait($table, $base);

    return [$org, $venue, $table, $waiter, $manager, nrRows()->first()];
}

describe('POST /notifications/{id}/ack', function () {
    it('accepted: starts the service, records the waiter, resolves the alert and stops repeats', function () {
        [$org, , $table, $waiter, $manager, $row] = ackWorld();
        $base = CarbonImmutable::parse(NR_BASE);
        $this->travelTo($base->addSeconds(342));

        $res = $this->postJson("/api/v1/notifications/{$row->id}/ack", ['action' => 'accepted'], nrHeaders($waiter, $org))->assertOk();

        expect($res->json('data'))->toBe(['id' => $row->id, 'acknowledged_at' => '2026-11-15T14:05:42Z', 'ack_action' => 'accepted', 'response_seconds' => 42]);
        $t = Table::withoutGlobalScopes()->find($table->id);
        $session = TableSession::withoutGlobalScopes()->find($t->current_session_id);
        expect($t->status->value)->toBe('serving')->and($session->waiter_user_id)->toBe($waiter->id)
            ->and($session->first_service_at->format('Y-m-d H:i:s'))->toBe('2026-11-15 14:05:42')->and($session->wait_seconds)->toBe(342)
            ->and(isset(Notification::withoutGlobalScopes()->find($row->id)->data['resolved_at']))->toBeTrue();
        Event::assertDispatched(AlertResolved::class);

        $ack = TableEvent::withoutGlobalScopes()->where('type', 'notification.ack')->firstOrFail();
        expect($ack->user_id)->toBe($waiter->id)->and($ack->source->value)->toBe('app')->and($ack->table_id)->toBe($table->id)
            ->and($ack->payload)->toMatchArray(['notification_id' => $row->id, 'action' => 'accepted', 'response_seconds' => 42, 'notification_type' => 'wait_exceeded']);

        nrTick($base->addSeconds(2000)); // no repeats, no escalation
        expect(nrRows())->toHaveCount(1);
        $this->travelBack();
    });

    it('accepted on a table that is already being served only records the waiter', function () {
        [$org, , $table, $waiter, , $row] = ackWorld();
        $base = CarbonImmutable::parse(NR_BASE);
        Tenant::withoutScope(function () use ($table) {
            Table::whereKey($table->id)->update(['status' => 'serving']);
            TableSession::whereKey(Table::find($table->id)->current_session_id)->update(['waiter_user_id' => null]);
        });
        $this->travelTo($base->addSeconds(320));

        $this->postJson("/api/v1/notifications/{$row->id}/ack", ['action' => 'accepted'], nrHeaders($waiter, $org))->assertOk();

        $t = Table::withoutGlobalScopes()->find($table->id);
        expect($t->status->value)->toBe('serving')->and(TableSession::withoutGlobalScopes()->find($t->current_session_id)->waiter_user_id)->toBe($waiter->id);
        $this->travelBack();
    });

    it('on_my_way: the table stays waiting, repeats for this person pause for 120 s', function () {
        [$org, , $table, $waiter, , $row] = ackWorld();
        $base = CarbonImmutable::parse(NR_BASE);
        $this->travelTo($base->addSeconds(470));

        $this->postJson("/api/v1/notifications/{$row->id}/ack", ['action' => 'on_my_way'], nrHeaders($waiter, $org))->assertOk()->assertJsonPath('data.response_seconds', 170);

        expect(Table::withoutGlobalScopes()->find($table->id)->status->value)->toBe('waiting');
        nrTick($base->addSeconds(480));
        expect(nrRows(['user_id' => $waiter->id]))->toHaveCount(1);   // due, but paused until +590
        nrTick($base->addSeconds(591));
        expect(nrRows(['user_id' => $waiter->id]))->toHaveCount(2);   // the next repeat is a new notification that can be acknowledged again
        $this->travelBack();
    });

    it('false_alarm: flags the event and the session, stops repeats and escalation, keeps the status', function () {
        [$org, , $table, $waiter, $manager, $row] = ackWorld();
        $base = CarbonImmutable::parse(NR_BASE);
        $this->travelTo($base->addSeconds(330));

        $this->postJson("/api/v1/notifications/{$row->id}/ack", ['action' => 'false_alarm'], nrHeaders($waiter, $org))->assertOk()->assertJsonPath('data.ack_action', 'false_alarm');

        $event = TableEvent::withoutGlobalScopes()->find($row->event_id);
        $session = TableSession::withoutGlobalScopes()->find($event->session_id);
        expect($event->payload['false_alarm'])->toBeTrue()->and($session->flags['false_alarm'])->toBeTrue()
            ->and(Table::withoutGlobalScopes()->find($table->id)->status->value)->toBe('waiting');

        nrTick($base->addSeconds(2000));
        expect(nrRows())->toHaveCount(1)->and(nrRows(['user_id' => $manager->id]))->toHaveCount(0);
        $this->travelBack();
    });

    it('answers 409 to a second acknowledgement', function () {
        [$org, , , $waiter, , $row] = ackWorld();
        $h = nrHeaders($waiter, $org);

        $this->postJson("/api/v1/notifications/{$row->id}/ack", ['action' => 'on_my_way'], $h)->assertOk();
        $this->postJson("/api/v1/notifications/{$row->id}/ack", ['action' => 'accepted'], $h)->assertStatus(409)->assertJsonPath('error.code', 'conflict');
        expect(Notification::withoutGlobalScopes()->find($row->id)->ack_action)->toBe(AckAction::OnMyWay);
        $this->travelBack();
    });

    it('validates the action and hides other people\'s notifications', function () {
        [$org, $venue, , $waiter, $manager, $row] = ackWorld();
        [$otherOrg] = nrWorld();
        $stranger = nrUser($otherOrg, Role::Owner);

        $this->postJson("/api/v1/notifications/{$row->id}/ack", ['action' => 'maybe'], nrHeaders($waiter, $org))->assertStatus(422);
        $this->postJson("/api/v1/notifications/{$row->id}/ack", [], nrHeaders($waiter, $org))->assertStatus(422);
        $this->postJson("/api/v1/notifications/{$row->id}/ack", ['action' => 'accepted'], nrHeaders($manager, $org))->assertNotFound(); // a colleague's
        $this->postJson("/api/v1/notifications/{$row->id}/ack", ['action' => 'accepted'], nrHeaders($stranger, $otherOrg))->assertNotFound();
        $this->postJson('/api/v1/notifications/00000000-0000-0000-0000-000000000000/ack', ['action' => 'accepted'], nrHeaders($waiter, $org))->assertNotFound();
        $this->postJson("/api/v1/notifications/{$row->id}/ack", ['action' => 'accepted'])->assertUnauthorized();
        expect(Notification::withoutGlobalScopes()->find($row->id)->acknowledged_at)->toBeNull();
        $this->travelBack();
    });
});

describe('GET /notifications', function () {
    it('lists the own notifications, newest first; unread=1 hides acknowledged, resolved and suppressed ones', function () {
        [$org, $venue, , $waiter, $manager, $row] = ackWorld();
        $base = CarbonImmutable::parse(NR_BASE);
        nrTick($base->addSeconds(480)); // a repeat
        $other = nrTable($venue, ['number' => 'T09', 'status' => 'waiting']);
        $this->travelTo($base->addSeconds(1200));
        Tenant::withoutScope(fn () => Notification::create([
            'organization_id' => $org->id, 'venue_id' => $venue->id, 'user_id' => $waiter->id, 'table_id' => $other->id, 'type' => 'wait_exceeded',
            'title' => 'internal', 'body' => 'b', 'data' => ['kind' => 'alert'], 'channel' => 'fcm', 'status' => 'suppressed', 'error' => 'quota',
        ]));
        $h = nrHeaders($waiter, $org);

        $all = $this->getJson('/api/v1/notifications', $h)->assertOk()->json('data');
        expect(collect($all)->pluck('repeat_no')->all())->toBe([1, 0])
            ->and($all[0])->toHaveKeys(['id', 'type', 'title', 'body', 'table_id', 'data', 'status', 'sent_at', 'acknowledged_at', 'ack_action', 'repeat_no'])
            ->and($all[0]['title'])->toBe('Стол T02: всё ещё ждут');

        $this->postJson("/api/v1/notifications/{$row->id}/ack", ['action' => 'on_my_way'], $h)->assertOk();
        expect(collect($this->getJson('/api/v1/notifications?unread=1', $h)->json('data'))->pluck('repeat_no')->all())->toBe([1]);

        $this->getJson('/api/v1/notifications', nrHeaders($manager, $org))->assertOk()->assertJsonCount(0, 'data'); // only own ones
        $this->travelBack();
    });
});
