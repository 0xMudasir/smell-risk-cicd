<?php

declare(strict_types=1);

use SmellRisk\Api\AppFactory;
use SmellRisk\Api\Config;

require __DIR__ . '/../vendor/autoload.php';

AppFactory::create(Config::fromEnv(getenv()))->run();
