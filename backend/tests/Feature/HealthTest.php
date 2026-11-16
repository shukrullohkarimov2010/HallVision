<?php

it('reports ok when the database answers', function () {
    $this->getJson('/api/v1/health')
        ->assertOk()
        ->assertExactJson(['data' => ['status' => 'ok', 'db' => true]]);
});

it('degrades with 503 when the database is unreachable', function () {
    $default = config('database.default');
    config([
        'database.connections.unreachable' => ['host' => '127.0.0.1', 'port' => 1] + config("database.connections.$default"),
        'database.default' => 'unreachable',
    ]);

    try {
        $this->getJson('/api/v1/health')->assertStatus(503)->assertJsonPath('data.status', 'degraded')->assertJsonPath('data.db', false);
    } finally {
        config(['database.default' => $default]); // the test transaction is rolled back on the real connection
    }
});
