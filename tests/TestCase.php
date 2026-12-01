<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Monolog\Handler\NullHandler;

/**
 * Base class for all tests.
 */
abstract class TestCase extends BaseTestCase
{
    /**
     * Runs before every test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        // Tests must never write into the real storage/logs/miners-*.log.
        config(['logging.channels.miners' => ['driver' => 'monolog', 'handler' => NullHandler::class]]);
    }
}
