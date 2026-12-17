# Educa IA

Monorepo de evaluaciones orales. El docente crea un examen en Laravel, comparte un enlace con el estudiante y califica las respuestas con la rúbrica. Al ingreso hay una verificación facial 1:1 con prueba de vida. Durante la evaluación, ElevenLabs formula cada pregunta y Laravel concede 60 segundos desde que termina de leerse. YOLO detecta salidas de encuadre y personas adicionales para mostrar avisos que el docente puede revisar.

| Componente | Tecnología | Dockerfile | Compose | Raíz en Railway |
| --- | --- | --- | --- | --- |
| Portal | Laravel, Filament, Shield, Vite y PostgreSQL | [portal/Dockerfile](portal/Dockerfile) | [portal/compose.yaml](portal/compose.yaml) | `/portal` |
| Agents | Python, FastAPI y ElevenLabs | [agents/Dockerfile](agents/Dockerfile) | [agents/compose.yaml](agents/compose.yaml) | `/agents` |
| Vision | Python, FastAPI, Rekognition y YOLO | [vision/Dockerfile](vision/Dockerfile) | [vision/compose.yaml](vision/compose.yaml) | `/vision` |

## Desarrollo con Docker Compose

1. Crea cada `.env` a partir de su plantilla: [portal](portal/.env.example), [agents](agents/.env.example) y [vision](vision/.env.example). Usa el mismo valor aleatorio de `INTERNAL_API_TOKEN` en los tres. Completa las variables de [ElevenLabs](agents/README.md) y [AWS](vision/README.md). En el portal configura `LOCAL_DB_PASSWORD` y `APP_KEY`. Puedes generar esta última con `php artisan key:generate --show` desde `portal/` si ya instalaste Composer.
2. Ejecuta desde la raíz:

   ```sh
   docker network create educa-services
   docker compose -f agents/compose.yaml up -d --build
   docker compose -f vision/compose.yaml up -d --build
   docker compose --env-file portal/.env -f portal/compose.yaml up -d --build
   docker compose --env-file portal/.env -f portal/compose.yaml exec portal php artisan migrate --force
   docker compose --env-file portal/.env -f portal/compose.yaml exec portal php artisan educa:superuser "Mi nombre" admin@example.com
   ```

3. Abre [el portal local](http://localhost:8080) con el superusuario y crea una institución e indica el nombre y correo de su representante. Resend envía un enlace para que el representante defina su contraseña. Si el enlace vence, el superusuario puede reenviar la invitación desde Instituciones. El representante activa su cuenta e ingresa para dar de alta a sus docentes. Cada docente puede registrar estudiantes, crear evaluaciones y compartir invitaciones. Para enviarlas por correo, configura `RESEND_API_KEY` y `RESEND_FROM` con un remitente en un dominio verificado en Resend. Al revisar un intento finalizado, pulsa **Actualizar transcripciones** para importar las respuestas cuando ElevenLabs haya terminado de procesarlas.

## Diagnóstico de correo

Con `RESEND_API_KEY` y `RESEND_FROM` configuradas, ejecuta `php artisan educa:mail:test` desde el portal. El destinatario por defecto es el buzón de prueba de Resend y el comando imprime el ID que devuelve la API. Puedes indicar otro destinatario como argumento.

```sh
railway ssh --service educate-ia --environment production php artisan educa:mail:test
```

## Paneles del portal

La portada pública está en `/`. El acceso de Filament en `/admin/login` dirige a cada cuenta al panel que le corresponde.

| Ruta | Perfil | Funciones |
| --- | --- | --- |
| `/admin` | Superusuario | Alta de instituciones, envío y reenvío de invitaciones y gestión de permisos de representantes y docentes con Shield. |
| `/representante` | Representante | Alta y consulta de docentes de su institución. |
| `/docente` | Docente | Estudiantes, evaluaciones, invitaciones y revisión de intentos propios. |

Ejecuta las migraciones al actualizar una instalación existente. Estas crean los permisos de Shield y los asignan a las cuentas según su rol previo. En Shield el superusuario puede ajustar el acceso al panel y las operaciones de docentes y representantes. Composer publica los recursos estáticos de Filament al instalar las dependencias.

## Railway

Crea tres servicios desde el mismo repositorio, cada uno con la raíz de la tabla. Railway detecta el `Dockerfile` de cada raíz. Usa los archivos Compose para desarrollo local.

- **portal**. Publica solo este servicio. Configura `APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY`, `APP_URL` con el dominio HTTPS, `SESSION_SECURE_COOKIE=true`, `DB_CONNECTION=pgsql` y `DB_URL` con la URL del servicio PostgreSQL. Monta un volumen en `/app/storage/app/private` para las fotos de referencia. El contenedor aplica `php artisan migrate --force` al iniciar. Ruta de salud `/up`.
- **agents** y **vision**. Usa la red privada de Railway. Configura `HOST=::` y `PORT=8000` en ambos y añade las variables que indica el README de cada servicio.
- **Conexión interna**. En el portal configura `AGENTS_URL=http://agents.railway.internal:8000`, `VISION_URL=http://vision.railway.internal:8000` y el mismo `INTERNAL_API_TOKEN` de los servicios Python. Ajusta los nombres al dominio privado real de cada servicio.
- **Primera cuenta**. Ejecuta `php artisan educa:superuser "Nombre" admin@example.com` en una sesión del contenedor del portal.

[Dockerfiles en Railway](https://docs.railway.com/builds/dockerfiles) · [Red privada en Railway](https://docs.railway.com/private-networking)

Para desplegar las carpetas directamente con el CLI, primero vincula el proyecto y el entorno de Railway. Luego pasa cada carpeta como raíz del archivo de despliegue. Ajusta los nombres si los servicios se crearon con otros nombres.

```sh
railway up ./portal --path-as-root --service educate-ia
railway up ./agents --path-as-root --service agents
railway up ./vision --path-as-root --service vision
```
