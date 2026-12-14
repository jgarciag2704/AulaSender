<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';

use App\Models\Contacto;
use App\Models\Exclusion;
use App\Models\FuenteContacto;
use App\Models\Importacion;
use App\Services\ImportadorContactos;
use App\Services\Database;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

function assertImporterTest(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$token = bin2hex(random_bytes(16));
$csvPath = dirname(__DIR__) . '/storage/uploads/' . $token . '.csv';
$xlsxPath = dirname(__DIR__) . '/storage/uploads/' . $token . '.xlsx';
$phoneImportable = '+525512345678';
$phoneExcluded = '+525512345680';
$phoneXlsx = '+525512345681';
$sourceId = null;
$importacionId = null;
$pdo = Database::connection();

try {
    $csv = fopen($csvPath, 'wb');
    if ($csv === false) {
        throw new RuntimeException('No se pudo crear el CSV de prueba.');
    }
    fputcsv($csv, ['Nombre', 'Teléfono', 'Matrícula', 'Carrera', 'Periodo'], ';', '"', '\\');
    fputcsv($csv, ['Contacto de prueba', '55 1234 5678', 'TEST-1', 'Prueba', '2026'], ';', '"', '\\');
    fputcsv($csv, ['Duplicado de prueba', '521 55 1234 5678', 'TEST-2', 'Prueba', '2026'], ';', '"', '\\');
    fputcsv($csv, ['Contacto excluido', '55 1234 5680', 'TEST-3', 'Prueba', '2026'], ';', '"', '\\');
    fputcsv($csv, ['Teléfono inválido', '12345', 'TEST-4', 'Prueba', '2026'], ';', '"', '\\');
    fclose($csv);

    $writer = new XlsxWriter();
    $writer->openToFile($xlsxPath);
    $writer->addRow(Row::fromValues(['Nombre', 'Teléfono', 'Matrícula']));
    $writer->addRow(Row::fromValues(['Contacto XLSX', '55 1234 5681', 'TEST-XLSX']));
    $writer->close();

    $importador = new ImportadorContactos();
    $csvHeaders = $importador->leerEncabezados($csvPath, 'csv');
    $csvMapping = $importador->sugerirMapeo($csvHeaders);
    assertImporterTest(
        $csvMapping['nombre'] === 0 && $csvMapping['telefono'] === 1,
        'Debe detectar encabezados CSV en español.'
    );

    $xlsxHeaders = $importador->leerEncabezados($xlsxPath, 'xlsx');
    $xlsxMapping = $importador->sugerirMapeo($xlsxHeaders);
    $xlsxAnalysis = $importador->analizar($xlsxPath, 'xlsx', $xlsxMapping);
    assertImporterTest(
        $xlsxAnalysis['resumen']['total'] === 1 && $xlsxAnalysis['resumen']['invalidas'] === 0,
        'Debe leer y validar filas XLSX.'
    );

    Exclusion::excluir($phoneExcluded, 'Prueba de importación', null);
    $analysis = $importador->analizar($csvPath, 'csv', $csvMapping);
    assertImporterTest(
        $analysis['resumen']['total'] === 4
        && $analysis['resumen']['duplicadas'] === 1
        && $analysis['resumen']['excluidas'] === 1
        && $analysis['resumen']['invalidas'] === 1,
        'Debe clasificar filas válidas, duplicadas, excluidas e inválidas.'
    );

    $sourceId = FuenteContacto::crearImportacion('Prueba ' . $token, 'csv', null);
    $relativePath = 'uploads/' . $token . '.csv';
    $importacionId = Importacion::crear(
        $sourceId,
        'prueba-' . $token . '.csv',
        $relativePath,
        'csv',
        null
    );
    Importacion::guardarMapeo($importacionId, $analysis['mapeo'], $analysis['resumen']['total']);
    $results = $importador->confirmar(
        $importacionId,
        $sourceId,
        $csvPath,
        'csv',
        $analysis['mapeo'],
        null,
        false
    );
    assertImporterTest(
        $results['importadas'] === 2
        && $results['duplicadas'] === 1
        && $results['excluidas'] === 1
        && $results['invalidas'] === 1,
        'Debe importar las filas válidas, omitir duplicados y conservar exclusiones.'
    );
    assertImporterTest(
        count(Contacto::buscarCoincidenciasPorTelefono($phoneImportable)) === 1,
        'No debe crear un duplicado al confirmar la importación.'
    );
} finally {
    if (is_file($csvPath)) {
        unlink($csvPath);
    }
    if (is_file($xlsxPath)) {
        unlink($xlsxPath);
    }

    $stmt = $pdo->prepare(
        'DELETE FROM contactos WHERE telefono_normalizado IN (:telefono_1, :telefono_2, :telefono_3)'
    );
    $stmt->execute([
        'telefono_1' => $phoneImportable,
        'telefono_2' => $phoneExcluded,
        'telefono_3' => $phoneXlsx,
    ]);
    $stmt = $pdo->prepare(
        'DELETE FROM auditoria WHERE entidad = :entidad AND entidad_id = :entidad_id'
    );
    if ($importacionId !== null) {
        $stmt->execute(['entidad' => 'importaciones', 'entidad_id' => $importacionId]);
        $stmt = $pdo->prepare('DELETE FROM importaciones WHERE id = :id');
        $stmt->execute(['id' => $importacionId]);
    }
    if ($sourceId !== null) {
        $stmt = $pdo->prepare('DELETE FROM fuentes_contactos WHERE id = :id');
        $stmt->execute(['id' => $sourceId]);
    }
    $stmt = $pdo->prepare(
        'DELETE FROM exclusiones WHERE telefono_normalizado = :telefono'
    );
    $stmt->execute(['telefono' => $phoneExcluded]);
}

fwrite(STDOUT, "OK: CSV/XLSX, mapeo, vista previa, exclusiones y confirmación.\n");
