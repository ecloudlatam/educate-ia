# Agents

Servicio Python/FastAPI. Emite URLs firmadas para el agente privado de ElevenLabs y recupera transcripciones para el portal.

Configura un agente privado en español. Habilita la sobrescritura del primer mensaje y declara la variable dinámica `oral_binding` y evita herramientas que finalicen la conversación. Usa un prompt que pida escuchar la respuesta completa sin dar pistas, explicaciones ni preguntas adicionales. El portal inicia una conversación por pregunta y envía la pregunta como primer mensaje.

Copia `.env.example` a `.env` y ejecuta `docker compose up --build` desde este directorio. En Railway usa el [Dockerfile](Dockerfile) con raíz del servicio `/agents`.
