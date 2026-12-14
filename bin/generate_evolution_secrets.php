<?php

declare(strict_types=1);

fwrite(
    STDOUT,
    'EVOLUTION_AUTHENTICATION_API_KEY=' . bin2hex(random_bytes(32)) . PHP_EOL
    . 'EVOLUTION_POSTGRES_PASSWORD=' . bin2hex(random_bytes(32)) . PHP_EOL
);
