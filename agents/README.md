# Agente oral

El servicio FastAPI se comunica con Laravel mediante la red privada y con ElevenLabs mediante el SDK web y la API. Configura las variables de `.env.example`. El token interno debe coincidir con el de Laravel.

## Publicación

Con `ELEVENLABS_API_KEY` configurada en agents, ejecuta desde la raíz del repositorio:

```sh
railway ssh --service educate-ia --environment production php artisan educa:agent:publish
```

Si ya hay un `ELEVENLABS_AGENT_ID`, el comando **actualiza** el agente base, la configuración de voz del examen y las herramientas. Usa un agente dedicado. Si no hay identificador, el comando crea un agente y muestra el valor que debes guardar en agents. La clave necesita permisos para agentes, herramientas, documentos, ramas y conversaciones.

## Aislamiento y evaluación

- La primera llamada de una evaluación crea un documento de conocimiento y una rama de ElevenLabs. Laravel guarda ambos identificadores para las siguientes sesiones. El ensayo público usa el agente base sin materiales del examen.
- Los documentos de hasta 16 000 caracteres usan contexto completo. Para documentos mayores se solicita el índice multilingüe de ElevenLabs. Las ramas existentes conservan su versión. Los documentos y ramas persisten en el proveedor.
- Las soluciones esperadas y la rúbrica se usan como criterios privados del análisis posterior. El portal importa las intervenciones según sus marcas de tiempo y presenta una nota sugerida al docente. Revisa el documento para evitar incluir datos privados o claves dentro del texto consultable.
- La herramienta de cliente `confirmar_respuesta` recibe el número de pregunta. El portal comprueba el turno y la sesión. El navegador comunica el vencimiento sin cerrar la conexión. Una interrupción de red puede requerir una nueva conexión al siguiente turno.

## Arquitectura del servicio

El servicio sigue una arquitectura por capas dentro de `app/`:

- `app/api/`: routers HTTP (`oral.py`, `questions.py`).
- `app/core/`: configuración de entorno (`config.py`) y autenticación HMAC (`auth.py`).
- `app/domain/`: modelos Pydantic y estado de LangGraph (`oral.py`, `questions.py`).
- `app/graphs/questions/`: topología del grafo (`graph.py`), prompts (`prompts.py`), filtro editorial (`sanitizer.py`) y nodos especializados (`nodes/`).
- `app/infrastructure/`: clientes externos (`elevenlabs.py`, `llm.py`).
- `main.py`: punto de entrada ASGI para `uvicorn main:app` (Docker/Railway).

## LangGraph y LangSmith Studio

El grafo de generación de preguntas por capítulos (`educa_question_graph`) está definido en [app/graphs/questions/graph.py](app/graphs/questions/graph.py) y registrado en [langgraph.json](langgraph.json) (y en el `langgraph.json` de la raíz).

1. Configura `GEMINI_API_KEY`, `LANGSMITH_TRACING=true`, `LANGSMITH_API_KEY` y `LANGSMITH_PROJECT=educate-ia` en `agents/.env`.
2. Para abrir e inspeccionar visualmente todos los nodos y estados del grafo en **LangSmith / LangGraph Studio**, instala el CLI y levanta el servidor de desarrollo:

```sh
cd agents
python3 -m venv .venv
source .venv/bin/activate
pip install -U -r requirements-dev.txt
langgraph dev
```

Esto levanta el servidor local en `http://127.0.0.1:2024` y abre **LangSmith Studio** mostrando el nodo `index_slice`, el coordinador `plan_exam`, la bifurcación paralela a los 7 nodos por tipo de pregunta (`node_multiple_choice`, `node_open_ended`, `node_true_false`, `node_fill_blank`, `node_matching`, `node_sequence`, `node_image_choice`), `join_questions`, el bucle de refinamiento (`evaluate_quality` ↔ `refine_questions`), `node_scenario` y `compile_material`.

En runtime HTTP (`POST /graph/questions` y `POST /graph/study-plan/*`), el servicio usa **`AsyncPostgresSaver`** sobre PostgreSQL/Supabase cuando `DATABASE_URL` está configurada (crea sus tablas de checkpoint automáticamente al arrancar FastAPI y sobrevive a reinicios del contenedor), con respaldo en `MemorySaver` solo cuando no existe `DATABASE_URL` (por ejemplo en pruebas unitarias). El estado de cada hilo se consulta en `GET /graph/threads/{thread_id}` y `GET /graph/study-plan/threads/{thread_id}`.

### Circuitos de proveedores

Preguntas y planes comparten el circuito de Gemini. Las operaciones de voz usan el de ElevenLabs.
Cada proceso de Agentes mantiene ambos estados en memoria. Al reiniciar se restablecen.
Las réplicas no coordinan sus pruebas de recuperación.

Por defecto, cinco fallos transitorios consecutivos abren el circuito durante 60 segundos.
Cuentan los fallos de transporte, los tiempos de espera y las respuestas HTTP 408, 429 y 5xx.
Una llamada exitosa reinicia el contador. Los demás errores no lo incrementan.
Tras la pausa, solo la siguiente solicitud prueba la recuperación. Las demás se rechazan
mientras la prueba está en curso. Un fallo transitorio reinicia la pausa.
El registro de transiciones usa los campos `provider` y `circuit`.

Cada proveedor admite un umbral y una pausa en segundos, ambos enteros positivos.
Usa `GEMINI_CIRCUIT_FAILURES`, `GEMINI_CIRCUIT_COOLDOWN`,
`ELEVENLABS_CIRCUIT_FAILURES` y `ELEVENLABS_CIRCUIT_COOLDOWN`.
Gemini tiene un límite de 120 segundos por invocación y un intento del SDK.
El circuito no encola peticiones ni las reenvía a otro proveedor.
