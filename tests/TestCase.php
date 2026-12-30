<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function foreignKeyViolations(): array
    {
        $db = $this->app['db']->connection();
        if ($db->getDriverName() === 'sqlite') {
            return $db->select('PRAGMA foreign_key_check');
        }

        return Support\MySqlForeignKeys::violations($db);
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['billing_workflow.required'=>false]); // Low-level fixtures predate monthly business evidence; board tests enable it explicitly.
        $this->withoutVite(); // HTTP/authorization tests, not a real-browser asset check.
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Mail::fake();
        \Illuminate\Support\Facades\Notification::fake();
        \Illuminate\Support\Facades\Queue::fake();
        \Stripe\ApiRequestor::setHttpClient(new \Tests\Support\DenyStripeHttpClient());
    }
}
