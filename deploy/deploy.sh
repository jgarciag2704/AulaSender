#!/bin/sh
# Deploy en el VPS: un solo comando, idempotente y con precomprobaciones.
#
# Esquema (espejo del otro proyecto, con dos cambios):
#   - el codigo se monta como volumen, asi que basta con reiniciar los servicios;
#     solo hace falta --build si cambio docker/php/Dockerfile.
#   - las migraciones salen de database/*.sql versionados (no de un archivo
#     consolidado aparte), para que produccion no pueda divergir del repo.
#
# Uso en el servidor:
#   sh deploy/deploy.sh              # deploy completo
#   sh deploy/deploy.sh --sin-build  # sin reconstruir imagenes
#   sh deploy/deploy.sh --solo-estado
set -eu

COMPOSE="${COMPOSE:-docker compose}"
RAIZ=$(cd "$(dirname "$0")/.." && pwd)
cd "$RAIZ"

# El perfil worker es obligatorio en produccion: sin el, nada envia las campanas
# autorizadas. (No se puede quitar el profile con "profiles: []" en el override:
# verificado con docker compose config --services, no funciona.)
ARCHIVOS="-f docker-compose.yml -f docker-compose.evolution.yml -f docker-compose.production.yml"
PERFIL="--profile worker"
MODO=${1:-}

estado() {
    echo
    echo "== contenedores =="
    $COMPOSE $PERFIL $ARCHIVOS ps
    echo
    echo "== logs recientes de la app =="
    # Ojo: el servicio se llama aulasender_app. Poner "app" no existe y no avisa.
    $COMPOSE $PERFIL $ARCHIVOS logs --tail 12 aulasender_app 2>&1 | tail -n 12 || true
    echo
    echo "== logs recientes del worker =="
    $COMPOSE $PERFIL $ARCHIVOS logs --tail 12 aulasender_worker 2>&1 | tail -n 12 || true
}

if [ "$MODO" = "--solo-estado" ]; then
    estado
    exit 0
fi

# ---------------------------------------------------------------- 1. precomprobacion
echo "== 1/5  precomprobacion =="
if [ ! -f .env ]; then
    echo "ABORTADO: falta .env en $(pwd). Copia .env.production.example y completalo." >&2
    echo "  (no lo generes con cp si ya existe: no debe sobreescribirse)" >&2
    exit 1
fi
# Reglas del .env para este proyecto: sin comillas alrededor del valor, sin $ y
# sin comentarios al final de linea (el loader es un parser simple). Se avisa, no
# sin comentarios al final de linea (el loader es un parser simple). Se avisa, no
# se aborta: un valor podria contener algo parecido por accidente.
MALOS=$(grep -nE '^[A-Z0-9_]+=("|\047)' .env || true)
if [ -n "$MALOS" ]; then
    echo "AVISO: estas lineas tienen comillas en el valor; quitaselas:" >&2
    printf '%s\n' "$MALOS" >&2
fi
PERMISOS=$(stat -c '%a %U:%G' .env 2>/dev/null || echo 'desconocido')
echo "  .env permisos: $PERMISOS"
if git rev-parse --git-dir >/dev/null 2>&1; then
    RAMA=$(git rev-parse --abbrev-ref HEAD)
    echo "  rama: $RAMA"
fi

# ---------------------------------------------------------------- 2. codigo
echo "== 2/5  actualizar codigo =="
if git rev-parse --git-dir >/dev/null 2>&1; then
    git fetch origin
    # --ff-only: si alguien hizo rebase o force-push, mejor parar que meter
    # history rara en produccion.
    git pull --ff-only origin "${RAMA:-main}"
else
    echo "  (sin repositorio git aqui; asumo codigo ya actualizado)"
fi

# ---------------------------------------------------------------- 3. migraciones
echo "== 3/5  migraciones =="
# Ojo con el nombre: los servicios de este proyecto se llaman aulasender_db,
# aulasender_app, etc. (no "db" como en el otro proyecto). Poner "db" aborta aqui
# mismo porque el script corre con set -e.
$COMPOSE $PERFIL $ARCHIVOS up -d aulasender_db

