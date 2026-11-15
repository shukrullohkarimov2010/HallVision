<?php

it('reports ok with the database and Redis when Redis is in use', function () {
    config(['cache.default' => 'redis']);

    $res = $this->getJson('/api/v1/health');

    expect($res->json('data.db'))->toBeTrue();
    expect($res->json('data.redis'))->toBeBool();
});

it('does not require Redis when cache, queue and session do not use it', function () {
    config(['cache.default' => 'file', 'queue.default' => 'sync', 'session.driver' => 'file', 'database.redis.default.port' => 6391]);

    $this->getJson('/api/v1/health')
        ->assertOk()
        ->assertJsonPath('data.status', 'ok')
        ->assertJsonPath('data.db', true)
        ->assertJsonPath('data.redis', null);
});

it('degrades with 503 when Redis is in use but unreachable', function () {
    config(['cache.default' => 'redis', 'database.redis.default.port' => 6391, 'database.redis.default.read_write_timeout' => 1]);
    app('redis')->purge();

    $this->getJson('/api/v1/health')->assertStatus(503)->assertJsonPath('data.redis', false);
});
