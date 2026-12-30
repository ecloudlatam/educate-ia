# Educate

Lee la guía del servicio antes de modificarlo. Las pruebas se ejecutan desde la carpeta correspondiente.

| Servicio | Entrada | Responsabilidad |
| --- | --- | --- |
| [Portal](portal/AGENTS.md) | Laravel, Filament, comandos | Permisos por institución, documentos, cuestionarios, planes y persistencia |
| [Agentes](agents/AGENTS.md) | FastAPI y Redis Streams | Orquestación de grafos de IA y sesiones orales |
| [Visión](vision/AGENTS.md) | FastAPI | Verificación de identidad y análisis de presencia |

## Cambios entre servicios

- Preguntas y planes usan streams separados con la misma conexión privada cuando se configura `QUESTION_BUS_URL`. Sin ella conservan HTTP. Reverb actualiza el navegador para preguntas. El chat de planes consulta su estado.
- Sigue el flujo desde el portal hasta Agentes y de vuelta antes de tocar un contrato. Conserva correlación, caducidad, permisos, aislamiento institucional y tratamiento de duplicados. Consulta el README para despliegue y recuperación.
- Si cambian ambos extremos, ejecuta ambas suites. Valida los dos archivos Compose con `docker compose -f ARCHIVO config --quiet` si cambias infraestructura.
- Usa datos ficticios y proveedores simulados en pruebas. No incluyas credenciales, imágenes personales, transcripciones ni fragmentos reales en registros o fixtures.

## Preparación local y compilación

Usa la raíz para Docker Compose y la carpeta de cada servicio para sus herramientas. Consulta [README.md](README.md) para preparar Supabase local y los dominios. En cada servicio que ejecutes directamente, copia su archivo de ejemplo solo si falta el archivo local. Configura credenciales de desarrollo fuera de Git.

```sh
docker compose -f compose.yaml config --quiet
docker compose -f compose.dokploy.yaml config --quiet
docker compose -f compose.yaml build portal agents
```

Construye Visión con `docker compose -f compose.yaml build vision` cuando cambien el detector, sus dependencias o su imagen. La descarga de pesos y PyTorch puede ser grande. Antes de ejecutar `docker compose -f compose.yaml up`, confirma que la conexión apunta a una base local. El contenedor del portal ejecuta migraciones al arrancar.

## Estilo y responsabilidades

- Conserva las convenciones del módulo que modificas. Los adaptadores de entrada traducen solicitudes y resultados. La aplicación coordina casos de uso, el dominio decide reglas y los adaptadores de salida implementan los contratos.
- Si una funcionalidad se ofrece por HTTP y mensajería, reutiliza el caso de uso. Documenta cambios en los campos, eventos y errores que consumen otros servicios.
- Evita renombrar o reformatear archivos ajenos al cambio.

## Pruebas y revisión

Desde la raíz, con las dependencias locales instaladas, ejecuta las comprobaciones correspondientes al alcance del cambio.

```sh
(cd portal && php -d memory_limit=512M vendor/bin/phpunit)
(cd portal && npm run build)
(cd agents && .venv/bin/python -m unittest discover -s tests)
(cd vision && .venv/bin/python -m unittest discover -s tests)
git diff --check
git diff --cached --check
```

Para corregir un fallo, añade una prueba que lo reproduzca. Para cambios solo de documentación verifica enlaces, rutas y comandos. Distingue las pruebas con dobles de las integraciones reales. No des por ejecutado un control de CI que no hayas verificado.

## Seguridad y despliegue

- No publiques los puertos internos de Redis, Agentes o Visión en producción. Usa secretos distintos por entorno. Las variables VITE son públicas.
- Usa muestras pequeñas y anónimas en lugar de documentos completos de instituciones. Valida permisos al iniciar una operación y al aplicar resultados diferidos.
- Antes de desplegar, revisa cambios de esquema, consumidores compatibles y operaciones en curso. Consulta el [procedimiento de mensajería](README.md#generación-de-preguntas-con-redis-streams). Verifica la salud del portal en `/up` y prueba el flujo afectado. Una publicación de código y un despliegue verificado son estados distintos.

## Commits y pull requests

Mantén cada commit centrado en un cambio revisable. Sigue el historial con un título breve en imperativo. Como convención sugerida para PR, usa `[Portal] Título`, `[Agentes] Título`, `[Visión] Título` o `[Educate] Título` cuando abarque varios servicios. Explica el problema, el cambio observable, las pruebas ejecutadas y cualquier migración, variable nueva o paso de reversión. Omite valores secretos.
