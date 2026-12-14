#!/bin/sh
# Genera el .env de produccion a partir de .env.production.example, con secretos
# reales. Evita dos trampas:
#
#   1. Circularidad: bin/generate_app_key.php y bin/generate_evolution_secrets.php
#      se corren con "docker compose exec", pero el contenedor no arranca sin el
#      .env que intentan rellenar. Aqui se generan con openssl, sin contenedor.
#   2. Copiar y pegar secretos a mano en nano: es donde se pegan llaves truncadas o
#      con espacio final, y el fallo aparece semanas despues como "conexion rechazo".
#
# Uso (en el VPS, desde la raiz del repo):
#   sh deploy/crear-env.sh                     # APP_PORT=3010 y CIDR por defecto
#   sh deploy/crear-env.sh --puerto=3011 --cidrs=127.0.0.1,172.16.0.0/12
set -eu

PLANTILLA=.env.production.example
DESTINO=.env
PUERTO=3010
CIDRS=127.0.0.1,172.16.0.0/12

for ARG in "$@"; do
    case "$ARG" in
        --puerto=*) PUERTO=${ARG#--puerto=} ;;
        --cidrs=*) CIDRS=${ARG#--cidrs=} ;;
        *) echo "ABORTADO: opcion no reconocida: $ARG" >&2; exit 1 ;;
    esac
done

if [ -f "$DESTINO" ]; then
    echo "ABORTADO: $DESTINO ya existe. No lo sobreescribo: ahi estan APP_KEY y las" >&2
    echo "contrasenas de la base en uso. Si APP_KEY cambia, las credenciales cifradas" >&2
    echo "que ya guardo la application quedan ilegibles." >&2
    echo "Para regenerar un entorno de prueba, borra $DESTINO a conciencia primero." >&2
    exit 1
fi
[ -f "$PLANTILLA" ] || { echo "ABORTADO: falta $PLANTILLA (clonaste mal?)" >&2; exit 1; }
command -v openssl >/dev/null 2>&1 || { echo "ABORTADO: hace falta openssl" >&2; exit 1; }

case "$PUERTO" in
    ''|*[!0-9]*) echo "ABORTADO: --puerto debe ser numerico, no '$PUERTO'" >&2; exit 1 ;;
esac

# APP_KEY: base64 de exactamente 32 bytes (SecretCipher lo exige asi).
APP_KEY=$(openssl rand -base64 32)
DB_PASSWORD=$(openssl rand -hex 24)
DB_ROOT_PASSWORD=$(openssl rand -hex 24)
EVOLUTION_AUTHENTICATION_API_KEY=$(openssl rand -hex 32)
EVOLUTION_POSTGRES_PASSWORD=$(openssl rand -hex 32)

for PAR in APP_KEY DB_PASSWORD DB_ROOT_PASSWORD EVOLUTION_AUTHENTICATION_API_KEY EVOLUTION_POSTGRES_PASSWORD; do
    eval "VAL=\$$PAR"
    [ -n "$VAL" ] || { echo "ABORTADO: openssl no produjo $PAR" >&2; exit 1; }
    # Compose interopola "$" en el .env: un dolar dentro de una clave la corrompe y
    # el fallo se ve mucho despues, como autenticacion rechazada.
    case "$VAL" in
        *'$'*) echo "ABORTADO: $PAR contiene \$; no se puede usar" >&2; exit 1 ;;
    esac
done

# El separador "|" es obligatorio: el alfabeto base64 incluye "/", y un valor con
# "&" en la sustitucion de sed se interpretaria como el texto encontrado. Base64 y
# hex no usan ninguno de los dos, asi que quedan seguros.
cp "$PLANTILLA" "$DESTINO"
sed -i \
    -e "s|^APP_KEY=.*|APP_KEY=$APP_KEY|" \
    -e "s|^DB_PASSWORD=.*|DB_PASSWORD=$DB_PASSWORD|" \
    -e "s|^DB_ROOT_PASSWORD=.*|DB_ROOT_PASSWORD=$DB_ROOT_PASSWORD|" \
    -e "s|^EVOLUTION_AUTHENTICATION_API_KEY=.*|EVOLUTION_AUTHENTICATION_API_KEY=$EVOLUTION_AUTHENTICATION_API_KEY|" \
    -e "s|^EVOLUTION_POSTGRES_PASSWORD=.*|EVOLUTION_POSTGRES_PASSWORD=$EVOLUTION_POSTGRES_PASSWORD|" \
    -e "s|^TRUSTED_PROXY_CIDRS=.*|TRUSTED_PROXY_CIDRS=$CIDRS|" \
    -e "s|^APP_PORT=.*|APP_PORT=$PUERTO|" \
    "$DESTINO"

# Comprobaciones antes de dar por bueno el archivo.
FALTAN=
for PAR in APP_KEY DB_PASSWORD DB_ROOT_PASSWORD EVOLUTION_AUTHENTICATION_API_KEY \
           EVOLUTION_POSTGRES_PASSWORD TRUSTED_PROXY_CIDRS APP_URL APP_ENV; do
    if ! grep -q "^${PAR}=." "$DESTINO"; then
        FALTAN="$FALTAN $PAR"
    fi
done
if [ -n "$FALTAN" ]; then
    echo "ABORTADO: estas variables quedaron vacias en $DESTINO:$FALTAN" >&2
    rm -f "$DESTINO"
    exit 1
fi

# Ojo: $'\r' es un invento de bash y aqui corre con /bin/sh (dash en Ubuntu). La
# secuencia se construye con printf para que sea portable.
if grep -q "$(printf '\r')" "$DESTINO"; then
    echo "ABORTADO: $DESTINO tiene saltos Windows; romperia la lectura de valores." >&2
    rm -f "$DESTINO"
    exit 1
fi

chmod 600 "$DESTINO"

# Longitudes, nunca el secreto.
LARGO=$(sed -n 's|^APP_KEY=\(.*\)$|\1|p' "$DESTINO" | tr -d '\n' | wc -c)

echo "creado $DESTINO (permisos 600)"
echo "  APP_KEY: ${LARGO} caracteres base64 (32 bytes)"
echo "  APP_PORT=$PUERTO  TRUSTED_PROXY_CIDRS=$CIDRS"
echo
echo "Falta un paso de permisos para que PHP lea el archivo por si mismo:"
echo "  sudo chgrp www-data $DESTINO && sudo chmod 640 $DESTINO"
echo "(Compose ya inyecta las variables con env_file:, pero config/env.php tambien"
echo " intenta leer el archivo; si no puede, cada peticion deja un aviso en el log.)"
echo
echo "NO olvides respaldar APP_KEY fuera del servidor. Si se pierde, las credenciales"
echo "de Evolution guardadas en la base quedan irrecuperables."
