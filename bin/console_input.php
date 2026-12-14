<?php

declare(strict_types=1);

function aulasender_leer_contrasena(string $prompt): string
{
    fwrite(STDOUT, $prompt);
    $isInteractive = function_exists('stream_isatty') && stream_isatty(STDIN);
    $hideInput = false;

    if ($isInteractive) {
        exec('stty -echo 2>/dev/null', $output, $exitCode);
        if ($exitCode !== 0) {
            fwrite(STDERR, "\nNo se pudo ocultar la contraseña en esta terminal.\n");
            exit(1);
        }
        $hideInput = true;
    }

    try {
        $passwordInput = fgets(STDIN);
    } finally {
        if ($hideInput) {
            exec('stty echo 2>/dev/null', $output, $restoreExitCode);
            if ($restoreExitCode !== 0) {
                fwrite(STDERR, "\nNo se pudo restaurar la visualización de la terminal.\n");
            }
        }
        fwrite(STDOUT, "\n");
    }

    if ($passwordInput === false) {
        fwrite(STDERR, "No se pudo leer la contraseña desde la entrada estándar.\n");
        exit(1);
    }

    return trim($passwordInput);
}
