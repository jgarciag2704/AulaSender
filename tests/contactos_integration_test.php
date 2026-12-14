<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';

use App\Models\Contacto;
use App\Models\Exclusion;
use App\Models\FuenteContacto;
use App\Services\Database;

function assertContactTest(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$token = bin2hex(random_bytes(6));
$telefono = '+5255' . random_int(10000000, 99999999);
$contactoId = null;
$pdo = Database::connection();

try {
    $contactoId = Contacto::crear([
        'nombre' => 'Contacto de prueba ' . $token,
        'telefono_original' => '55 1234 5678',
        'telefono_normalizado' => $telefono,
        'matricula' => 'TEST-' . $token,
        'carrera' => null,
        'periodo' => '2026',
    ], FuenteContacto::idRegistroManual(), null);

    $coincidencias = Contacto::buscarCoincidenciasPorTelefono($telefono);
    assertContactTest(count($coincidencias) === 1, 'Debe encontrar el teléfono duplicado.');

    $resultado = Contacto::listar($token, 'todos', 1);
    assertContactTest($resultado['total'] === 1, 'Debe filtrar contactos por búsqueda.');

    Contacto::actualizar($contactoId, [
        'nombre' => 'Contacto actualizado ' . $token,
        'telefono_original' => '55-1234-5678',
        'telefono_normalizado' => $telefono,
        'matricula' => 'TEST-' . $token,
        'carrera' => 'Prueba',
        'periodo' => '2026',
    ]);

    Exclusion::excluir($telefono, 'Prueba', null);
    $resultado = Contacto::listar($token, 'excluidos', 1);
    assertContactTest(
        $resultado['total'] === 1 && (int) $resultado['contactos'][0]['excluido'] === 1,
        'Debe mostrar el contacto en la lista de exclusiones.'
    );

    Exclusion::reactivar($telefono);
    $resultado = Contacto::listar($token, 'disponibles', 1);
    assertContactTest(
        $resultado['total'] === 1 && (int) $resultado['contactos'][0]['excluido'] === 0,
        'Debe retirar la exclusión sin eliminar el contacto.'
    );

    assertContactTest(Contacto::eliminar($contactoId), 'Debe confirmar la eliminación.');
    assertContactTest(Contacto::buscarPorId($contactoId) === null, 'El contacto eliminado ya no debe existir.');
    assertContactTest(!Contacto::eliminar($contactoId), 'Eliminar dos veces no debe reportar éxito.');
    $contactoId = null;
} finally {
    $stmt = $pdo->prepare('DELETE FROM exclusiones WHERE telefono_normalizado = :telefono');
    $stmt->execute(['telefono' => $telefono]);
    if ($contactoId !== null) {
        $stmt = $pdo->prepare('DELETE FROM contactos WHERE id = :id');
        $stmt->execute(['id' => $contactoId]);
    }
}

fwrite(STDOUT, "OK: CRUD, búsqueda, coincidencias y exclusiones.\n");
