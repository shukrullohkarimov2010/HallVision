<?php

use App\Enums\EventSource;
use App\Enums\TableStatus;
use App\Services\Tables\FsmSession;
use App\Services\Tables\Observation;
use App\Services\Tables\TableFsmState;
use App\Services\Tables\VenueThresholds;
use Tests\Support\FsmSim;

/**
 * docs/08 section 3: C01..C38 (C25-C28 need the database and live in ObservationIngestTest; C29 belongs to the
 * notification engine, T22). Times are seconds from the scenario start.
 */
function sim(?VenueThresholds $th = null, TableStatus $status = TableStatus::Free): FsmSim
{
    return new FsmSim($th ?? new VenueThresholds, $status);
}

describe('free -> seated (#1)', function () {
    it('C01: nobody at the table for 60 s stays free without events', function () {
        $s = sim()->run(0, 60, g: 0);

        expect($s->status())->toBe(TableStatus::Free)->and($s->events)->toBe([])->and($s->session())->toBeNull();
    });

    it('C02: a 15 s visit is ignored', function () {
        $s = sim()->run(0, 15, g: 2)->run(16, 60, g: 0);

        expect($s->status())->toBe(TableStatus::Free)->and($s->session())->toBeNull()->and($s->events)->toBe([]);
    });

    it('C03: guests for 20 s seat the table; seated_at is the start of the presence', function () {
        $s = sim()->run(0, 19, g: 2);
        expect($s->status())->toBe(TableStatus::Free);

        $s->obs(20, g: 2);
        expect($s->status())->toBe(TableStatus::Seated)
            ->and($s->sec($s->session()->seatedAt))->toBe(0.0)
            ->and($s->types())->toBe(['table.seated'])
            ->and($s->sec($s->events[0]->occurredAt))->toBe(0.0)
            ->and($s->events[0]->from)->toBe(TableStatus::Free)->and($s->events[0]->to)->toBe(TableStatus::Seated)
            ->and($s->events[0]->cameraId)->toBe(11)->and($s->events[0]->source)->toBe(EventSource::Ai);
    });

    it('seats from the first observation of an uninterrupted presence, even when it starts later', function () {
        $s = sim()->run(0, 30, g: 0)->run(31, 51, g: 3);

        expect($s->status())->toBe(TableStatus::Seated)->and($s->sec($s->session()->seatedAt))->toBe(31.0);
    });

    it('C32: one person who is staff does not seat the table', function () {
        $s = sim()->run(0, 60, g: 0, s: 1);

        expect($s->status())->toBe(TableStatus::Free)->and($s->events)->toBe([]);
    });

    it('C38: an empty table with staff (cleaning) stays free', function () {
        $s = sim()->run(0, 60, g: 0, s: 2);

        expect($s->status())->toBe(TableStatus::Free)->and($s->events)->toBe([]);
    });

    it('treats a reserved table like a free one once guests sit', function () {
        $s = sim(null, TableStatus::Reserved)->run(0, 20, g: 2);

        expect($s->status())->toBe(TableStatus::Seated)->and($s->events[0]->from)->toBe(TableStatus::Reserved);
    });
});

