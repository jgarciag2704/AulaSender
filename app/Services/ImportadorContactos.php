<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Contacto;
use App\Models\Exclusion;
use App\Models\Importacion;
use DateTimeInterface;
use InvalidArgumentException;
use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\ReaderInterface;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Throwable;

final class ImportadorContactos
{
    private const MAX_FILAS = 10000;
    private const MAX_COLUMNAS = 50;

    public function leerEncabezados(string $ruta, string $formato): array
    {
        [$filaEncabezados] = $this->leerMatriz($ruta, $formato);
        return $this->encabezados($filaEncabezados);
    }

    public function sugerirMapeo(array $encabezados): array
    {
        $alias = [
            'nombre' => ['nombre', 'nombres', 'name', 'alumno', 'estudiante'],
            'telefono' => ['telefono', 'telefonocelular', 'celular', 'movil', 'whatsapp', 'phone'],
            'matricula' => ['matricula', 'enrollment', 'studentid'],
            'carrera' => ['carrera', 'programa', 'program', 'degree'],
            'periodo' => ['periodo', 'ciclo', 'term', 'semester'],
        ];
        $mapeo = ['nombre' => null, 'telefono' => null, 'matricula' => null, 'carrera' => null, 'periodo' => null];

        foreach ($encabezados as $indice => $encabezado) {
            $normalizado = $this->normalizarEncabezado((string) $encabezado);
            foreach ($alias as $campo => $opciones) {
                if ($mapeo[$campo] === null && in_array($normalizado, $opciones, true)) {
                    $mapeo[$campo] = $indice;
                }
            }
        }

        return $mapeo;
    }

    public function validarMapeo(array $mapeo, int $cantidadColumnas): array
    {
        $validado = [];
        foreach (['nombre', 'telefono', 'matricula', 'carrera', 'periodo'] as $campo) {
            $indice = $mapeo[$campo] ?? null;
            if ($indice === '' || $indice === null) {
                $validado[$campo] = null;
                continue;
            }

            $indice = filter_var($indice, FILTER_VALIDATE_INT);
            if ($indice === false || $indice < 0 || $indice >= $cantidadColumnas) {
                throw new InvalidArgumentException("La columna asignada a {$campo} no es válida.");
            }
            $validado[$campo] = $indice;
        }

        if ($validado['nombre'] === null || $validado['telefono'] === null) {
            throw new InvalidArgumentException('Asigna una columna para nombre y otra para teléfono.');
        }
        if ($validado['nombre'] === $validado['telefono']) {
            throw new InvalidArgumentException('Nombre y teléfono deben venir de columnas distintas.');
        }

        return $validado;
    }

