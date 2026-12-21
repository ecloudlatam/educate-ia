# Educa IA

El representante gestiona las evaluaciones del instituto y puede invitar y agrupar docentes. Cada docente administra sus materiales y evaluaciones. La práctica pública usa un enlace general y una consulta de cédula sin cuenta de estudiante. La consulta de nombres no acredita la identidad del portador. El flujo individual anterior conserva la verificación facial para los intentos existentes.

## Práctica oral

1. Sube un cuestionario en **Documentos y preguntas**. El [servicio de ingesta](ingestion/README.md) extrae preguntas numeradas, preguntas con signos de interrogación y tablas de preguntas y respuestas. TXT funciona localmente. PDF y DOCX se envían a [LlamaCloud](https://developers.llamaindex.ai/llamaparse/parse/getting_started/) con `LLAMA_CLOUD_API_KEY`. Revisa las preguntas extraídas antes de usarlas.
2. Crea escenarios y rúbricas. En **Evaluaciones**, crea una evaluación y elige las plantillas o escribe el contenido. Se guarda una copia para que los cambios posteriores de la biblioteca no alteren una prueba publicada.
3. Pulsa **Generar enlace público**, elige las horas de acceso y copia la URL desde **Historial de enlaces**. La vigencia por defecto es de 24 horas. La revocación bloquea también las siguientes solicitudes de intentos activos.
4. Cada participante introduce su cédula y autoriza consultar su nombre mediante [EcuadorAPI](https://www.ecuadorapi.com/guias/api-cedula-ecuador). El portal requiere `ECUADORAPI_KEY` y guarda en el intento el nombre recibido. Sin clave o coincidencia se bloquea la entrada. Una vez admitido, cada intento queda ligado a la sesión del navegador durante un máximo de dos horas.
5. ElevenLabs mantiene una conversación por evaluación. Laravel concede 60 segundos después de leer cada pregunta. La confirmación de la respuesta o el fin del plazo da paso a la siguiente. YOLO analiza muestras de la cámara y avisa de cambios de posición, ausencias o personas adicionales. El navegador informa si se corta la cámara. Estos avisos son orientativos y no alteran la nota.

6. Para importar respuestas esperadas usa pares de líneas con «Pregunta» y «Respuesta» o una tabla de dos columnas. Revisa el texto de referencia y las soluciones antes de guardar. Las evaluaciones anteriores conservan el temario, pero para recuperar las soluciones descartadas por las versiones anteriores hace falta volver a importar el documento y crear una nueva evaluación.
7. El contenedor del portal ejecuta el programador de Laravel. Cada minuto recoge transcripciones y sugerencias de los intentos terminados en las últimas 24 horas. En desarrollo usa `php artisan schedule:work` o `php artisan educa:results`. En caso de reconexión con varias conversaciones, se importan las respuestas y la nota queda a cargo del docente. La nota publicada siempre requiere revisión humana.

| Componente | Tecnología | Dockerfile | Compose | Raíz en Railway |
| --- | --- | --- | --- | --- |
| Portal | Laravel, Filament, Shield, Vite y PostgreSQL | [portal/Dockerfile](portal/Dockerfile) | [portal/compose.yaml](portal/compose.yaml) | `/portal` |
| Ingesta | PHP independiente y PostgreSQL | [ingestion/Dockerfile](ingestion/Dockerfile) | [compose.yaml](compose.yaml) | `/ingestion` |
| Agents | Python, FastAPI y ElevenLabs | [agents/Dockerfile](agents/Dockerfile) | [agents/compose.yaml](agents/compose.yaml) | `/agents` |
| Vision | Python, FastAPI, Rekognition y YOLO | [vision/Dockerfile](vision/Dockerfile) | [vision/compose.yaml](vision/compose.yaml) | `/vision` |

## Desarrollo con Docker Compose

1. Crea cada `.env` a partir de su plantilla: [portal](portal/.env.example), [agents](agents/.env.example) y [vision](vision/.env.example). Usa el mismo valor aleatorio de `INTERNAL_API_TOKEN` en los tres. Crea también [ingestion/.env](ingestion/.env.example) con la contraseña de la misma base de datos y las claves de LlamaCloud y Gemini. Configura un secreto independiente `INGESTION_TOKEN` idéntico en ingesta y portal. Completa las variables de [ElevenLabs](agents/README.md), Gemini y [AWS](vision/README.md). En el portal configura `APP_KEY` (puedes generarla con `php artisan key:generate --show` desde `portal/`).
2. Levanta Supabase local y todo el proyecto (`agents`, `vision`, `ingestion` y `portal`) desde la raíz con [compose.yaml](compose.yaml):

   ```sh
   supabase start
   docker compose up -d --build
   docker compose exec portal php artisan educa:superuser "Mi nombre" admin@example.com
   ```

   El contenedor de `portal` se conecta a Supabase local (`host.docker.internal:54422` y API `54421`) y ejecuta `php artisan migrate --force` automáticamente al iniciar. Si deseas personalizar puertos locales, define `PORTAL_PORT`, `AGENTS_PORT`, `VISION_PORT`, `INGESTION_PORT`, `SUPABASE_DB_PORT` o `SUPABASE_DOCKER_URL` en tu entorno.

3. Abre [el portal local](http://localhost:8080) con el superusuario y crea una institución e indica el nombre y correo de su representante. Resend envía un enlace para que el representante defina su contraseña. Si el enlace vence, el superusuario puede reenviar la invitación desde Instituciones. El representante activa su cuenta e ingresa para dar de alta a sus docentes. Los docentes activan su cuenta por correo y comparten enlaces generales. Para enviarlas por correo, configura `RESEND_API_KEY` y `RESEND_FROM` con un remitente en un dominio verificado en Resend. Para reintentar la importación al revisar un intento finalizado, pulsa **Actualizar transcripciones** para importar las respuestas cuando ElevenLabs haya terminado de procesarlas.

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
| `/representante` | Representante | Invitaciones, grupos, biblioteca, evaluaciones, enlaces e intentos de su institución. |
| `/docente` | Docente | Biblioteca, evaluaciones, enlaces e intentos propios. |

Ejecuta las migraciones al actualizar una instalación existente. Estas crean los permisos de Shield y los asignan a las cuentas según su rol previo. En Shield el superusuario puede ajustar el acceso al panel y las operaciones de docentes y representantes. Composer publica los recursos estáticos de Filament al instalar las dependencias.

## Railway

En el proyecto enlazado, cada servicio compila desde la raíz del monorepo. Configura `SERVICE_ROOT` con el nombre de carpeta sin barra inicial y `RAILWAY_DOCKERFILE_PATH` con la ruta de la tabla, por ejemplo `portal/Dockerfile`. Para compilar directamente desde la carpeta de cada servicio, omite ambas variables y usa la raíz de la tabla. Los archivos Compose usan esta segunda modalidad.

- **portal**. Publica solo este servicio. Configura `APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY`, `APP_URL` con el dominio HTTPS, `SESSION_SECURE_COOKIE=true`, `DB_CONNECTION=pgsql` y `DB_URL` con la URL del servicio PostgreSQL. Monta un volumen en `/app/storage/app/private` para las fotos de referencia. El contenedor aplica `php artisan migrate --force` al iniciar. Ruta de salud `/up`.
- **agents** y **vision**. Usa la red privada de Railway. Configura `HOST=::` y `PORT=8000` en ambos y añade las variables que indica el README de cada servicio.
- **Conexión interna**. En el portal configura `AGENTS_URL=http://agents.railway.internal:8000`, `VISION_URL=http://vision.railway.internal:8000` y el mismo `INTERNAL_API_TOKEN` de los servicios Python. Ajusta los nombres al dominio privado real de cada servicio.
- **Primera cuenta**. Ejecuta `php artisan educa:superuser "Nombre" admin@example.com` en una sesión del contenedor del portal.

[Dockerfiles en Railway](https://docs.railway.com/builds/dockerfiles) · [Red privada en Railway](https://docs.railway.com/private-networking)

Los despliegues desde GitHub usan la rama principal. Para un despliegue manual con estas variables ejecuta `railway up --service educate-ia` desde la raíz del repositorio o selecciona el otro servicio correspondiente.