describe('seated -> waiting / serving (#2, #3, #4)', function () {
    it('C04: nobody comes for 300 s -> waiting with wait_exceeded', function () {
        $s = sim()->seated()->run(21, 299, g: 2);
        expect($s->status())->toBe(TableStatus::Seated);

        $s->obs(300, g: 2);
        expect($s->status())->toBe(TableStatus::Waiting)
            ->and($s->types())->toBe(['table.seated', 'table.wait_exceeded'])
            ->and($s->session()->flag('wait_exceeded'))->toBeTrue()
            ->and($s->sec($s->events[1]->occurredAt))->toBe(300.0)
            ->and($s->events[1]->payload['threshold_sec'])->toBe(300);
    });

    it('C05: staff for 3 s -> serving, first_service_at is where the staff appeared, no wait_exceeded', function () {
        $s = sim()->run(0, 99, g: 2)->run(100, 102, g: 2, s: 1);
        expect($s->status())->toBe(TableStatus::Seated);

        $s->obs(103, g: 2, s: 1);
        expect($s->status())->toBe(TableStatus::Serving)
            ->and($s->sec($s->session()->firstServiceAt))->toBe(100.0)
            ->and($s->session()->waitSeconds)->toBe(100)
            ->and($s->types())->toBe(['table.seated', 'table.service_started'])
            ->and($s->session()->flag('wait_exceeded'))->toBeFalse();
    });

    it('C06: staff for only 2 s is not enough', function () {
        $s = sim()->run(0, 99, g: 2)->run(100, 102, g: 2, s: 1)->run(103, 150, g: 2);

        expect($s->status())->toBe(TableStatus::Seated)->and($s->session()->firstServiceAt)->toBeNull();
    });

    it('C07: staff after the wait threshold -> serving, wait_seconds counts the whole wait, the alert is resolved', function () {
        $s = sim()->seated()->run(21, 399, g: 2)->run(400, 403, g: 2, s: 1);

        expect($s->status())->toBe(TableStatus::Serving)
            ->and($s->session()->waitSeconds)->toBe(400)
            ->and($s->types())->toBe(['table.seated', 'table.wait_exceeded', 'table.service_started'])
            ->and($s->events[2]->from)->toBe(TableStatus::Waiting)
            ->and($s->events[2]->payload['was_waiting'])->toBeTrue()
            ->and($s->session()->flag('wait_exceeded'))->toBeTrue();
    });

    it('serves immediately when staff was already at the table when the guests were confirmed', function () {
        $s = sim()->run(0, 20, g: 2, s: 1); // C33: people=3, staff=1 -> guests=2

        expect($s->status())->toBe(TableStatus::Serving)
            ->and($s->session()->guestsPeak)->toBe(2)
            ->and($s->session()->waitSeconds)->toBe(0)
            ->and($s->sec($s->session()->firstServiceAt))->toBe(0.0);
    });

    it('staff next to an empty table (guests already leaving) is not service', function () {
        $s = sim()->seated()->run(21, 40, g: 2)->run(41, 60, g: 0, s: 1);

        expect($s->status())->toBe(TableStatus::Seated)->and($s->session()->firstServiceAt)->toBeNull();

        $s->run(61, 101, g: 0, s: 0, w: true);
        expect($s->status())->toBe(TableStatus::Cleaning)->and($s->session()->flag('never_served'))->toBeTrue();
    });

    it('an interrupted staff visit restarts the 3 s countdown', function () {
        $s = sim()->seated()->run(21, 22, g: 2, s: 1);
        $s->obs(23, g: 2);
        $s->run(24, 26, g: 2, s: 1);
        expect($s->status())->toBe(TableStatus::Seated);

        $s->obs(27, g: 2, s: 1);
        expect($s->status())->toBe(TableStatus::Serving)->and($s->sec($s->session()->firstServiceAt))->toBe(24.0);
    });
});

describe('leaving (#5, #6)', function () {
    it('C08: guests away for 59 s and back stay serving and the countdown restarts', function () {
        $s = sim()->serving()->run(31, 90, g: 0);
        expect($s->status())->toBe(TableStatus::Serving);

        $s->obs(91, g: 2);
        expect($s->status())->toBe(TableStatus::Serving)->and($s->state->emptySince)->toBeNull();
    });

    it('C09: guests gone 60 s with dishes -> cleaning; left_at is the start of the absence', function () {
        $s = sim()->serving()->run(31, 90, g: 0, w: true);
        expect($s->status())->toBe(TableStatus::Serving); // 59 s are not enough
        $s->obs(91, g: 0, w: true);

        expect($s->status())->toBe(TableStatus::Cleaning)
            ->and($s->sec($s->session()->leftAt))->toBe(31.0)
            ->and($s->session()->serviceSeconds)->toBe(31)
            ->and($s->sec($s->session()->cleaningStartedAt))->toBe(31.0)
            ->and($s->session()->closedAt)->toBeNull()
            ->and(array_slice($s->types(), -2))->toBe(['table.guests_left', 'table.cleaning_started']);
    });

    it('C10: guests gone 60 s and the table is clear -> straight to free, session closed', function () {
        $s = sim()->serving()->run(31, 91, g: 0, w: false);

        expect($s->status())->toBe(TableStatus::Free)
            ->and($s->session())->toBeNull()
            ->and($s->closed)->toHaveCount(1)
            ->and($s->sec($s->closed[0]->cleanedAt))->toBe(31.0)
            ->and($s->closed[0]->turnoverSeconds)->toBe(0)
            ->and($s->closed[0]->closedAt)->not->toBeNull()
            ->and(array_slice($s->types(), -2))->toBe(['table.guests_left', 'table.cleaned']);
    });

    it('C11: with use_tableware=false dishes are ignored -> cleaning', function () {
        $s = sim(new VenueThresholds(useTableware: false))->serving()->run(31, 91, g: 0, w: false);

        expect($s->status())->toBe(TableStatus::Cleaning);
    });

    it('treats unknown dishes as "not proven clean"', function () {
        $s = sim()->serving()->run(31, 91, g: 0, w: null);

        expect($s->status())->toBe(TableStatus::Cleaning);
    });

    it('C36: guests who come back after 50 s restart the countdown from their next departure', function () {
        $s = sim()->serving()->run(31, 80, g: 0)->run(81, 90, g: 2)->run(91, 150, g: 0);
        expect($s->status())->toBe(TableStatus::Serving);

        $s->obs(151, g: 0);
        expect($s->status())->toBe(TableStatus::Cleaning)->and($s->sec($s->session()->leftAt))->toBe(91.0);
    });

    it('marks a session that left without being served', function () {
        $s = sim()->seated()->run(21, 100, g: 2)->run(101, 161, g: 0, w: true);

        expect($s->status())->toBe(TableStatus::Cleaning)
            ->and($s->session()->flag('never_served'))->toBeTrue()
            ->and($s->session()->waitSeconds)->toBe(101);
    });

    it('can leave from the waiting status', function () {
        $s = sim()->seated()->run(21, 310, g: 2)->run(311, 371, g: 0, w: true);

        expect($s->status())->toBe(TableStatus::Cleaning)->and($s->session()->flag('wait_exceeded'))->toBeTrue();
    });
});

