# Ingesta de documentos

Servicio HTTP independiente en PHP 8.4. Usa componentes de Illuminate instalados por Composer y arranca sin el proyecto Laravel. El portal conserva la autorización del docente, el registro del material, la consulta periódica de tareas pendientes y la contabilidad de consumo.

## Configuración

- Crea `ingestion/.env` desde `.env.example`. Configura una clave aleatoria privada `INGESTION_TOKEN` igual en el portal y en ingesta. Configura `MINERU_API_KEY` (token de `mineru.net`) para extraer PDF y DOCX con MinerU v4 (texto, tablas y figuras recortadas); `LLAMA_CLOUD_API_KEY` queda solo como respaldo heredado o para tareas anteriores.
- Con Compose en la raíz, configura `DB_PASSWORD` en ingesta para la misma base que el portal. Los dos contenedores comparten el volumen privado de imágenes. El portal aplica las migraciones existentes.
- Dentro de Compose el portal llama a `http://ingestion:8000`. Desde el equipo local usa `http://127.0.0.1:8003`. Para despliegues separados, define `INGESTION_URL` en el portal, configura `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` y monta el mismo directorio privado en `DOCUMENT_STORAGE`. Mantén el servicio en una red privada.
- Para desarrollo sin Docker instala las dependencias con `composer install` en este directorio, exporta las variables de entorno y ejecuta `php -S 127.0.0.1:8003 index.php`. El servidor PHP no lee automáticamente el archivo .env.

## Interpretación e índice

Configura `GEMINI_API_KEY` en el servicio. `GEMINI_MODEL` permite elegir el modelo. Aplica la migración del portal para `book_page_analyses` antes de activar el lector. El rol de ingesta debe poder leer y escribir en esta tabla, las tablas del índice y los materiales.

Cada página no vacía se envía a Gemini con líneas numeradas, encabezado, pie, ruta activa y hasta 600 caracteres de cada página vecina. Esto puede generar costos por página además de LlamaParse. Se valida la secuencia de líneas y se conserva el texto fuente, junto con la clasificación y el consumo reportado por el modelo. La clasificación decide qué inicia un capítulo o subtema, qué continúa y qué se omite de la búsqueda. Las páginas vacías quedan registradas sin llamada. No se infieren capítulos por formato si el modelo falla.

La consulta de resultados de PDF y DOCX trabaja por tandas de unos 90 segundos. El programador del portal retoma el trabajo pendiente. Se reutilizan los análisis validados mientras coincidan el material, contenido, contexto, versión del esquema y modelo. Solo se sustituye el índice cuando termina el análisis. Para libros antiguos usa **Reconstruir índice**. La reconstrucción desde fragmentos antiguos no recupera pies ni encabezados ausentes. Los TXT usan páginas virtuales y las reconstrucciones manuales se procesan de forma síncrona. Si expira la petición, reintenta para reutilizar el avance.

En **Documentos → Ver → Explorar y buscar** se puede recorrer el texto extraído y buscar por fragmentos literales, temas o tipo de contenido. El lector identifica la posición dentro del archivo y muestra números de pie cuando corresponden a un entero. La vista no reproduce la diagramación del PDF.

## Contrato HTTP

`GET /health` comprueba que el proceso responde. Las demás rutas requieren POST con autorización Bearer y devuelven `result` y `usage`. El servicio confía en que el portal haya autorizado el material solicitado.

| Ruta | Entrada | Resultado |
| --- | --- | --- |
| /upload | Multipart con file y options como JSON | Texto procesado o identificador de tarea de LlamaCloud |
| /result | job y materialId | null si sigue pendiente. Al terminar guarda imágenes, secciones y fragmentos y devuelve el resumen |
| /text | materialId y text | Índice de páginas virtuales |
| /pages | materialId y pages con page y markdown | Índice por página |
| /reindex | materialId | Reconstrucción desde fragmentos existentes sin llamar a LlamaCloud |

El índice usa las tablas existentes book_sections, book_chunks y book_images. El grafo de entidades de BookRAG queda fuera de esta migración.

## Verificación

Con PHP 8.4 y PDO SQLite, `php tests/smoke.php` prueba la subida de un PDF simulado, el estado pendiente y la creación del índice en memoria, sin tráfico externo ni créditos. Las pruebas del portal se ejecutan desde el repositorio completo y comparten una conexión SQLite de prueba con el servicio.
