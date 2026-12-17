# Agents

Servicio Python/FastAPI. Emite URLs firmadas para el agente privado de ElevenLabs y recupera transcripciones para el portal.

Configura un agente privado en español. Habilita la sobrescritura del primer mensaje y declara la variable dinámica `oral_binding` y evita herramientas que finalicen la conversación. Usa un prompt que pida escuchar la respuesta completa sin dar pistas, explicaciones ni preguntas adicionales. El portal inicia una conversación por pregunta y envía la pregunta como primer mensaje.

Copia `.env.example` a `.env` y ejecuta `docker compose up --build` desde este directorio. En Railway usa el [Dockerfile](Dockerfile) con raíz del servicio `/agents`.

## Crear el agente desde el portal

Con `ELEVENLABS_API_KEY` configurada en este servicio, desde `portal/` ejecuta `php artisan educa:agent:publish`. En Railway, ejecuta `railway ssh --service educate-ia --environment production php artisan educa:agent:publish` desde la raíz del monorepo. El comando crea un agente privado en español que permite usar la pregunta del docente como primer mensaje. Guarda el `ELEVENLABS_AGENT_ID` que imprime en las variables de `agents` antes de volver a ejecutar el comando. Si esa variable ya tiene un valor, devuelve el ID configurado.
