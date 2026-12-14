<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/env.php';

fwrite(
    STDOUT,
    "APP_KEY=" . base64_encode(random_bytes(32)) . PHP_EOL
);
