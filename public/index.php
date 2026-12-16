<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use EnrolmentSync\Config;
use EnrolmentSync\Database\Connection;
use EnrolmentSync\Http\Api;
use EnrolmentSync\Http\Request;

$api = new Api(
    static fn () => Connection::create(Config::fromEnv()),
    getenv('UPLOAD_DIR') ?: dirname(__DIR__) . '/var/uploads',
);

$api->handle(Request::fromGlobals())->send();