    public function analizar(string $ruta, string $formato, array $mapeo): array
    {
        [$filaEncabezados, $filas] = $this->leerMatriz($ruta, $formato);
        $mapeo = $this->validarMapeo($mapeo, count($filaEncabezados));
        $normalizador = new TelefonoNormalizer();
        $filasAnalizadas = [];
        $telefonos = [];
        $total = 0;

        foreach ($filas as $indice => $fila) {
            $datos = [];
            foreach ($mapeo as $campo => $columna) {
                $datos[$campo] = $columna === null
                    ? ''
                    : trim((string) ($fila[$columna] ?? ''));
            }

            if (count(array_filter($datos, static fn (string $valor): bool => $valor !== '')) === 0) {
                continue;
            }

            ++$total;
            $numeroFila = $indice + 2;
            $error = $this->validarFila($datos);
            if ($error === null) {
                try {
                    $datos['telefono_normalizado'] = $normalizador->normalizar($datos['telefono']);
                } catch (InvalidArgumentException $exception) {
                    $error = $exception->getMessage();
                }
            }

            if ($error !== null) {
                $filasAnalizadas[] = [
                    'numero' => $numeroFila,
                    'datos' => $datos,
                    'estado' => 'invalida',
                    'motivo' => $error,
                    'coincidencias' => [],
                    'excluido' => false,
                ];
                continue;
            }

            $telefonos[] = $datos['telefono_normalizado'];
            $filasAnalizadas[] = [
                'numero' => $numeroFila,
                'datos' => $datos,
                'estado' => 'lista',
                'motivo' => '',
                'coincidencias' => [],
                'excluido' => false,
            ];
        }

        $coincidencias = Contacto::coincidenciasPorTelefonos($telefonos);
        $excluidos = Exclusion::telefonosActivos($telefonos);
        $vistos = [];
        $duplicadas = 0;
        $invalidas = 0;
        $excluidas = 0;

        foreach ($filasAnalizadas as &$fila) {
            if ($fila['estado'] === 'invalida') {
                ++$invalidas;
                continue;
            }

            $telefono = $fila['datos']['telefono_normalizado'];
            $existentes = $coincidencias[$telefono] ?? [];
            $fila['excluido'] = isset($excluidos[$telefono]);
            if ($fila['excluido']) {
                ++$excluidas;
            }

            if ($existentes !== []) {
                $fila['estado'] = 'duplicada';
                $fila['motivo'] = 'El teléfono ya existe en contactos.';
                $fila['coincidencias'] = $existentes;
            } elseif (isset($vistos[$telefono])) {
                $fila['estado'] = 'duplicada';
                $fila['motivo'] = 'El teléfono se repite en otra fila del archivo.';
                $fila['coincidencias'] = [['fila' => $vistos[$telefono]]];
            } else {
                $vistos[$telefono] = $fila['numero'];
            }

            if ($fila['estado'] === 'duplicada') {
                ++$duplicadas;
            }
        }
        unset($fila);

        return [
            'encabezados' => $this->encabezados($filaEncabezados),
            'mapeo' => $mapeo,
            'filas' => $filasAnalizadas,
            'vista_previa' => array_slice($filasAnalizadas, 0, 50),
            'resumen' => [
                'total' => $total,
                'listas' => $total - $invalidas - $duplicadas,
                'duplicadas' => $duplicadas,
                'excluidas' => $excluidas,
                'invalidas' => $invalidas,
            ],
        ];
    }

    public function confirmar(
        int $importacionId,
        int $fuenteId,
        string $ruta,
        string $formato,
        array $mapeo,
        ?int $usuarioId,
        bool $incluirDuplicados
    ): array {
        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            $analisis = $this->analizar($ruta, $formato, $mapeo);
            $importadas = 0;
            foreach ($analisis['filas'] as $fila) {
                if ($fila['estado'] === 'invalida') {
                    continue;
                }
                if ($fila['estado'] === 'duplicada' && !$incluirDuplicados) {
                    continue;
                }

                $datos = $fila['datos'];
                Contacto::crear([
                    'nombre' => $datos['nombre'],
                    'telefono_original' => $datos['telefono'],
                    'telefono_normalizado' => $datos['telefono_normalizado'],
                    'matricula' => $datos['matricula'] === '' ? null : $datos['matricula'],
                    'carrera' => $datos['carrera'] === '' ? null : $datos['carrera'],
                    'periodo' => $datos['periodo'] === '' ? null : $datos['periodo'],
                ], $fuenteId, $usuarioId);
                ++$importadas;
            }

            $conteos = [
                'total' => $analisis['resumen']['total'],
                'importadas' => $importadas,
                'duplicadas' => $analisis['resumen']['duplicadas'],
                'excluidas' => $analisis['resumen']['excluidas'],
                'invalidas' => $analisis['resumen']['invalidas'],
            ];
            Importacion::finalizar($importacionId, $conteos);
            Auditoria::registrar(
                $usuarioId,
                'contactos_importados',
                'importaciones',
                $importacionId,
                $conteos
            );
            $pdo->commit();

            return $conteos;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
    }

