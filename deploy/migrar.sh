#!/bin/sh
# Aplica las migraciones de database/ de forma idempotente y lleva registro de
# cuales se ejecutaron.
#
# Por que no un migrate_prod.sql consolidado (como en Reservia): un archivo que
# duplica el contenido de database/*.sql puede quedar atras ante un cambio y
# produccion acabaria con un esquema distinto al del repositorio. Es la misma clase
# de fallo que dio la pantalla en blanco de /aspirantes.php: codigo nuevo contra
# esquema viejo. Aqui se ejecutan LOS MISMOS archivos versionados, en orden
# alfabetico, y se deja constancia de cuales pasaron.
#
# Uso (en el servidor, desde la raiz del repositorio):
#   sh deploy/migrar.sh
#
# Variables opcionales: COMPOSE (por defecto "docker compose"), SERVICIO_DB.
set -eu

COMPOSE="${COMPOSE:-docker compose}"
SERVICIO_DB="${SERVICIO_DB:-aulasender_db}"

# Dos reglas de robustez que costaron descubrirse:
#  1. No se pasa SQL como argumentos posicionales a traves de docker compose exec:
#     el entramado de comillas PowerShell/sh/busybox lo desmonta y mysql recibe un
#     -e vacio (error 1064). Se pasa por variable de entorno con -e, que viaja
#     intacta.
#  2. Los archivos de migracion entran por stdin, no por comillas anidadas.
#  3. No se manda stderr a /dev/null: la primera version lo hacia y convirtio un
#     "No database selected" en un fallo mudo.

ejecutar() {
    # $1 = SQL. Devuelve la salida; sale 1 si MySQL reporto ERROR.
    # El "|| true" es necesario y NO oculta fallos: grep -v devuelve 1 cuando no
    # queda nada que imprimir (un CREATE correcto no emite salida), y con set -e
    # eso abortaba el script en silencio. La detencion de errores se hace por texto.
    SALIDA=$($COMPOSE exec -T -e "SQL=$1" "$SERVICIO_DB" sh -c \
        'exec mysql -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" --default-character-set=utf8mb4 "$MYSQL_DATABASE" -e "$SQL"' 2>&1 \
        | grep -v 'Using a password' || true)
    case "$SALIDA" in
        *ERROR*)
            printf '%s\n' "$SALIDA" >&2
            return 1
            ;;
    esac
    if [ -n "$SALIDA" ]; then
        printf '%s\n' "$SALIDA"
    fi
    return 0
}

valor() {
    # Consulta de un solo campo, sin cabecera.
    $COMPOSE exec -T -e "SQL=$1" "$SERVICIO_DB" sh -c \
        'exec mysql -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" -N -B "$MYSQL_DATABASE" -e "$SQL"' 2>/dev/null \
        | tr -d '[:space:]'
}

archivar() {
    # Aplica un archivo SQL por stdin.
    SALIDA=$($COMPOSE exec -T "$SERVICIO_DB" sh -c \
        'exec mysql -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" --default-character-set=utf8mb4 "$MYSQL_DATABASE"' \
        < "$1" 2>&1 | grep -v 'Using a password' || true)
    case "$SALIDA" in
        *ERROR*)
            printf '%s\n' "$SALIDA" >&2
            return 1
            ;;
    esac
    if [ -n "$SALIDA" ]; then
        printf '%s\n' "$SALIDA"
    fi
    return 0
}

# ---------------------------------------------------------------- precomprobacion
if ! command -v docker >/dev/null 2>&1; then
    echo "ABORTADO: docker no esta en PATH." >&2
    exit 1
fi
if [ ! -d database ]; then
    echo "ABORTADO: ejecuta esto desde la raiz del repositorio." >&2
    exit 1
fi
ARCHIVOS=$(ls database/*.sql 2>/dev/null | sort) || true
if [ -z "${ARCHIVOS:-}" ]; then
    echo "ABORTADO: no hay SQL en database/." >&2
    exit 1
fi
if ! $COMPOSE ps --format '{{.Name}}' 2>/dev/null | grep -q "$SERVICIO_DB"; then
    echo "ABORTADO: el servicio $SERVICIO_DB no esta corriendo. Prueba: $COMPOSE up -d $SERVICIO_DB" >&2
    exit 1
fi
if ! ejecutar "SELECT 1" >/dev/null; then
    echo "ABORTADO: no se pudo hablar con MySQL en $SERVICIO_DB." >&2
    exit 1
fi
echo "base conectada: $(valor "SELECT DATABASE()") / MySQL $(valor 'SELECT VERSION()')"

# ---------------------------------------------------------------- tabla de control
echo "== tabla de control =="
# En una sola linea: un valor con saltos de linea a traves de "docker compose exec
# -e SQL=..." no llega intacto y mysql recibe un -e vacio (error 1064).
ejecutar "CREATE TABLE IF NOT EXISTS migraciones (archivo VARCHAR(190) NOT NULL PRIMARY KEY, aplicado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, aplicadas_veces INT UNSIGNED NOT NULL DEFAULT 1) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci" >/dev/null

APLICADAS=0
REPEATIDAS=0
for ARCHIVO in $ARCHIVOS; do
    NOMBRE=$(basename "$ARCHIVO")
    EXISTE=$(valor "SELECT COUNT(*) FROM migraciones WHERE archivo = '$NOMBRE'")

    # Se aplica siempre: los SQL son reejecutables y asi se repara un esquema que
    # alguien altero a mano. Lo que cambia es como se registra.
    # Se descarta la salida del archivo: los SQL traen guardas que imprimen "SELECT
    # 1" cuando no hacen nada, y eso solo mancha el avance.
    if ! archivar "$ARCHIVO" >/dev/null; then
        echo "ABORTADO: fallo al aplicar $NOMBRE" >&2
        exit 1
    fi
    if [ "$EXISTE" = "1" ]; then
        ejecutar "UPDATE migraciones SET aplicado_en = CURRENT_TIMESTAMP, aplicadas_veces = aplicadas_veces + 1 WHERE archivo = '$NOMBRE'" >/dev/null
        REPEATIDAS=$((REPEATIDAS + 1))
        echo "  re-ejecutada  $NOMBRE"
    else
        ejecutar "INSERT INTO migraciones (archivo) VALUES ('$NOMBRE')" >/dev/null
        APLICADAS=$((APLICADAS + 1))
        echo "  aplicada      $NOMBRE"
    fi
done

echo
echo "== estado =="
ejecutar "SELECT archivo, aplicado_en, aplicadas_veces FROM migraciones ORDER BY archivo"
ejecutar "SELECT COUNT(*) AS tablas FROM information_schema.tables WHERE table_schema = DATABASE()"

TOTAL=$(printf '%s\n' "$ARCHIVOS" | wc -l | tr -d '[:space:]')
echo
echo "migraciones: $APLICADAS nuevas, $REPEATIDAS re-ejecutadas (total $TOTAL archivos)"
echo "listo"
