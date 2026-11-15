<?php

it('reports ok for db and redis', function () {
    $this->getJson('/api/v1/health')
        ->assertOk()
        ->assertExactJson(['data' => ['status' => 'ok', 'db' => true, 'redis' => true]]);
});

it('serves the OpenAPI docs page', function () {
    $this->get('/docs/api')->assertOk();
});
