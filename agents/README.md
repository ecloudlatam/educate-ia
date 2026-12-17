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