    private function leerMatriz(string $ruta, string $formato): array
    {
        $lector = $this->crearLector($ruta, $formato);
        $lector->open($ruta);
        $matriz = [];

        try {
            foreach ($lector->getSheetIterator() as $hoja) {
                foreach ($hoja->getRowIterator() as $fila) {
                    $valores = array_map(
                        fn (mixed $valor): string => $this->celdaAString($valor),
                        $fila->toArray()
                    );
                    if (count($valores) > self::MAX_COLUMNAS) {
                        throw new InvalidArgumentException(
                            'El archivo excede el máximo permitido de 50 columnas.'
                        );
                    }
                    $matriz[] = $valores;
                    if (count($matriz) > self::MAX_FILAS + 1) {
                        throw new InvalidArgumentException(
                            'El archivo excede el máximo permitido de 10,000 filas de datos.'
                        );
                    }
                }
                break;
            }
        } finally {
            $lector->close();
        }

        if ($matriz === [] || count(array_filter($matriz[0], static fn (string $v): bool => trim($v) !== '')) === 0) {
            throw new InvalidArgumentException('El archivo no contiene encabezados legibles.');
        }

        return [$matriz[0], array_slice($matriz, 1)];
    }

    private function crearLector(string $ruta, string $formato): ReaderInterface
    {
        if ($formato === 'csv') {
            $opciones = new CsvOptions();
            $opciones->FIELD_DELIMITER = $this->detectarDelimitador($ruta);
            return new CsvReader($opciones);
        }
        if ($formato === 'xlsx') {
            return new XlsxReader();
        }

        throw new InvalidArgumentException('El formato de archivo no está permitido.');
    }

    private function detectarDelimitador(string $ruta): string
    {
        $archivo = fopen($ruta, 'rb');
        if ($archivo === false) {
            throw new InvalidArgumentException('No se pudo leer el archivo de importación.');
        }

        $primeraLinea = fgets($archivo);
        fclose($archivo);
        if ($primeraLinea === false) {
            throw new InvalidArgumentException('El archivo CSV está vacío.');
        }

        $mejorDelimitador = ',';
        $maximoCampos = 1;
        foreach ([',', ';', "\t", '|'] as $delimitador) {
            $campos = str_getcsv($primeraLinea, $delimitador, '"', '\\');
            if (count($campos) > $maximoCampos) {
                $maximoCampos = count($campos);
                $mejorDelimitador = $delimitador;
            }
        }

        return $mejorDelimitador;
    }

    private function validarFila(array $datos): ?string
    {
        if ($datos['nombre'] === '' || mb_strlen($datos['nombre']) > 150) {
            return 'El nombre está vacío o excede 150 caracteres.';
        }
        if ($datos['telefono'] === '' || mb_strlen($datos['telefono']) > 64) {
            return 'El teléfono está vacío o excede 64 caracteres.';
        }
        foreach (['matricula' => 100, 'carrera' => 150, 'periodo' => 100] as $campo => $limite) {
            if (mb_strlen($datos[$campo]) > $limite) {
                return "El campo {$campo} excede {$limite} caracteres.";
            }
        }

        return null;
    }

    private function normalizarEncabezado(string $encabezado): string
    {
        $encabezado = preg_replace('/^\xEF\xBB\xBF/', '', $encabezado) ?? $encabezado;
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $encabezado);
        $texto = $ascii === false ? $encabezado : $ascii;

        return preg_replace('/[^a-z0-9]/', '', mb_strtolower($texto)) ?? '';
    }

    private function encabezados(array $valores): array
    {
        $encabezados = [];
        $vistos = [];
        foreach ($valores as $indice => $valor) {
            $valor = preg_replace('/^\xEF\xBB\xBF/', '', $valor) ?? $valor;
            $nombre = trim($valor) === '' ? 'Columna ' . ($indice + 1) : trim($valor);
            $cantidad = ($vistos[$nombre] ?? 0) + 1;
            $vistos[$nombre] = $cantidad;
            $encabezados[] = $cantidad === 1 ? $nombre : "{$nombre} ({$cantidad})";
        }

        return $encabezados;
    }

    private function celdaAString(mixed $valor): string
    {
        if ($valor === null) {
            return '';
        }
        if ($valor instanceof DateTimeInterface) {
            return $valor->format('Y-m-d');
        }
        if (is_bool($valor)) {
            return $valor ? '1' : '0';
        }

        return is_scalar($valor) ? trim((string) $valor) : '';
    }
}