describe('cleaning (#7, #8)', function () {
    it('C12: dishes gone for 30 s -> free; cleaning and turnover times filled; session closed', function () {
        $s = sim()->cleaning()->run(92, 122, w: false);

        expect($s->status())->toBe(TableStatus::Free)
            ->and($s->session())->toBeNull()
            ->and($s->closed)->toHaveCount(1)
            ->and($s->sec($s->closed[0]->cleanedAt))->toBe(122.0)   // 92 + 30
            ->and($s->closed[0]->cleaningSeconds)->toBe(91)         // 122 - 31
            ->and($s->closed[0]->turnoverSeconds)->toBe(91)
            ->and(array_slice($s->types(), -1))->toBe(['table.cleaned']);
    });

    it('C13: dishes back after 20 s keep the table in cleaning', function () {
        $s = sim()->cleaning()->run(92, 112, w: false)->run(113, 200, w: true);

        expect($s->status())->toBe(TableStatus::Cleaning)->and($s->closed)->toBe([]);
    });

    it('C14: without tableware tracking, a waiter for 10 s and 30 s of absence -> free', function () {
        $s = sim(new VenueThresholds(useTableware: false))->serving()->run(31, 91, g: 0)->run(92, 102, s: 1);
        expect($s->status())->toBe(TableStatus::Cleaning);

        $s->run(103, 132, s: 0);
        expect($s->status())->toBe(TableStatus::Cleaning);

        $s->obs(133, s: 0);
        expect($s->status())->toBe(TableStatus::Free)->and($s->closed)->toHaveCount(1);
    });

    it('C15: a waiter for only 5 s does not count', function () {
        $s = sim(new VenueThresholds(useTableware: false))->serving()->run(31, 91, g: 0)->run(92, 97, s: 1)->run(98, 300, s: 0);

        expect($s->status())->toBe(TableStatus::Cleaning);
    });

    it('a returning waiter restarts the absence countdown', function () {
        $s = sim(new VenueThresholds(useTableware: false))->serving()->run(31, 91, g: 0)->run(92, 102, s: 1)->run(103, 120, s: 0)->run(121, 123, s: 1)->run(124, 150, s: 0);

        expect($s->status())->toBe(TableStatus::Cleaning);
        $s->run(151, 160, s: 0);
        expect($s->status())->toBe(TableStatus::Free);
    });

    it('C16: new guests for 20 s during cleaning -> new session, the old one closed uncleaned', function () {
        $s = sim()->cleaning()->run(92, 112, g: 2);

        expect($s->status())->toBe(TableStatus::Seated)
            ->and($s->closed)->toHaveCount(1)
            ->and($s->closed[0]->cleanedAt)->toBeNull()
            ->and($s->closed[0]->closedAt)->not->toBeNull()
            ->and($s->sec($s->session()->seatedAt))->toBe(92.0)
            ->and($s->session()->id)->toBeNull()
            ->and(array_slice($s->types(), -1))->toBe(['table.seated']);
    });

    it('a short guest visit during cleaning does not interrupt it', function () {
        $s = sim()->cleaning()->run(92, 100, g: 2)->run(101, 140, g: 0, w: false);

        expect($s->status())->toBe(TableStatus::Free);
    });
});

