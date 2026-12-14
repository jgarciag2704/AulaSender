<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\RequiereAutenticacion;
use App\Models\FuenteContacto;
use App\Models\Importacion;
use App\Services\Auth;
use App\Services\ImportadorContactos;
use InvalidArgumentException;
use ZipArchive;

final class ImportacionesController
{
    private const MAX_ARCHIVO_BYTES = 10485760;

    public function manejar(): void
    {
        RequiereAutenticacion::manejar();
        $usuario = Auth::usuarioActual();
        $error = null;
        $importacionSeleccionada = null;
        $encabezados = [];
        $mapeo = [];
        $analisis = null;
        $idSeleccionado = null;

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!Auth::validarCsrf($_POST['_csrf'] ?? null)) {
                http_response_code(403);
                $error = 'La sesión expiró. Recarga la página e intenta de nuevo.';
            } else {
                try {
                    $accion = (string) ($_POST['accion'] ?? '');
                    if ($accion === 'subir') {
                        $id = $this->subir((int) $usuario['id']);
                        header('Location: /importaciones.php?id=' . $id);
                        exit;
                    }

                    $idSeleccionado = $this->leerId($_POST['id'] ?? null);
                    if ($idSeleccionado === null) {
                        throw new InvalidArgumentException('La importación solicitada no es válida.');
                    }
                    $importacionSeleccionada = Importacion::buscarPorId($idSeleccionado);
                    if ($importacionSeleccionada === null) {
                        http_response_code(404);
                        throw new InvalidArgumentException('No se encontró la importación.');
                    }

                    $ruta = $this->resolverRuta($importacionSeleccionada);
                    $importador = new ImportadorContactos();
                    $encabezados = $importador->leerEncabezados(
                        $ruta,
                        $importacionSeleccionada['formato']
                    );

                    if ($accion === 'previsualizar') {
                        $mapeo = $this->leerMapeo($_POST['mapeo'] ?? []);
                        $analisis = $importador->analizar(
                            $ruta,
                            $importacionSeleccionada['formato'],
                            $mapeo
                        );
                        Importacion::guardarMapeo(
                            $idSeleccionado,
                            $analisis['mapeo'],
                            $analisis['resumen']['total']
                        );
                        header('Location: /importaciones.php?id=' . $idSeleccionado);
                        exit;
                    }

                    if ($accion === 'confirmar') {
                        if ($importacionSeleccionada['estado'] !== 'previsualizada') {
                            throw new InvalidArgumentException('Primero genera y revisa la vista previa.');
                        }
                        $mapeoGuardado = json_decode(
                            (string) $importacionSeleccionada['mapeo'],
                            true,
                            512,
                            JSON_THROW_ON_ERROR
                        );
                        $mapeo = $importador->validarMapeo($mapeoGuardado, count($encabezados));
                        $conteos = $importador->confirmar(
                            $idSeleccionado,
                            (int) $importacionSeleccionada['fuente_id'],
                            $ruta,
                            $importacionSeleccionada['formato'],
                            $mapeo,
                            (int) $usuario['id'],
                            ($_POST['incluir_duplicados'] ?? '') === '1'
                        );
                        header('Location: /importaciones.php?id=' . $idSeleccionado . '&completada=1');
                        exit;
                    }

                    http_response_code(400);
                    throw new InvalidArgumentException('La acción de importación no es válida.');
                } catch (InvalidArgumentException $exception) {
                    $error = $exception->getMessage();
                    if ($idSeleccionado !== null && $importacionSeleccionada === null) {
                        $importacionSeleccionada = Importacion::buscarPorId($idSeleccionado);
                    }
                }
            }
        } elseif (isset($_GET['id'])) {
            $idSeleccionado = $this->leerId($_GET['id']);
            if ($idSeleccionado === null) {
                http_response_code(400);
                $error = 'El identificador de importación no es válido.';
            } else {
                $importacionSeleccionada = Importacion::buscarPorId($idSeleccionado);
                if ($importacionSeleccionada === null) {
                    http_response_code(404);
                    $error = 'No se encontró la importación.';
                } else {
                    try {
                        $ruta = $this->resolverRuta($importacionSeleccionada);
                        $importador = new ImportadorContactos();
                        $encabezados = $importador->leerEncabezados(
                            $ruta,
                            $importacionSeleccionada['formato']
                        );
                        $mapeoGuardado = $importacionSeleccionada['mapeo'] === null
                            ? []
                            : json_decode(
                                $importacionSeleccionada['mapeo'],
                                true,
                                512,
                                JSON_THROW_ON_ERROR
                            );
                        $mapeo = $mapeoGuardado !== []
                            ? $importador->validarMapeo($mapeoGuardado, count($encabezados))
                            : $importador->sugerirMapeo($encabezados);

                        if ($importacionSeleccionada['estado'] === 'previsualizada') {
                            $analisis = $importador->analizar(
                                $ruta,
                                $importacionSeleccionada['formato'],
                                $mapeo
                            );
                        }
                    } catch (InvalidArgumentException $exception) {
                        http_response_code(422);
                        $error = $exception->getMessage();
                    }
                }
            }
        }

        $importaciones = Importacion::listar();
        $csrf = Auth::tokenCsrf();
        $completada = ($_GET['completada'] ?? '') === '1';
        require dirname(__DIR__) . '/Views/importaciones/index.php';
    }

    private function subir(int $usuarioId): int
    {
        $archivo = $_FILES['archivo'] ?? null;
        if (!is_array($archivo) || ($archivo['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException('Selecciona un archivo CSV o XLSX válido.');
        }
        if (($archivo['size'] ?? 0) < 1 || $archivo['size'] > self::MAX_ARCHIVO_BYTES) {
            throw new InvalidArgumentException('El archivo debe tener contenido y pesar máximo 10 MB.');
        }
        if (!is_uploaded_file($archivo['tmp_name'])) {
            throw new InvalidArgumentException('No se pudo validar la carga del archivo.');
        }

        $nombreOriginal = basename(str_replace('\\', '/', (string) $archivo['name']));
        $nombreOriginal = trim(preg_replace('/[\x00-\x1F\x7F]/', '', $nombreOriginal) ?? '');
        $formato = strtolower(pathinfo($nombreOriginal, PATHINFO_EXTENSION));
        if (!in_array($formato, ['csv', 'xlsx'], true)) {
            throw new InvalidArgumentException('Solo se permiten archivos .csv y .xlsx.');
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($archivo['tmp_name']);
        if ($formato === 'csv' && !in_array(
            $mime,
            ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'],
            true
        )) {
            throw new InvalidArgumentException('El contenido del archivo no parece ser CSV.');
        }
        if ($formato === 'xlsx' && !$this->esXlsxValido($archivo['tmp_name'], $mime)) {
            throw new InvalidArgumentException('El archivo no es un libro XLSX válido.');
        }

        if ($nombreOriginal === '') {
            $nombreOriginal = 'contactos.' . $formato;
        }
        $nombreOriginal = mb_substr($nombreOriginal, 0, 255);
        $nombreGuardado = bin2hex(random_bytes(16)) . '.' . $formato;
        $rutaRelativa = 'uploads/' . $nombreGuardado;
        $rutaDestino = dirname(__DIR__, 2) . '/storage/' . $rutaRelativa;

        if (!move_uploaded_file($archivo['tmp_name'], $rutaDestino)) {
            throw new InvalidArgumentException('No se pudo guardar el archivo de forma segura.');
        }

        $persistido = false;
        try {
            $sufijoFuente = bin2hex(random_bytes(4));
            $fuenteId = FuenteContacto::crearImportacion(
                'Importación ' . mb_substr($nombreOriginal, 0, 150) . ' ' . $sufijoFuente,
                $formato,
                $usuarioId
            );
            $importacionId = Importacion::crear(
                $fuenteId,
                $nombreOriginal,
                $rutaRelativa,
                $formato,
                $usuarioId
            );
            $persistido = true;
        } finally {
            if (!$persistido && is_file($rutaDestino)) {
                unlink($rutaDestino);
            }
        }

        return $importacionId;
    }

    private function esXlsxValido(string $ruta, string|false $mime): bool
    {
        if (!in_array(
            $mime,
            [
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'application/zip',
            ],
            true
        )) {
            return false;
        }

        $zip = new ZipArchive();
        if ($zip->open($ruta) !== true) {
            return false;
        }
        $valido = $zip->locateName('[Content_Types].xml') !== false
            && $zip->locateName('xl/workbook.xml') !== false;
        $zip->close();

        return $valido;
    }

    private function resolverRuta(array $importacion): string
    {
        $relativa = (string) $importacion['ruta_almacenamiento'];
        if (!preg_match('/^uploads\/[a-f0-9]{32}\.(csv|xlsx)$/', $relativa)) {
            throw new InvalidArgumentException('La ruta guardada para el archivo no es válida.');
        }
        $ruta = dirname(__DIR__, 2) . '/storage/' . $relativa;
        if (!is_file($ruta)) {
            throw new InvalidArgumentException('El archivo de importación ya no está disponible.');
        }

        return $ruta;
    }

    private function leerMapeo(mixed $entrada): array
    {
        if (!is_array($entrada)) {
            throw new InvalidArgumentException('El mapeo de columnas no es válido.');
        }

        return $entrada;
    }

    private function leerId(mixed $valor): ?int
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        $id = filter_var($valor, FILTER_VALIDATE_INT);

        return $id === false || $id < 1 ? null : $id;
    }
}
