<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = require __DIR__.'/../bootstrap/app.php';
        $bootstrapPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'siteforge-test-bootstrap';
        if (!is_dir($bootstrapPath)) {
            mkdir($bootstrapPath, 0777, true);
        }
        if (!is_dir($bootstrapPath.'/cache')) {
            mkdir($bootstrapPath.'/cache', 0777, true);
        }
        $app->useBootstrapPath($bootstrapPath);
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }
}
