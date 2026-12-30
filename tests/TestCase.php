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

        $this->assertSame('mysql', $db->getDriverName());
        $this->assertSame(1, (int) $db->scalar('SELECT @@foreign_key_checks'));
        $keys = $db->select('SELECT TABLE_NAME AS tbl, CONSTRAINT_NAME AS fk, COLUMN_NAME AS col,
            REFERENCED_TABLE_NAME AS parent_tbl, REFERENCED_COLUMN_NAME AS parent_col
            FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE()
            AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY ORDINAL_POSITION');
        $this->assertNotEmpty($keys);
        $violations = [];
        foreach (collect($keys)->groupBy(fn ($k) => $k->tbl.'.'.$k->fk) as $name => $parts) {
            $key = $parts->first();
            $rows = $db->table($key->tbl.' as child')->leftJoin($key->parent_tbl.' as parent', function ($join) use ($parts) {
                foreach ($parts as $part) {
                    $join->on('child.'.$part->col, '=', 'parent.'.$part->parent_col);
                }
            });
            foreach ($parts as $part) {
                $rows->whereNotNull('child.'.$part->col);
            }
            if ($rows->whereNull('parent.'.$key->parent_col)->exists()) {
                $violations[] = $name;
            }
        }

        return $violations;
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