describe('unknown (#9, #10)', function () {
    it('C17: no observations for 45 s -> unknown, the previous status is remembered', function () {
        $s = sim()->seated();
        $s->tick(64);
        expect($s->status())->toBe(TableStatus::Seated);

        $s->tick(65);
        expect($s->status())->toBe(TableStatus::Unknown)
            ->and($s->state->statusBeforeUnknown)->toBe(TableStatus::Seated)
            ->and(array_slice($s->types(), -1))->toBe(['table.unknown'])
            ->and($s->sec($s->events[1]->occurredAt))->toBe(65.0)
            ->and($s->events[1]->source)->toBe(EventSource::System);
    });

    it('is detected at lastObs + 45 s however late the tick runs', function () {
        $s = sim()->seated();
        $s->tick(500);

        expect($s->status())->toBe(TableStatus::Unknown)
            ->and($s->sec($s->events[1]->occurredAt))->toBe(65.0)   // not 500
            ->and($s->session()->flag('wait_exceeded'))->toBeFalse(); // 300 s of the wait had not yet passed at 65
    });

    it('C18: observation after unknown restores the status; the session and seated_at are unchanged', function () {
        $s = sim()->seated();
        $seated = $s->session()->seatedAt;
        $s->tick(65)->state;
        $s->obs(80, g: 2);

        expect($s->status())->toBe(TableStatus::Seated)
            ->and($s->session()->seatedAt->equalTo($seated))->toBeTrue()
            ->and($s->types())->toBe(['table.seated', 'table.unknown', 'table.recovered'])
            ->and($s->events[2]->payload['previous_status'])->toBe('seated');
    });

    it('C19: unknown after free + guests for 20 s -> a new session', function () {
        $s = sim()->run(0, 10, g: 0);
        $s->tick(60);
        expect($s->status())->toBe(TableStatus::Unknown);

        $s->run(100, 119, g: 2);
        expect($s->status())->toBe(TableStatus::Free);
        $s->obs(120, g: 2);

        expect($s->status())->toBe(TableStatus::Seated)->and($s->sec($s->session()->seatedAt))->toBe(100.0)
            ->and($s->types())->toBe(['table.unknown', 'table.recovered', 'table.seated']);
    });

    it('C20: unknown after serving + guests gone 60 s with dishes -> cleaning', function () {
        $s = sim()->serving();
        $s->tick(80);
        expect($s->status())->toBe(TableStatus::Unknown)->and($s->state->statusBeforeUnknown)->toBe(TableStatus::Serving);

        $s->run(200, 259, g: 0, w: true);
        expect($s->status())->toBe(TableStatus::Serving);
        $s->obs(260, g: 0, w: true);

        expect($s->status())->toBe(TableStatus::Cleaning)->and($s->sec($s->session()->leftAt))->toBe(200.0);
    });

    it('goes unknown when the camera is offline, immediately', function () {
        $s = sim()->seated();
        $s->tick(25, cameraOffline: true);

        expect($s->status())->toBe(TableStatus::Unknown)->and($s->events[1]->payload['reason'])->toBe('camera_offline');
    });

    it('never goes unknown twice and does nothing while unknown', function () {
        $s = sim()->seated();
        $s->tick(65);
        $s->tick(100);
        $s->tick(10000);

        expect($s->types())->toBe(['table.seated', 'table.unknown']);
    });

    it('a table that has never been observed is not turned into unknown again by manual state', function () {
        $s = sim(null, TableStatus::Unknown);
        $s->tick(100);

        expect($s->status())->toBe(TableStatus::Unknown)->and($s->events)->toBe([]);
    });

    it('does not recover on a low-confidence observation', function () {
        $s = sim()->seated();
        $s->tick(65);
        $s->obs(70, g: 2, conf: 0.3);

        expect($s->status())->toBe(TableStatus::Unknown);
    });
});

