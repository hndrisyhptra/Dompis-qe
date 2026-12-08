<?php

namespace Tests;

use App\Models\QeLop;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Most tests create operational LOP fixtures without an external ticket.
        // Give those fixtures an in-window date; cutoff tests can set it to null
        // explicitly after creation through the query builder.
        QeLop::creating(function (QeLop $lop): void {
            if ($lop->reported_date === null) {
                $lop->reported_date = now('Asia/Jakarta')->toDateString();
            }
        });

    }
}