# Se espera al healthcheck real en lugar de usar --wait (que exige versiones
# recientes de Compose): si MySQL no esta listo, migrar.sh fallaria confusamente.
echo "  esperando a que la base este sana..."
INTENTOS=0
until $COMPOSE exec -T aulasender_db sh -c 'mysqladmin ping -h 127.0.0.1 -u"$MYSQL_USER" -p"$MYSQL_PASSWORD"' >/dev/null 2>&1; do
    INTENTOS=$((INTENTOS + 1))
    if [ "$INTENTOS" -ge 40 ]; then
        echo "ABORTADO: la base no respondio en ~2 minutos." >&2
        exit 1
    fi
    sleep 3
done
echo "  base sana"

sh deploy/migrar.sh

# ---------------------------------------------------------------- 4. servicios
echo "== 4/5  levantar servicios =="
if [ "$MODO" = "--sin-build" ]; then
    $COMPOSE $PERFIL $ARCHIVOS up -d
else
    # Se reconstruye solo la app y el worker (comparten Dockerfile); db, postgres
    # y redis son imagenes ya publicadas.
    $COMPOSE $PERFIL $ARCHIVOS up -d --build
fi

# El worker es un proceso largo: carga el codigo al arrancar y NO lo recarga solo.
# Reiniciarlo es obligatorio tras cambiar workers/ o app/.
$COMPOSE $PERFIL $ARCHIVOS restart aulasender_worker >/dev/null 2>&1 || true

# ---------------------------------------------------------------- 5. verificacion
echo "== 5/5  verificacion =="
# Se comprueba desde adentro de la red: conexion a la base y que las rutas no den
# 5xx. Los nombres de servicio son aulasender_app / aulasender_web (no "app"): con
# el nombre corto el exec falla, no imprime nada y el deploy parece verified cuando
# nunca se verifico nada.
CODIGO=0
VERIF=$($COMPOSE $PERFIL $ARCHIVOS exec -T aulasender_app php -r '
$bad = 0;
foreach ([
    "db" => fn() => (new PDO("mysql:host=aulasender_db;dbname=" . getenv("DB_DATABASE") . ";charset=utf8mb4", getenv("DB_USERNAME"), getenv("DB_PASSWORD")))->query("SELECT 1")->fetchColumn(),
] as $nombre => $prueba) {
    try { $prueba(); echo "  OK   $nombre\n"; }
    catch (Throwable $e) { echo "  FALLO $nombre: ", $e->getMessage(), "\n"; $bad++; }
}
foreach (["/login.php", "/dashboard.php", "/aspirantes.php", "/campanas.php"] as $ruta) {
    $ch = curl_init("http://aulasender_web" . $ruta);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
    curl_exec($ch);
    $codigo = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $ok = $codigo > 0 && $codigo < 500;
    if (!$ok) { $bad++; }
    echo ($ok ? "  OK   " : "  FALLO ") . $ruta . " -> HTTP " . $codigo . "\n";
}
exit($bad === 0 ? 0 : 1);
' 2>&1) || CODIGO=$?

printf '%s\n' "$VERIF" | grep -v 'Using a password' || true

if [ "$CODIGO" -ne 0 ]; then
    # Se distingue "no se pudo ejecutar la prueba" de "la prueba encontro fallos":
    # la primera es un problema del deploy, la segunda del servicio.
    case "$VERIF" in
        *"FALLO "*)
            echo "ABORTADO: la verificacion encontro servicios o rutas fallando." >&2
            ;;
        *)
            echo "ABORTADO: la verificacion NO se pudo ejecutar (codigo $CODIGO)." >&2
            echo "  Si dice \"no such service\", revisa los nombres de servicio con:" >&2
            echo "  docker compose config --services" >&2
            ;;
    esac
    exit 1
fi

estado

echo
echo "deploy terminado. Si algo dio FALLO, no salgas con la sensacion de que"
echo "'subio': revisa los logs antes de dar el servicio por bueno."