describe('late and unreliable observations', function () {
    it('C21: an observation older than the last one is dropped and counted', function () {
        $s = sim()->run(0, 10, g: 2);
        $before = $s->state->toCounters();

        $r = $s->obs(5, g: 0);

        expect($r->dropped)->toBeTrue()
            ->and($s->state->lateDropped)->toBe(1)
            ->and($s->state->presenceSince)->not->toBeNull()
            ->and($s->state->lastObsAt->equalTo($s->at(10)))->toBeTrue()
            ->and($s->state->toCounters()['presence_since'])->toBe($before['presence_since']);
    });

    it('accepts an observation with exactly the same time (idempotent)', function () {
        $s = sim()->run(0, 10, g: 2);
        $r = $s->obs(10, g: 2);

        expect($r->dropped)->toBeFalse()->and($s->state->lateDropped)->toBe(0);
    });

    it('C22: low-confidence observations cannot switch the status', function () {
        $s = sim()->serving()->run(31, 150, g: 0, conf: 0.3);

        expect($s->status())->toBe(TableStatus::Serving)->and($s->state->emptySince)->toBeNull();
    });

    it('accepts confidence exactly 0.4', function () {
        $s = sim()->run(0, 20, g: 2, conf: 0.4);

        expect($s->status())->toBe(TableStatus::Seated);
    });

    it('still counts a low-confidence observation as proof of life', function () {
        $s = sim()->seated()->run(21, 120, g: 2, conf: 0.2, step: 10);
        $s->tick(150);

        expect($s->status())->toBe(TableStatus::Seated);
    });

    it('ignores occluded observations like low-confidence ones', function () {
        $s = sim()->serving();
        for ($t = 31; $t <= 150; $t++) {
            $s->obs($t, g: 0, occluded: true);
        }

        expect($s->status())->toBe(TableStatus::Serving);
    });
});

describe('manual actions (#11) and app actions', function () {
    it('C23: manual free closes the session as manual and holds for manual_hold_sec', function () {
        $s = sim()->seated()->run(21, 100, g: 2);
        $s->manual(100, TableStatus::Free, user: 5);

        expect($s->status())->toBe(TableStatus::Free)
            ->and($s->closed)->toHaveCount(1)
            ->and($s->closed[0]->flag('manual'))->toBeTrue()
            ->and($s->closed[0]->closedAt)->not->toBeNull()
            ->and($s->session())->toBeNull()
            ->and($s->sec($s->state->lockedUntil))->toBe(220.0);

        // guests at t=160 (inside the hold) change nothing
        $s->run(160, 200, g: 3);
        expect($s->status())->toBe(TableStatus::Free)->and($s->session())->toBeNull();

        // after the hold they must again be there for 20 s
        $s->run(221, 240, g: 3);
        expect($s->status())->toBe(TableStatus::Free);
        $s->obs(241, g: 3);
        expect($s->status())->toBe(TableStatus::Seated)->and($s->sec($s->session()->seatedAt))->toBe(221.0)->and($s->closed)->toHaveCount(1);
        expect(array_slice($s->types(), -2))->toBe(['table.status_manual', 'table.seated']);
    });

    it('C24: manual serving of a waiting table fills first_service_at and the waiter', function () {
        $s = sim()->seated()->run(21, 399, g: 2);
        expect($s->status())->toBe(TableStatus::Waiting);

        $s->manual(400, TableStatus::Serving, user: 7);

        expect($s->status())->toBe(TableStatus::Serving)
            ->and($s->sec($s->session()->firstServiceAt))->toBe(400.0)
            ->and($s->session()->waiterUserId)->toBe(7)
            ->and($s->session()->waitSeconds)->toBe(400)
            ->and($s->events[array_key_last($s->events)]->type->value)->toBe('table.status_manual')
            ->and($s->events[array_key_last($s->events)]->userId)->toBe(7)
            ->and($s->events[array_key_last($s->events)]->source)->toBe(EventSource::Manual);
    });

    it('C23b: a manual change is held, automatic leaving does not apply during the hold', function () {
        $s = sim()->serving();
        $s->manual(40, TableStatus::Serving, user: 1); // same status: only extends the hold
        $s->run(41, 150, g: 0, w: true);

        expect($s->status())->toBe(TableStatus::Serving)->and($s->closed)->toBe([]);
    });

    it('manual cleaning keeps the session open; manual free after cleaning confirms the cleaning', function () {
        $s = sim()->serving();
        $s->manual(40, TableStatus::Cleaning, user: 2);

        expect($s->status())->toBe(TableStatus::Cleaning)->and($s->session())->not->toBeNull()
            ->and($s->sec($s->session()->leftAt))->toBe(40.0)->and($s->session()->serviceSeconds)->toBe(40);

        $s->manual(100, TableStatus::Free, user: 2);
        expect($s->status())->toBe(TableStatus::Free)
            ->and($s->closed[0]->cleaningSeconds)->toBe(60)
            ->and($s->sec($s->closed[0]->cleanedAt))->toBe(100.0);
    });

    it('manual serving of a free table opens a manual session', function () {
        $s = sim();
        $s->manual(10, TableStatus::Serving, user: 3);

        expect($s->status())->toBe(TableStatus::Serving)->and($s->session()->source)->toBe('manual')
            ->and($s->session()->waiterUserId)->toBe(3)->and($s->session()->waitSeconds)->toBe(0);
    });

    it('manual reserved closes an open session and behaves like free afterwards', function () {
        $s = sim()->seated();
        $s->manual(30, TableStatus::Reserved);

        expect($s->status())->toBe(TableStatus::Reserved)->and($s->session())->toBeNull()->and($s->closed)->toHaveCount(1);
    });

    it('refuses targets a person may not set', function (TableStatus $target) {
        $s = sim()->seated();
        $r = $s->manual(30, $target);

        expect($r->applied)->toBeFalse()->and($s->status())->toBe(TableStatus::Seated);
    })->with([TableStatus::Seated, TableStatus::Waiting, TableStatus::Unknown]);

    it('the app "service started" moves seated/waiting to serving at now, with the user', function () {
        $s = sim()->seated()->run(21, 100, g: 2);
        $s->serviceStarted(105, user: 9);

        expect($s->status())->toBe(TableStatus::Serving)
            ->and($s->sec($s->session()->firstServiceAt))->toBe(105.0)
            ->and($s->session()->waiterUserId)->toBe(9)
            ->and($s->events[array_key_last($s->events)]->source)->toBe(EventSource::App)
            ->and($s->state->lockedUntil)->toBeNull(); // not a manual hold
    });

    it('the app "service started" is refused in other statuses', function (TableStatus $status) {
        $r = (new FsmSim(new VenueThresholds, $status))->serviceStarted(5, 1);

        expect($r->applied)->toBeFalse();
    })->with([TableStatus::Free, TableStatus::Serving, TableStatus::Cleaning, TableStatus::Unknown]);

    it('the app "cleaned" closes a cleaning session', function () {
        $s = sim()->cleaning();
        $s->cleaned(120, user: 4);

        expect($s->status())->toBe(TableStatus::Free)->and($s->closed)->toHaveCount(1)
            ->and($s->closed[0]->cleaningSeconds)->toBe(89)->and($s->events[array_key_last($s->events)]->source)->toBe(EventSource::App);
        expect((new FsmSim(new VenueThresholds, TableStatus::Seated))->cleaned(5)->applied)->toBeFalse();
    });

    it('a manual hold does not stop the table from going unknown', function () {
        $s = sim()->serving();
        $s->manual(40, TableStatus::Serving);
        $s->tick(100);

        expect($s->status())->toBe(TableStatus::Unknown);
    });

    it('a manual change counts as a fresh reference for the unknown timer', function () {
        $s = sim(null, TableStatus::Unknown);
        $s->manual(1000, TableStatus::Free);
        $s->tick(1030);

        expect($s->status())->toBe(TableStatus::Free);
        $s->tick(1046);
        expect($s->status())->toBe(TableStatus::Unknown);
    });
});

