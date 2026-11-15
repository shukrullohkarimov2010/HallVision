# -*- coding: utf-8 -*-
p = 'backend/app/Services/Tables/TableStateMachine.php'
s = open(p, encoding='utf-8', newline='').read()
crlf = '\r\n' in s
s = s.replace('\r\n', '\n')

old = """        if (! in_array($st->status, [TableStatus::Seated, TableStatus::Waiting], true) || $st->session === null || $st->staffSince === null) {
            return;
        }
        if ($this->elapsed($o->occurredAt, $st->staffSince) < $t->serveConfirm) {"""
new = """        if (! in_array($st->status, [TableStatus::Seated, TableStatus::Waiting], true) || $st->session === null || $st->staffSince === null) {
            return;
        }
        if ($st->emptySince !== null) { // a waiter at an already empty table is clearing it, not serving guests
            return;
        }
        if ($this->elapsed($o->occurredAt, $st->staffSince) < $t->serveConfirm) {"""
assert old in s
s = s.replace(old, new)

old = """        $left = $st->emptySince;
        $session = $st->session;
        $from = $st->status;
        $session->leftAt = $left;"""
new = """        $left = $st->emptySince;
        $session = $st->session;
        $from = $st->status;
        if ($session->firstServiceAt !== null && $session->firstServiceAt->gt($left)) {
            // e.g. a waiter pressed "accepted" after the guests had already walked away: service cannot follow departure
            $session->firstServiceAt = $left;
            $session->waitSeconds = $this->duration($session->seatedAt, $left);
        }
        $session->leftAt = $left;"""
assert old in s
s = s.replace(old, new)

if crlf:
    s = s.replace('\n', '\r\n')
open(p, 'w', encoding='utf-8', newline='').write(s)
print('ok')
