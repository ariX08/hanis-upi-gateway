<?php

namespace Tests\Feature;

use Tests\TestCase;

class RenderCronRunnerTest extends TestCase
{
    public function test_cron_runner_is_hidden_when_the_secret_is_not_configured(): void
    {
        $this->withoutMiddleware();
        config(['gateway.cron_secret' => null]);

        $this->postJson('/api/__internal/cron')->assertNotFound();
    }

    public function test_cron_runner_rejects_an_incorrect_bearer_secret(): void
    {
        $this->withoutMiddleware();
        config(['gateway.cron_secret' => 'render-cron-test-secret']);

        $this->withHeader('Authorization', 'Bearer incorrect-secret')
            ->postJson('/api/__internal/cron')
            ->assertNotFound();
    }
}