describe('timers', function () {
    it('C30: long_stay fires once for serving after long_stay_sec', function () {
        $s = sim()->serving();
        $s->run(31, 5399, g: 2, step: 30);
        expect($s->types())->not->toContain('table.long_stay');

        $s->obs(5400, g: 2);
        $s->run(5410, 6000, g: 2, step: 30);
        $s->tick(6000);

        expect(array_count_values($s->types())['table.long_stay'])->toBe(1)
            ->and($s->session()->flag('long_stay'))->toBeTrue()
            ->and($s->status())->toBe(TableStatus::Serving);
    });

    it('C31: serving for 8 hours without change -> unknown with a system event; the session is closed as stale', function () {
        $s = sim()->serving();
        for ($t = 90; $t <= 28810; $t += 60) {
            $s->obs($t, g: 2);
        }
        $s->obs(28815, g: 2);
        expect($s->status())->toBe(TableStatus::Serving);

        $s->tick(28821);

        expect($s->status())->toBe(TableStatus::Unknown)
            ->and($s->closed)->toHaveCount(1)
            ->and($s->closed[0]->flag('stale'))->toBeTrue()
            ->and($s->events[array_key_last($s->events)]->type->value)->toBe('table.unknown')
            ->and($s->events[array_key_last($s->events)]->payload['reason'])->toBe('stale_serving')
            ->and($s->events[array_key_last($s->events)]->source)->toBe(EventSource::System)
            ->and($s->session())->toBeNull();

        // when the camera keeps reporting, the table recovers as free and a fresh session can start
        $s->run(28900, 28920, g: 2);
        expect($s->status())->toBe(TableStatus::Seated);
    });

    it('C34: a lowered wait threshold applies from the next tick', function () {
        $s = sim()->seated();
        $s->tick(40);
        $s->obs(41, g: 2);
        $s->th = new VenueThresholds(waitThreshold: 120);
        $s->tick(60);
        expect($s->status())->toBe(TableStatus::Seated);

        $s->obs(150, g: 2);
        expect($s->status())->toBe(TableStatus::Waiting)->and($s->sec($s->events[1]->occurredAt))->toBe(120.0);
    });

    it('C35: ticking twice after the threshold creates wait_exceeded once', function () {
        $s = sim()->seated();
        $s->obs(40, g: 2); // lastObs = 40: unknown would only start at 85
        $s->th = new VenueThresholds(waitThreshold: 30, unknownAfter: 100000);
        $s->tick(310);
        $s->tick(311);
        $s->tick(320);

        expect(array_count_values($s->types())['table.wait_exceeded'])->toBe(1)->and($s->status())->toBe(TableStatus::Waiting);
    });

    it('wait_exceeded is placed at the deadline, so a late tick and live observations agree', function () {
        $live = sim()->seated()->run(21, 320, g: 2);
        $late = sim()->seated();
        $late->th = new VenueThresholds(unknownAfter: 100000);
        $late->tick(1000);

        expect($live->sec($live->events[1]->occurredAt))->toBe(300.0)->and($late->sec($late->events[1]->occurredAt))->toBe(300.0);
    });
});

