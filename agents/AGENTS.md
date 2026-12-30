# Agentes

## Arquitectura

- Entrada ASGI en `main.py`. `app/main.py` registra rutas y abre el checkpointer y los consumidores durante el ciclo de vida.
- Las rutas de `app/api` y el consumidor `app/infrastructure/question_bus.py` entran por los casos de uso conectados en `app/wiring.py`. Mantén la autenticación y traducción HTTP en el borde. Evita llamadas entre adaptadores de entrada.
- En `app/application`, preguntas y planes preparan el estado y transforman resultados. `ports.py` define los contratos del grafo y de voz. El dominio contiene modelos y contratos de datos. Evita importar FastAPI, Redis o implementaciones concretas en esas dos capas.
- `app/graphs` implementa la orquestación LangGraph. Los nodos usan adaptadores de proveedores y persistencia en `app/infrastructure`. Conserva los límites de reintento y la separación de circuitos por proveedor.
- Para añadir una operación al bus, verifica el productor Laravel, su esquema, el consumidor y el evento de respuesta. El identificador de orden distingue entregas. El hilo mantiene la conversación entre turnos.

## Entorno local

Desde `agents/`, crea un entorno aislado. Configura las variables de desarrollo de `.env.example` antes de iniciar la API.

```sh
python3.12 -m venv .venv
.venv/bin/python -m pip install -r requirements.txt
.venv/bin/python -m uvicorn main:app --host 127.0.0.1 --port 8000
```

## Pruebas

```sh
.venv/bin/python -m unittest discover -s tests -p 'test_boundaries.py'
.venv/bin/python -m unittest discover -s tests
```

## Estilo y seguridad

Usa nombres descriptivos en snake_case, cuatro espacios de sangría y tipos explícitos para contratos y resultados públicos. Añade una prueba de regresión cuando cambies una regla.

Mantén las operaciones de red asíncronas. Para probar ambos transportes, usa un Redis aislado y conserva el ciclo de vida de Uvicorn. Evita conectar una instancia local a streams compartidos porque podría consumir órdenes reales. No registres prompts, credenciales ni respuestas completas.