describe('guest statistics', function () {
    it('C37: guests_peak and the time-weighted guests_avg', function () {
        $s = sim()->run(0, 20, g: 2, step: 10);
        $s->obs(30, g: 4);
        $s->obs(40, g: 3);
        $s->obs(50, g: 3);
        $s->run(60, 120, g: 0, w: true, step: 10);

        expect($s->status())->toBe(TableStatus::Cleaning)
            ->and($s->session()->guestsPeak)->toBe(4)
            ->and($s->session()->guestsAvg)->toBe(2.7); // (2*30 + 4*10 + 3*10 + 3*10) / 60 = 2.67
    });

    it('does not let the leave countdown dilute the average', function () {
        $s = sim()->run(0, 100, g: 2, step: 10)->run(110, 400, g: 0, w: true, step: 10);

        expect($s->session()->guestsAvg)->toBe(2.0)->and($s->session()->guestsPeak)->toBe(2);
    });
});

describe('durations', function () {
    it('replaces negative durations (clock skew) with NULL', function () {
        $s = sim();
        // first_service_at before seated_at cannot come from the machine; force a manual action in the "past".
        $s->state->session = new FsmSession($s->at(100));
        $s->state->status = TableStatus::Seated;
        $s->manual(50, TableStatus::Serving, user: 1); // now (50) < seated_at (100)

        expect($s->session()->waitSeconds)->toBeNull();
    });

    it('replaces durations over 24 h with NULL', function () {
        $s = sim();
        $s->state->session = new FsmSession($s->at(0));
        $s->state->status = TableStatus::Seated;
        $s->manual(90000, TableStatus::Serving, user: 1);

        expect($s->session()->waitSeconds)->toBeNull();
    });
});

describe('purity and serialization', function () {
    it('does not mutate the state it is given', function () {
        $s = sim()->run(0, 10, g: 2);
        $before = serialize([$s->state->toCounters(), $s->state->status]);

        $s->fsm->apply($s->state, new Observation($s->at(30), 2, 0, null), $s->th);
        $s->fsm->tick($s->state, $s->at(500), $s->th);
        $s->fsm->manual($s->state, TableStatus::Cleaning, $s->at(40), $s->th);

        expect(serialize([$s->state->toCounters(), $s->state->status]))->toBe($before);
    });

    it('round-trips its counters through JSON', function () {
        $s = sim()->serving()->run(31, 60, g: 0);
        $json = json_decode(json_encode($s->state->toCounters(), JSON_THROW_ON_ERROR), true);
        $copy = TableFsmState::fromCounters($json);

        expect($copy->toCounters())->toEqual($s->state->toCounters())
            ->and($copy->emptySince->equalTo($s->state->emptySince))->toBeTrue();
        expect(TableFsmState::fromCounters(null)->toCounters()['late_dropped'])->toBe(0);
    });
});

describe('invariants (property based)', function () {
    it('keeps its invariants over 1000 random observation sequences', function () {
        mt_srand(20261115);
        $violations = [];

        for ($run = 0; $run < 1000; $run++) {
            $th = new VenueThresholds(
                seatConfirm: mt_rand(5, 30), leaveConfirm: mt_rand(10, 90), freeConfirm: mt_rand(5, 40), serveConfirm: mt_rand(1, 6),
                waitThreshold: mt_rand(60, 400), longStay: mt_rand(500, 3000), unknownAfter: mt_rand(20, 120), manualHold: mt_rand(30, 200),
                useTableware: (bool) mt_rand(0, 1),
            );
            $s = new FsmSim($th, TableStatus::Unknown);
            $t = 0.0;
            $guests = mt_rand(0, 4);

            for ($i = 0; $i < 120; $i++) {
                $t += mt_rand(1, 40) / (mt_rand(0, 9) === 0 ? 1 : 4);
                $roll = mt_rand(0, 99);
                if ($roll < 70) {
                    if (mt_rand(0, 4) === 0) {
                        $guests = max(0, min(8, $guests + mt_rand(-3, 3)));
                    }
                    $s->obs($t, $guests, mt_rand(0, 3) === 0 ? mt_rand(1, 2) : 0, [true, false, null][mt_rand(0, 2)], mt_rand(0, 9) === 0 ? 0.2 : 0.9, mt_rand(0, 14) === 0);
                } elseif ($roll < 90) {
                    $s->tick($t, mt_rand(0, 24) === 0);
                } elseif ($roll < 94) {
                    $s->obs($t - mt_rand(1, 100), $guests); // late
                } elseif ($roll < 97) {
                    $s->manual($t, [TableStatus::Free, TableStatus::Serving, TableStatus::Cleaning, TableStatus::Reserved][mt_rand(0, 3)], 1);
                } elseif ($roll < 99) {
                    $s->serviceStarted($t, 2);
                } else {
                    $s->cleaned($t, 3);
                }

                $check = function (string $what, bool $ok) use (&$violations, $run, $i) {
                    if (! $ok) {
                        $violations[] = "run $run step $i: $what";
                    }
                };
                $st = $s->state;
                $check('status enum', TableStatus::tryFrom($st->status->value) !== null);
                $occupied = in_array($st->status, [TableStatus::Seated, TableStatus::Waiting, TableStatus::Serving, TableStatus::Cleaning], true);
                // (a manual "cleaning" of an empty table legitimately has no session)
                $check('seated/waiting/serving need an open session', ! in_array($st->status, [TableStatus::Seated, TableStatus::Waiting, TableStatus::Serving], true) || $st->session !== null);
                $check('free/reserved has no open session', ! in_array($st->status, [TableStatus::Free, TableStatus::Reserved], true) || $st->session === null);
                $check('open session is not closed', $st->session === null || $st->session->closedAt === null);
                foreach (array_merge($s->closed, $st->session ? [$st->session] : []) as $sess) {
                    $check('left >= seated', $sess->leftAt === null || $sess->leftAt->gte($sess->seatedAt));
                    $check('first_service >= seated', $sess->firstServiceAt === null || $sess->firstServiceAt->gte($sess->seatedAt));
                    $check('first_service <= left', $sess->firstServiceAt === null || $sess->leftAt === null || $sess->firstServiceAt->lte($sess->leftAt));
                    $check('cleaned >= left', $sess->cleanedAt === null || $sess->leftAt === null || $sess->cleanedAt->gte($sess->leftAt));
                    $check('durations in range', collect([$sess->waitSeconds, $sess->serviceSeconds, $sess->cleaningSeconds, $sess->turnoverSeconds])->every(fn ($v) => $v === null || ($v >= 0 && $v <= 86400)));
                }
            }
            foreach ($s->closed as $sess) {
                if ($sess->closedAt === null) {
                    $violations[] = "run $run: closed session without closed_at";
                }
            }
            if (count($violations) > 20) {
                break;
            }
        }

        expect($violations)->toBe([]);
    });

    it('is deterministic: the same observations give the same final state', function () {
        $play = function (int $seed): array {
            mt_srand($seed);
            $s = new FsmSim(new VenueThresholds, TableStatus::Free);
            $t = 0;
            for ($i = 0; $i < 200; $i++) {
                $t += mt_rand(1, 15);
                $s->obs($t, mt_rand(0, 3), mt_rand(0, 1), [true, false][mt_rand(0, 1)]);
            }

            return [$s->status()->value, $s->types(), count($s->closed), $s->state->toCounters()];
        };

        expect($play(7))->toBe($play(7));
    });
});
